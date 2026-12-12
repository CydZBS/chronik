package core

import (
	"regexp"
	"testing"
	"time"

	"github.com/CydZBS/chronik/agent/internal/probe"
)

var base = time.Date(2026, 10, 31, 9, 0, 0, 0, time.UTC)

type step struct {
	offset time.Duration
	tick   uint32
	app    string
	aumid  string
	locked bool
}

func feed(b *Builder, steps []step) []Span {
	var spans []Span
	for _, st := range steps {
		app := st.app
		if app == "" {
			app = "code.exe"
		}
		spans = append(spans, b.Feed(probe.Sample{
			At: base.Add(st.offset), InputTick: st.tick, App: app, AUMID: st.aumid,
			Locked: st.locked, SessionState: "active",
		})...)
	}
	return spans
}

func TestFirstSampleIsNotActivity(t *testing.T) {
	var b Builder
	feed(&b, []step{{offset: 0, tick: 100}})
	if got := b.Flush("stop"); len(got) != 0 {
		t.Fatalf("got %+v", got)
	}
}

func TestBackgroundOutputWithoutInputCreatesNoSpan(t *testing.T) {
	var b Builder
	spans := feed(&b, []step{
		{offset: 0, tick: 7}, {offset: 5 * time.Second, tick: 7}, {offset: 10 * time.Second, tick: 7},
	})
	if len(spans)+len(b.Flush("stop")) != 0 {
		t.Fatal("no input must mean no span")
	}
}

func TestLowerTickStillCountsAsInput(t *testing.T) {
	var b Builder
	feed(&b, []step{{offset: 0, tick: 4000000000}, {offset: 5 * time.Second, tick: 12}})
	got := b.Flush("stop")
	if len(got) != 1 || got[0].N != 1 {
		t.Fatalf("got %+v", got)
	}
}

func TestSpanEndsOnApplicationChange(t *testing.T) {
	var b Builder
	spans := feed(&b, []step{
		{offset: 0, tick: 1},
		{offset: 5 * time.Second, tick: 2},
		{offset: 10 * time.Second, tick: 3},
		{offset: 15 * time.Second, tick: 4, app: "warp.exe"},
	})
	if len(spans) != 1 || spans[0].EndReason != "app" || spans[0].N != 2 || spans[0].App != "code.exe" {
		t.Fatalf("got %+v", spans)
	}
	if rest := b.Flush("stop"); len(rest) != 1 || rest[0].App != "warp.exe" || rest[0].EndReason != "stop" {
		t.Fatalf("got %+v", rest)
	}
}

func TestChromeProfilesAreSeparateSpans(t *testing.T) {
	var b Builder
	spans := feed(&b, []step{
		{offset: 0, tick: 1},
		{offset: 5 * time.Second, tick: 2, app: "chrome.exe", aumid: "Chrome"},
		{offset: 10 * time.Second, tick: 3, app: "chrome.exe", aumid: "Chrome.UserData.Profile1"},
		{offset: 15 * time.Second, tick: 4, app: "chrome.exe", aumid: "Chrome.UserData.Profile2"},
	})
	if len(spans) != 2 || spans[0].Profile != "Default" || spans[1].Profile != "Profile 1" {
		t.Fatalf("got %+v", spans)
	}
}

func TestChromeDialogStaysInItsProfile(t *testing.T) {
	var b Builder
	spans := feed(&b, []step{
		{offset: 0, tick: 1},
		{offset: 5 * time.Second, tick: 2, app: "chrome.exe", aumid: "Chrome.UserData.Profile1"},
		{offset: 10 * time.Second, tick: 3, app: "chrome.exe"},
		{offset: 15 * time.Second, tick: 4, app: "chrome.exe", aumid: "Chrome.UserData.Profile1"},
	})
	got := b.Flush("stop")
	if len(spans) != 0 || len(got) != 1 || got[0].N != 3 {
		t.Fatalf("spans=%+v got=%+v", spans, got)
	}
}

func TestIdleCutKeepsLastInputAsEnd(t *testing.T) {
	var b Builder
	spans := feed(&b, []step{
		{offset: 0, tick: 1},
		{offset: 5 * time.Second, tick: 2},
		{offset: 20 * time.Second, tick: 2},
		{offset: 35 * time.Second, tick: 2},
	})
	if len(spans) != 1 || spans[0].EndReason != "idle" {
		t.Fatalf("got %+v", spans)
	}
	if want := base.Add(5 * time.Second).UnixMilli(); spans[0].End != want {
		t.Fatalf("end = %d, want %d", spans[0].End, want)
	}
}

func TestLongActivityRollsOver(t *testing.T) {
	var b Builder
	steps := []step{{offset: 0, tick: 0}}
	for i := 1; i <= 15; i++ {
		steps = append(steps, step{offset: time.Duration(i) * 5 * time.Second, tick: uint32(i)})
	}
	spans := feed(&b, steps)
	if len(spans) != 1 || spans[0].EndReason != "rollover" {
		t.Fatalf("got %+v", spans)
	}
	if spans[0].End-spans[0].Start > maxSpan.Milliseconds() {
		t.Fatalf("span too long: %+v", spans[0])
	}
}

func TestInputWhileLockedIsNeverCounted(t *testing.T) {
	var b Builder
	spans := feed(&b, []step{
		{offset: 0, tick: 1},
		{offset: 5 * time.Second, tick: 2},
		{offset: 10 * time.Second, tick: 3},
		{offset: 15 * time.Second, tick: 4, locked: true},
		{offset: 20 * time.Second, tick: 5, locked: true},
		{offset: 25 * time.Second, tick: 6, locked: true},
	})
	if len(spans) != 1 || spans[0].EndReason != "lock" || spans[0].N != 2 {
		t.Fatalf("got %+v", spans)
	}
	if rest := b.Flush("stop"); len(rest) != 0 {
		t.Fatalf("got %+v", rest)
	}
}

func TestClockJumpClosesWithSleep(t *testing.T) {
	var b Builder
	spans := feed(&b, []step{
		{offset: 0, tick: 1},
		{offset: 5 * time.Second, tick: 2},
		{offset: time.Hour, tick: 3},
	})
	if len(spans) != 1 || spans[0].EndReason != "sleep" {
		t.Fatalf("got %+v", spans)
	}
	got := b.Flush("stop")
	if len(got) != 1 || got[0].Start != base.Add(time.Hour).UnixMilli() {
		t.Fatalf("activity after waking: %+v", got)
	}
}

func TestStaleInputAfterSleepIsIgnored(t *testing.T) {
	var b Builder
	feed(&b, []step{{offset: 0, tick: 1}})
	b.Feed(probe.Sample{At: base.Add(time.Hour), InputTick: 2, InputAge: time.Hour, App: "code.exe"})
	if got := b.Flush("stop"); len(got) != 0 {
		t.Fatalf("got %+v", got)
	}
}

func TestInputTimeComesFromInputAge(t *testing.T) {
	var b Builder
	feed(&b, []step{{offset: 0, tick: 1}})
	b.Feed(probe.Sample{At: base.Add(5 * time.Second), InputTick: 2, InputAge: 3 * time.Second, App: "code.exe"})
	got := b.Flush("stop")
	if want := base.Add(2 * time.Second).UnixMilli(); len(got) != 1 || got[0].Start != want {
		t.Fatalf("got %+v, want start %d", got, want)
	}
}

func TestInvalidAppNamesBecomeUnknown(t *testing.T) {
	for _, app := range []string{"", "éditeur.exe", "../x.exe", "noextension"} {
		var b Builder
		b.Feed(probe.Sample{At: base, InputTick: 1, App: app})
		b.Feed(probe.Sample{At: base.Add(5 * time.Second), InputTick: 2, App: app})
		got := b.Flush("stop")
		if len(got) != 1 || got[0].App != UnknownApp {
			t.Fatalf("%q: %+v", app, got)
		}
	}
}

func TestSpanIDMatchesServerFormatAndIsStable(t *testing.T) {
	format := regexp.MustCompile(`^[0-9a-f-]{36}$`)
	s := Span{Start: 1, End: 2, N: 3, App: "code.exe"}
	if id := spanID(s); !format.MatchString(id) || id != spanID(s) {
		t.Fatalf("id = %q", id)
	}
}

func TestLockAfterIdleCutStillReachesTheServer(t *testing.T) {
	var b Builder
	spans := feed(&b, []step{
		{offset: 0, tick: 1},
		{offset: 5 * time.Second, tick: 2},
		{offset: 10 * time.Second, tick: 3},
		{offset: 25 * time.Second, tick: 3},
		{offset: 40 * time.Second, tick: 3},
		{offset: 60 * time.Second, tick: 3, locked: true},
		{offset: 65 * time.Second, tick: 3, locked: true},
	})
	if len(spans) != 2 || spans[0].EndReason != "idle" {
		t.Fatalf("got %+v", spans)
	}
	marker := spans[1]
	want := base.Add(60 * time.Second).UnixMilli()
	if marker.EndReason != "lock" || marker.N != 0 || marker.Start != want || marker.End != want || marker.App != "code.exe" {
		t.Fatalf("marker: %+v", marker)
	}
}

func TestSleepAfterIdleCutIsDatedBeforeTheJump(t *testing.T) {
	var b Builder
	spans := feed(&b, []step{
		{offset: 0, tick: 1},
		{offset: 5 * time.Second, tick: 2},
		{offset: 20 * time.Second, tick: 2},
		{offset: 40 * time.Second, tick: 2},
		{offset: time.Hour, tick: 2},
	})
	if len(spans) != 2 || spans[1].EndReason != "sleep" {
		t.Fatalf("got %+v", spans)
	}
	if want := base.Add(40 * time.Second).UnixMilli(); spans[1].Start != want {
		t.Fatalf("marker at %d, want %d", spans[1].Start, want)
	}
}

func TestNoMarkerWithoutEarlierActivity(t *testing.T) {
	var b Builder
	spans := feed(&b, []step{{offset: 0, tick: 1}, {offset: 5 * time.Second, tick: 1, locked: true}})
	if len(spans) != 0 {
		t.Fatalf("got %+v", spans)
	}
}

func TestValidMatchesServerLimits(t *testing.T) {
	now := base
	good := Span{ID: "a", Start: base.UnixMilli(), End: base.UnixMilli(), App: "code.exe", EndReason: "idle"}
	if !good.Valid(now) {
		t.Fatal("a marker span must be valid")
	}
	for name, change := range map[string]func(*Span){
		"before 2026":    func(s *Span) { s.Start, s.End = 1_700_000_000_000, 1_700_000_000_000 },
		"end before":     func(s *Span) { s.End = s.Start - 1 },
		"too long":       func(s *Span) { s.End = s.Start + maxSpanMS + 1 },
		"far future":     func(s *Span) { s.Start += 2 * maxFutureMS; s.End = s.Start },
		"no id":          func(s *Span) { s.ID = "" },
		"no end reason":  func(s *Span) { s.EndReason = "" },
		"negative count": func(s *Span) { s.N = -1 },
	} {
		bad := good
		change(&bad)
		if bad.Valid(now) {
			t.Errorf("%s: expected invalid", name)
		}
	}
}
