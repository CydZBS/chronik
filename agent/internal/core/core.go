// Package core turns session samples into activity spans. It applies no idle
// threshold: the server decides what a pause is, at read time.
package core

import (
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"regexp"
	"time"

	"github.com/CydZBS/chronik/agent/internal/chrome"
	"github.com/CydZBS/chronik/agent/internal/probe"
)

const (
	idleCut  = 30 * time.Second
	maxSpan  = 60 * time.Second
	sleepGap = 20 * time.Second

	// Limits of the server: it refuses a whole batch for one span outside them.
	firstValidMS = 1_767_225_600_000 // 2026-01-01
	maxSpanMS    = 900_000
	maxFutureMS  = 86_400_000

	// UnknownApp stands for a foreground process the server would refuse.
	UnknownApp = "unknown.exe"
)

// Same format as the server: one bad span would otherwise block its whole batch.
var validApp = regexp.MustCompile(`^[a-z0-9][a-z0-9._+() -]{0,59}\.exe$`)

// Span is a stretch of real input in one application. Start and End are input
// times in Unix milliseconds, N the number of samples that saw new input.
type Span struct {
	ID        string `json:"id"`
	Start     int64  `json:"start"`
	End       int64  `json:"end"`
	N         int    `json:"n"`
	App       string `json:"app"`
	Profile   string `json:"profile,omitempty"`
	EndReason string `json:"end_reason"`
}

// Valid reports whether the server can accept the span. A wrong clock can
// produce one that it refuses, and retrying would block every span after it.
func (s Span) Valid(now time.Time) bool {
	return s.ID != "" && s.App != "" && s.EndReason != "" && s.N >= 0 &&
		s.Start >= firstValidMS && s.End >= s.Start && s.End-s.Start <= maxSpanMS &&
		s.End <= now.UnixMilli()+maxFutureMS
}

// Builder consumes samples in order. It is not safe for concurrent use.
type Builder struct {
	seen          bool
	lastTick      uint32
	lastAt        int64
	chromeProfile string
	open          *Span
	last          *Span // closed span that no lock or sleep has followed yet
}

// Feed adds a sample and returns the spans it closed.
func (b *Builder) Feed(s probe.Sample) []Span {
	now := s.At.UnixMilli()
	if !b.seen {
		// The first reading only sets the reference: it proves no new input.
		b.seen, b.lastTick, b.lastAt = true, s.InputTick, now
		return nil
	}
	previousAt := b.lastAt
	input := s.InputTick != b.lastTick
	b.lastTick, b.lastAt = s.InputTick, now

	var closed []Span
	gap := now - previousAt
	if gap < 0 || gap > sleepGap.Milliseconds() {
		closed = b.stop(closed, "sleep", previousAt)
		// Only input seen right after waking belongs to the new period.
		previousAt = now - min(gap, sleepGap.Milliseconds())
		input = input && s.InputAge < sleepGap
	}
	if s.Locked || (s.SessionState != "" && s.SessionState != "active") {
		return b.stop(closed, "lock", now)
	}

	app, profile := b.identify(s)
	if b.open != nil && (b.open.App != app || b.open.Profile != profile) {
		closed = b.close(closed, "app")
	}
	if b.open != nil && now-b.open.End >= idleCut.Milliseconds() {
		closed = b.close(closed, "idle")
	}
	if !input {
		return closed
	}

	at := min(max(now-s.InputAge.Milliseconds(), previousAt), now)
	if b.open != nil && at-b.open.Start >= maxSpan.Milliseconds() {
		closed = b.close(closed, "rollover")
	}
	if b.open == nil {
		b.open = &Span{Start: at, App: app, Profile: profile}
	}
	b.open.End = at
	b.open.N++
	return closed
}

// Flush closes the open span, if any.
func (b *Builder) Flush(reason string) []Span {
	return b.close(nil, reason)
}

func (b *Builder) identify(s probe.Sample) (string, string) {
	app := s.App
	if !validApp.MatchString(app) {
		app = UnknownApp
	}
	profile := chrome.Dir(s.App, s.AUMID)
	if s.App == chrome.App {
		// Chrome dialogs have no AppUserModelID: they stay in the current session.
		if profile == "" {
			profile = b.chromeProfile
		}
		b.chromeProfile = profile
	}
	return app, profile
}

func (b *Builder) close(closed []Span, reason string) []Span {
	if b.open == nil {
		return closed
	}
	span := *b.open
	b.open, b.last = nil, &span
	span.EndReason = reason
	span.ID = spanID(span)
	return append(closed, span)
}

// stop ends the activity on a lock or a sleep. The server only cuts a session
// on a span's end reason: when input had already stopped, an empty span at the
// moment of the stop carries it, so that the pause is not counted as quiet work.
func (b *Builder) stop(closed []Span, reason string, at int64) []Span {
	if b.open != nil {
		closed = b.close(closed, reason)
	} else if b.last != nil {
		b.open = &Span{Start: at, End: at, App: b.last.App, Profile: b.last.Profile}
		closed = b.close(closed, reason)
	}
	b.last = nil
	return closed
}

// spanID is stable so that importing the same data twice stores nothing new.
func spanID(s Span) string {
	sum := sha256.Sum256(fmt.Appendf(nil, "%d|%d|%d|%s|%s|%s", s.Start, s.End, s.N, s.App, s.Profile, s.EndReason))
	h := hex.EncodeToString(sum[:16])
	return h[:8] + "-" + h[8:12] + "-" + h[12:16] + "-" + h[16:20] + "-" + h[20:]
}
