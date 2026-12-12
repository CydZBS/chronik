package config

import (
	"strings"
	"testing"
)

const testURL = "https://chronik.example.com"

func TestSaveThenLoad(t *testing.T) {
	dir := t.TempDir()
	in := Config{URL: testURL, Token: "tst-abcdef-123456"}
	if err := Save(dir, in); err != nil {
		t.Fatal(err)
	}
	if out, err := Load(dir); err != nil || out != in {
		t.Fatalf("out=%+v err=%v", out, err)
	}
}

func TestPlainHTTPIsRefused(t *testing.T) {
	err := Save(t.TempDir(), Config{URL: "http://chronik.example.com", Token: "tst-abcdef-123456"})
	if err == nil || !strings.Contains(err.Error(), "https") {
		t.Fatalf("err = %v", err)
	}
}

func TestMissingTokenIsRefused(t *testing.T) {
	if err := Save(t.TempDir(), Config{URL: testURL}); err == nil {
		t.Fatal("expected an error")
	}
}

func TestURLWithoutHostIsRefused(t *testing.T) {
	if err := Save(t.TempDir(), Config{URL: "chronik.example.com", Token: "tst-abcdef-123456"}); err == nil {
		t.Fatal("expected an error")
	}
}

func TestURLExtrasAreRefused(t *testing.T) {
	for _, raw := range []string{"https://u:p@chronik.example.com", "https://chronik.example.com/?a=1", "https://chronik.example.com/#x", "ftp://127.0.0.1"} {
		if err := Save(t.TempDir(), Config{URL: raw, Token: "tst-abcdef-123456"}); err == nil {
			t.Fatalf("%s: expected an error", raw)
		}
	}
	if err := Save(t.TempDir(), Config{URL: "http://127.0.0.1:8080", Token: "tst-abcdef-123456"}); err != nil {
		t.Fatalf("local http: %v", err)
	}
}

func TestCleanURL(t *testing.T) {
	if got := CleanURL("  https://chronik.example.com/ \r\n"); got != testURL {
		t.Fatalf("got %q", got)
	}
}

func TestDirPrefersChronikHome(t *testing.T) {
	t.Setenv("CHRONIK_HOME", "/data/chronik")
	if dir, err := Dir(); err != nil || dir != "/data/chronik" {
		t.Fatalf("dir=%q err=%v", dir, err)
	}
}
