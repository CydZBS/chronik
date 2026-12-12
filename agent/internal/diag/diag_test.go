package diag

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"strings"
	"testing"
	"time"

	"github.com/CydZBS/chronik/agent/internal/probe"
)

type fakeProbe struct {
	samples []probe.Sample
	errs    []error
	cancel  context.CancelFunc
	calls   int
}

func (f *fakeProbe) Read() (probe.Sample, error) {
	i := f.calls
	f.calls++
	if f.calls == len(f.samples) {
		f.cancel()
	}
	var err error
	if i < len(f.errs) {
		err = f.errs[i]
	}
	return f.samples[i], err
}

func decode(t *testing.T, b *bytes.Buffer) []Record {
	t.Helper()
	var out []Record
	dec := json.NewDecoder(b)
	for dec.More() {
		var r Record
		if err := dec.Decode(&r); err != nil {
			t.Fatal(err)
		}
		out = append(out, r)
	}
	return out
}

func TestRunRecordsInputChangesAndWallGaps(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	base := time.Date(2026, 10, 30, 8, 0, 0, 0, time.UTC)
	p := &fakeProbe{cancel: cancel, samples: []probe.Sample{
		{At: base, InputTick: 10, App: "windowsterminal.exe"},
		{At: base.Add(2 * time.Second), InputTick: 10, App: "windowsterminal.exe"},
		// A tick lower than the previous one is still a change.
		{At: base.Add(4 * time.Second), InputTick: 4, App: "chrome.exe", AUMID: "Chrome.UserData.Profile1"},
		{At: base.Add(time.Hour), InputTick: 4, App: "chrome.exe", AUMID: "Chrome.UserData.Profile1", Locked: true},
	}}
	var trace, console bytes.Buffer
	n, err := Run(ctx, Config{
		Probe:    p,
		Interval: time.Millisecond,
		Trace:    &trace,
		Console:  &console,
	})
	if err != nil || n != 4 {
		t.Fatalf("n=%d err=%v", n, err)
	}
	r := decode(t, &trace)
	if r[0].InputChanged || r[1].InputChanged || !r[2].InputChanged || r[3].InputChanged {
		t.Fatalf("input changes: %+v", r)
	}
	if r[2].ProfileDir != "Profile 1" {
		t.Fatalf("profile: %q", r[2].ProfileDir)
	}
	if r[3].WallGapMS < 3590000 {
		t.Fatalf("wall gap: %d", r[3].WallGapMS)
	}
	if got := strings.Count(console.String(), "\n"); got != 3 {
		t.Fatalf("console lines = %d:\n%s", got, console.String())
	}
}

func TestRunKeepsGoingOnProbeError(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	p := &fakeProbe{cancel: cancel,
		samples: []probe.Sample{{}, {App: "code.exe"}},
		errs:    []error{errors.New("boom")},
	}
	var trace, console bytes.Buffer
	if _, err := Run(ctx, Config{Probe: p, Interval: time.Millisecond, Trace: &trace, Console: &console}); err != nil {
		t.Fatal(err)
	}
	r := decode(t, &trace)
	if r[0].Error != "boom" || r[1].App != "code.exe" {
		t.Fatalf("%+v", r)
	}
}

func TestRecordHasNoTitleField(t *testing.T) {
	b, err := json.Marshal(Record{})
	if err != nil {
		t.Fatal(err)
	}
	var fields map[string]any
	if err := json.Unmarshal(b, &fields); err != nil {
		t.Fatal(err)
	}
	for name := range fields {
		if name == "title" || name == "window_title" || name == "url" {
			t.Fatalf("forbidden field %q", name)
		}
	}
}

func TestSpansRebuildsATrace(t *testing.T) {
	base := time.Date(2026, 10, 31, 9, 0, 0, 0, time.UTC)
	var trace bytes.Buffer
	enc := json.NewEncoder(&trace)
	for i, r := range []Record{
		{App: "warp.exe"},
		{InputChanged: true, App: "warp.exe"},
		{InputChanged: true, App: "warp.exe"},
		{InputChanged: true, App: "chrome.exe", AUMID: "Chrome.UserData.Profile2"},
		{InputChanged: true, App: "lockapp.exe", Locked: true},
	} {
		r.TS, r.Session = base.Add(time.Duration(i)*2*time.Second), "active"
		enc.Encode(r)
	}
	spans, err := Spans(&trace)
	if err != nil || len(spans) != 2 {
		t.Fatalf("spans=%+v err=%v", spans, err)
	}
	if spans[0].App != "warp.exe" || spans[0].N != 2 || spans[0].EndReason != "app" {
		t.Fatalf("%+v", spans[0])
	}
	if spans[1].Profile != "Profile 2" || spans[1].EndReason != "lock" {
		t.Fatalf("%+v", spans[1])
	}
}
