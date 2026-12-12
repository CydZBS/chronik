// Package run is the agent's main loop: sample, journal, upload.
package run

import (
	"context"
	"log"
	"sync/atomic"
	"time"

	"github.com/CydZBS/chronik/agent/internal/core"
	"github.com/CydZBS/chronik/agent/internal/journal"
	"github.com/CydZBS/chronik/agent/internal/probe"
	"github.com/CydZBS/chronik/agent/internal/upload"
)

const (
	batchSize     = 1000
	maxHeartbeats = 1440
)

// Alive holds the time of the last good sample, so that a heartbeat proves the
// agent measures, not only that it can reach the server.
type Alive struct {
	lastMS atomic.Int64
}

// Mark records a good sample.
func (a *Alive) Mark(at time.Time) { a.lastMS.Store(at.UnixMilli()) }

func (a *Alive) since(at time.Time, limit time.Duration) bool {
	return at.UnixMilli()-a.lastMS.Load() <= limit.Milliseconds()
}

// Sender is the part of upload.Client the agent needs.
type Sender interface {
	Send(ctx context.Context, spans []core.Span, heartbeats []int64) (upload.Result, error)
}

// Sampler reads the session on the calling goroutine, which owns COM on Windows.
func Sampler(ctx context.Context, p probe.Probe, j *journal.Journal, alive *Alive, every time.Duration, logger *log.Logger) {
	ticker := time.NewTicker(every)
	defer ticker.Stop()
	var builder core.Builder
	var lastError string
	for {
		sample, err := p.Read()
		if err != nil {
			// A repeated failure would fill the log every few seconds.
			if err.Error() != lastError {
				logger.Printf("probe: %v", err)
				lastError = err.Error()
			}
		} else {
			lastError = ""
			alive.Mark(time.Now())
			keep(j, builder.Feed(sample), logger)
		}
		select {
		case <-ctx.Done():
			keep(j, builder.Flush("stop"), logger)
			return
		case <-ticker.C:
		}
	}
}

func keep(j *journal.Journal, spans []core.Span, logger *log.Logger) {
	if err := j.Append(spans); err != nil {
		logger.Print(err)
	}
}

// Uploader drains the journal and sends a heartbeat every period, until ctx ends.
func Uploader(ctx context.Context, j *journal.Journal, s Sender, alive *Alive, every time.Duration, logger *log.Logger) {
	ticker := time.NewTicker(every)
	defer ticker.Stop()
	var beats []int64
	var failing bool
	for {
		if now := time.Now(); alive.since(now, 2*every) {
			beats = appendBeat(beats, now)
		}
		remaining, err := Drain(ctx, j, s, beats)
		switch {
		case err == nil:
			beats = remaining
			if failing {
				logger.Print("upload: back online")
				failing = false
			}
		case !failing && ctx.Err() == nil:
			logger.Print(err)
			failing = true
		}
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
		}
	}
}

func appendBeat(beats []int64, now time.Time) []int64 {
	minute := now.UnixMilli() - now.UnixMilli()%60000
	if len(beats) > 0 && beats[len(beats)-1] == minute {
		return beats
	}
	beats = append(beats, minute)
	if len(beats) > maxHeartbeats {
		beats = beats[len(beats)-maxHeartbeats:]
	}
	return beats
}

// Drain sends everything after the cursor. The cursor only moves once the
// server has answered, so an outage loses nothing. It returns the heartbeats
// still to send: none once a batch has carried them.
func Drain(ctx context.Context, j *journal.Journal, s Sender, beats []int64) ([]int64, error) {
	cursor, err := j.Cursor()
	if err != nil {
		return beats, err
	}
	for {
		spans, next, err := j.ReadFrom(cursor, batchSize)
		if err != nil {
			return beats, err
		}
		if _, err := s.Send(ctx, spans, beats); err != nil {
			return beats, err
		}
		beats = nil
		if next != cursor {
			if err := j.SaveCursor(next); err != nil {
				return beats, err
			}
		}
		cursor = next
		if len(spans) < batchSize {
			return nil, nil
		}
	}
}
