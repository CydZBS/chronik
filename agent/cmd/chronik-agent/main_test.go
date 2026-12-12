package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/CydZBS/chronik/agent/internal/config"
)

const (
	testURL   = "https://chronik.example.com"
	testToken = "tst-abcdef-123456"
)

func writeToken(t *testing.T, value string) string {
	t.Helper()
	path := filepath.Join(t.TempDir(), "chronik-token-pc.txt")
	if err := os.WriteFile(path, []byte(value), 0o600); err != nil {
		t.Fatal(err)
	}
	return path
}

func TestFirstInstallTakesTheURL(t *testing.T) {
	cfg, err := installConfig(t.TempDir(), writeToken(t, testToken+"\r\n"), " "+testURL+"/ ")
	if err != nil || cfg != (config.Config{URL: testURL, Token: testToken}) {
		t.Fatalf("cfg=%+v err=%v", cfg, err)
	}
}

func TestFirstInstallNeedsAnURL(t *testing.T) {
	_, err := installConfig(t.TempDir(), writeToken(t, testToken), "")
	if err == nil || !strings.Contains(err.Error(), "adresse") {
		t.Fatalf("err = %v", err)
	}
}

func TestNewTokenKeepsTheInstalledURL(t *testing.T) {
	dir := t.TempDir()
	if err := config.Save(dir, config.Config{URL: testURL, Token: "old-abcdef-123456"}); err != nil {
		t.Fatal(err)
	}
	cfg, err := installConfig(dir, writeToken(t, testToken), "")
	if err != nil || cfg != (config.Config{URL: testURL, Token: testToken}) {
		t.Fatalf("cfg=%+v err=%v", cfg, err)
	}
}

func TestUpdateKeepsEverything(t *testing.T) {
	dir := t.TempDir()
	want := config.Config{URL: testURL, Token: testToken}
	if err := config.Save(dir, want); err != nil {
		t.Fatal(err)
	}
	cfg, err := installConfig(dir, filepath.Join(t.TempDir(), "absent.txt"), "")
	if err != nil || cfg != want {
		t.Fatalf("cfg=%+v err=%v", cfg, err)
	}
}

func TestUpdateCanMoveTheServer(t *testing.T) {
	dir := t.TempDir()
	if err := config.Save(dir, config.Config{URL: "https://old.example.com", Token: testToken}); err != nil {
		t.Fatal(err)
	}
	cfg, err := installConfig(dir, filepath.Join(t.TempDir(), "absent.txt"), testURL)
	if err != nil || cfg != (config.Config{URL: testURL, Token: testToken}) {
		t.Fatalf("cfg=%+v err=%v", cfg, err)
	}
}

func TestNothingToInstall(t *testing.T) {
	if _, err := installConfig(t.TempDir(), filepath.Join(t.TempDir(), "absent.txt"), testURL); err == nil {
		t.Fatal("expected an error")
	}
}

func TestPlainHTTPIsRefusedBeforeAnything(t *testing.T) {
	if _, err := installConfig(t.TempDir(), writeToken(t, testToken), "http://chronik.example.com"); err == nil {
		t.Fatal("expected an error")
	}
}
