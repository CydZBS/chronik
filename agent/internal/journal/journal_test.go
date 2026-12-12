package journal

import (
	"os"
	"path/filepath"
	"testing"
	"time"

	"github.com/CydZBS/chronik/agent/internal/core"
)

func span(month time.Month, id string) core.Span {
	at := time.Date(2026, month, 2, 8, 0, 0, 0, time.UTC).UnixMilli()
	return core.Span{ID: id, Start: at, End: at, N: 2, App: "code.exe", EndReason: "idle"}
}

func TestReadFromResumesAcrossMonths(t *testing.T) {
	j, _ := Open(t.TempDir())
	if err := j.Append([]core.Span{span(9, "a"), span(9, "b"), span(10, "c")}); err != nil {
		t.Fatal(err)
	}
	first, c, err := j.ReadFrom(Cursor{}, 2)
	if err != nil || len(first) != 2 || first[1].ID != "b" {
		t.Fatalf("first=%+v err=%v", first, err)
	}
	if err := j.SaveCursor(c); err != nil {
		t.Fatal(err)
	}
	c, err = j.Cursor()
	if err != nil {
		t.Fatal(err)
	}
	second, c, err := j.ReadFrom(c, 2)
	if err != nil || len(second) != 1 || second[0].ID != "c" {
		t.Fatalf("second=%+v err=%v", second, err)
	}
	third, _, err := j.ReadFrom(c, 2)
	if err != nil || len(third) != 0 {
		t.Fatalf("third=%+v err=%v", third, err)
	}
}

func TestCursorSeesLinesAddedLater(t *testing.T) {
	j, _ := Open(t.TempDir())
	j.Append([]core.Span{span(9, "a")})
	_, c, _ := j.ReadFrom(Cursor{}, 10)
	j.Append([]core.Span{span(9, "b")})
	got, _, _ := j.ReadFrom(c, 10)
	if len(got) != 1 || got[0].ID != "b" {
		t.Fatalf("got %+v", got)
	}
}

func TestPartialLineWaitsForItsNewline(t *testing.T) {
	dir := t.TempDir()
	j, _ := Open(dir)
	j.Append([]core.Span{span(9, "a")})
	path := filepath.Join(dir, "journal-2026-09.jsonl")
	file, _ := os.OpenFile(path, os.O_APPEND|os.O_WRONLY, 0o600)
	file.WriteString(`{"id":"half`)
	file.Close()
	got, c, _ := j.ReadFrom(Cursor{}, 10)
	if len(got) != 1 {
		t.Fatalf("got %+v", got)
	}
	file, _ = os.OpenFile(path, os.O_APPEND|os.O_WRONLY, 0o600)
	file.WriteString(`"}` + "\n")
	file.Close()
	if again, _, _ := j.ReadFrom(c, 10); len(again) != 0 {
		t.Fatalf("a torn line must be dropped, got %+v", again)
	}
}

func TestTornLineDoesNotBlockTheNext(t *testing.T) {
	dir := t.TempDir()
	j, _ := Open(dir)
	os.WriteFile(filepath.Join(dir, "journal-2026-09.jsonl"), []byte("{broken\n"), 0o600)
	j.Append([]core.Span{span(9, "a")})
	got, _, _ := j.ReadFrom(Cursor{}, 10)
	if len(got) != 1 || got[0].ID != "a" {
		t.Fatalf("got %+v", got)
	}
}

func TestSpanAfterACrashIsNotSwallowed(t *testing.T) {
	dir := t.TempDir()
	j, _ := Open(dir)
	os.WriteFile(filepath.Join(dir, "journal-2026-09.jsonl"), []byte(`{"id":"half`), 0o600)
	if err := j.Append([]core.Span{span(9, "a")}); err != nil {
		t.Fatal(err)
	}
	got, _, _ := j.ReadFrom(Cursor{}, 10)
	if len(got) != 1 || got[0].ID != "a" {
		t.Fatalf("got %+v", got)
	}
}

func TestSpanTheServerWouldRefuseIsSkipped(t *testing.T) {
	j, _ := Open(t.TempDir())
	bad := span(9, "bad")
	bad.Start = bad.End - 1000
	bad.End = bad.Start - 1
	if err := j.Append([]core.Span{bad, span(9, "good")}); err != nil {
		t.Fatal(err)
	}
	got, _, _ := j.ReadFrom(Cursor{}, 10)
	if len(got) != 1 || got[0].ID != "good" {
		t.Fatalf("got %+v", got)
	}
}

func TestSinceFiltersAndCoversEveryBatch(t *testing.T) {
	j, _ := Open(t.TempDir())
	var spans []core.Span
	for i := 0; i < 2500; i++ {
		spans = append(spans, span(9, "x"))
	}
	spans = append(spans, span(10, "y"))
	if err := j.Append(spans); err != nil {
		t.Fatal(err)
	}
	total := 0
	err := j.Since(time.Date(2026, 10, 1, 0, 0, 0, 0, time.UTC), func(s []core.Span) error {
		total += len(s)
		return nil
	})
	if err != nil || total != 1 {
		t.Fatalf("total=%d err=%v", total, err)
	}
	total = 0
	j.Since(time.Time{}, func(s []core.Span) error { total += len(s); return nil })
	if total != 2501 {
		t.Fatalf("total=%d", total)
	}
}
