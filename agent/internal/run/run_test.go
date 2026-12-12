package run

import (
	"context"
	"errors"
	"io"
	"log"
	"testing"
	"time"

	"github.com/CydZBS/chronik/agent/internal/core"
	"github.com/CydZBS/chronik/agent/internal/journal"
	"github.com/CydZBS/chronik/agent/internal/probe"
	"github.com/CydZBS/chronik/agent/internal/upload"
)

type fakeSender struct {
	failures int
	spans    []core.Span
	beats    []int64
	batches  int
}

func (f *fakeSender) Send(_ context.Context, spans []core.Span, beats []int64) (upload.Result, error) {
	if f.failures > 0 {
		f.failures--
		return upload.Result{}, errors.New("offline")
	}
	f.batches++
	f.spans = append(f.spans, spans...)
	f.beats = append(f.beats, beats...)
	return upload.Result{Accepted: len(spans)}, nil
}

func spans(n int) []core.Span {
	at := time.Date(2026, 10, 31, 9, 0, 0, 0, time.UTC).UnixMilli()
	out := make([]core.Span, n)
	for i := range out {
		out[i] = core.Span{ID: "x", Start: at, End: at, N: 2, App: "code.exe", EndReason: "idle"}
	}
	return out
}

func TestOutageLosesNothingAndResendsNothing(t *testing.T) {
	j, _ := journal.Open(t.TempDir())
	j.Append(spans(3))
	s := &fakeSender{failures: 1}
	beats, err := Drain(context.Background(), j, s, []int64{60000})
	if err == nil || len(beats) != 1 {
		t.Fatalf("beats=%v err=%v", beats, err)
	}
	if beats, err = Drain(context.Background(), j, s, beats); err != nil || len(beats) != 0 {
		t.Fatalf("beats=%v err=%v", beats, err)
	}
	if len(s.spans) != 3 || len(s.beats) != 1 {
		t.Fatalf("spans=%d beats=%d", len(s.spans), len(s.beats))
	}
	if _, err = Drain(context.Background(), j, s, nil); err != nil || len(s.spans) != 3 {
		t.Fatalf("resent: %d err=%v", len(s.spans), err)
	}
}

func TestLongBacklogGoesOutInBatches(t *testing.T) {
	j, _ := journal.Open(t.TempDir())
	j.Append(spans(batchSize*2 + 5))
	s := &fakeSender{}
	if _, err := Drain(context.Background(), j, s, nil); err != nil {
		t.Fatal(err)
	}
	if len(s.spans) != batchSize*2+5 || s.batches != 3 {
		t.Fatalf("spans=%d batches=%d", len(s.spans), s.batches)
	}
}

func TestHeartbeatsAreBoundedAndOnePerMinute(t *testing.T) {
	var beats []int64
	base := time.Date(2026, 10, 31, 9, 0, 0, 0, time.UTC)
	beats = appendBeat(beats, base)
	beats = appendBeat(beats, base.Add(10*time.Second))
	if len(beats) != 1 {
		t.Fatalf("beats=%v", beats)
	}
	for i := 1; i <= maxHeartbeats+10; i++ {
		beats = appendBeat(beats, base.Add(time.Duration(i)*time.Minute))
	}
	if len(beats) != maxHeartbeats {
		t.Fatalf("len=%d", len(beats))
	}
}

type scripted struct {
	cancel  context.CancelFunc
	samples []probe.Sample
	i       int
}

func (p *scripted) Read() (probe.Sample, error) {
	s := p.samples[p.i]
	p.i++
	if p.i == len(p.samples) {
		p.cancel()
	}
	return s, nil
}

func TestSamplerFlushesOnStop(t *testing.T) {
	j, _ := journal.Open(t.TempDir())
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	base := time.Date(2026, 10, 31, 9, 0, 0, 0, time.UTC)
	p := &scripted{cancel: cancel, samples: []probe.Sample{
		{At: base, InputTick: 1, App: "code.exe"},
		{At: base.Add(5 * time.Second), InputTick: 2, App: "code.exe"},
	}}
	Sampler(ctx, p, j, &Alive{}, time.Millisecond, log.New(io.Discard, "", 0))
	got, _, err := j.ReadFrom(journal.Cursor{}, 10)
	if err != nil || len(got) != 1 || got[0].EndReason != "stop" {
		t.Fatalf("got=%+v err=%v", got, err)
	}
}

func TestHeartbeatNeedsARecentSample(t *testing.T) {
	var alive Alive
	now := time.Date(2026, 10, 31, 9, 0, 0, 0, time.UTC)
	if alive.since(now, 2*time.Minute) {
		t.Fatal("no sample yet")
	}
	alive.Mark(now)
	if !alive.since(now.Add(time.Minute), 2*time.Minute) || alive.since(now.Add(3*time.Minute), 2*time.Minute) {
		t.Fatal("wrong window")
	}
}
