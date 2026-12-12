// Package diag records what a Windows session reports, to validate the agent's
// assumptions on real machines. It never writes window titles.
package diag

import (
	"bufio"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"strings"
	"time"

	"github.com/CydZBS/chronik/agent/internal/chrome"
	"github.com/CydZBS/chronik/agent/internal/probe"
)

// Record is one line of the trace.
type Record struct {
	TS           time.Time `json:"ts"`
	WallGapMS    int64     `json:"wall_gap_ms"`
	InputChanged bool      `json:"input_changed"`
	InputAgeMS   int64     `json:"input_age_ms"`
	App          string    `json:"app"`
	AUMID        string    `json:"aumid"`
	ProfileDir   string    `json:"profile_dir"`
	TitleProfile string    `json:"title_profile"`
	Session      string    `json:"session"`
	Locked       bool      `json:"locked"`
	Remote       bool      `json:"remote"`
	Warnings     []string  `json:"warnings,omitempty"`
	Error        string    `json:"error,omitempty"`
}

// Config drives a recording.
type Config struct {
	Probe    probe.Probe
	Interval time.Duration
	Trace    io.Writer
	Console  io.Writer
}

// Run samples until ctx ends and returns the number of records written.
func Run(ctx context.Context, cfg Config) (int, error) {
	trace := bufio.NewWriter(cfg.Trace)
	defer trace.Flush()
	enc := json.NewEncoder(trace)

	ticker := time.NewTicker(cfg.Interval)
	defer ticker.Stop()

	count := 0
	var previous Record
	var previousTick uint32
	first := true
	for {
		rec, tick := read(cfg, previous, previousTick, first)
		if err := enc.Encode(rec); err != nil {
			return count, fmt.Errorf("trace: %w", err)
		}
		if err := trace.Flush(); err != nil {
			return count, fmt.Errorf("trace: %w", err)
		}
		count++
		if first || changed(previous, rec) {
			fmt.Fprintln(cfg.Console, describe(rec))
		}
		previous, previousTick, first = rec, tick, false

		select {
		case <-ctx.Done():
			return count, nil
		case <-ticker.C:
		}
	}
}

func read(cfg Config, previous Record, previousTick uint32, first bool) (Record, uint32) {
	s, err := cfg.Probe.Read()
	if s.At.IsZero() {
		s.At = time.Now()
	}
	rec := Record{
		TS:           s.At.UTC(),
		InputChanged: !first && s.InputTick != previousTick,
		InputAgeMS:   s.InputAge.Milliseconds(),
		App:          s.App,
		AUMID:        s.AUMID,
		ProfileDir:   chrome.Dir(s.App, s.AUMID),
		TitleProfile: s.TitleProfile,
		Session:      s.SessionState,
		Locked:       s.Locked,
		Remote:       s.Remote,
		Warnings:     s.ProbeWarnings,
	}
	if !first {
		rec.WallGapMS = s.At.Sub(previous.TS).Milliseconds()
	}
	if err != nil {
		rec.Error = err.Error()
	}
	return rec, s.InputTick
}

func changed(a, b Record) bool {
	return a.App != b.App || a.AUMID != b.AUMID || a.Locked != b.Locked ||
		a.Remote != b.Remote || a.Session != b.Session || a.TitleProfile != b.TitleProfile
}

func describe(r Record) string {
	parts := []string{
		r.TS.Local().Format("15:04:05"),
		"app=" + r.App,
		"aumid=" + r.AUMID,
		"dossier=" + r.ProfileDir,
		"titre=" + r.TitleProfile,
		fmt.Sprintf("verrou=%t", r.Locked),
		fmt.Sprintf("distant=%t", r.Remote),
	}
	if r.Error != "" {
		parts = append(parts, "erreur="+r.Error)
	}
	return strings.Join(parts, " ")
}
