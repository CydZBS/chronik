package chrome

import (
	"reflect"
	"testing"
)

const localState = `{"profile":{"info_cache":{
  "Default":{"name":"Perso","shortcut_name":"Perso","user_name":"someone@example.test"},
  "Profile 1":{"name":"Travail"},
  "Profile 12":{"name":"Equipe","shortcut_name":"Equipe Travail"}}}}`

func TestParseLocalStateKeepsNoEmail(t *testing.T) {
	got, err := ParseLocalState([]byte(localState))
	if err != nil {
		t.Fatal(err)
	}
	want := []Profile{
		{Dir: "Default", Name: "Perso", ShortcutName: "Perso"},
		{Dir: "Profile 1", Name: "Travail"},
		{Dir: "Profile 12", Name: "Equipe", ShortcutName: "Equipe Travail"},
	}
	if !reflect.DeepEqual(got, want) {
		t.Fatalf("got %+v", got)
	}
}

func TestParseLocalStateRejectsInvalidJSON(t *testing.T) {
	if _, err := ParseLocalState([]byte("{")); err == nil {
		t.Fatal("expected an error")
	}
}

func TestNamesAreUnique(t *testing.T) {
	profiles, _ := ParseLocalState([]byte(localState))
	got := Names(profiles)
	want := []string{"Perso", "Travail", "Equipe", "Equipe Travail"}
	if !reflect.DeepEqual(got, want) {
		t.Fatalf("got %v", got)
	}
}

func TestDir(t *testing.T) {
	cases := []struct{ app, aumid, want string }{
		{"chrome.exe", "Chrome", "Default"},
		{"chrome.exe", "Chrome.UserData.Profile1", "Profile 1"},
		{"chrome.exe", "Chrome.UserData.Profile12", "Profile 12"},
		{"chrome.exe", "Chrome.ABCDEF.UserData.Profile2", "Profile 2"},
		{"chrome.exe", "Chrome._crx_abcdef.UserData.Profile3", "Profile 3"},
		{"chrome.exe", "Chrome.UserData.GuestProfile", ""},
		{"chrome.exe", "", ""},
		{"calculatorapp.exe", "Microsoft.WindowsCalculator_8wekyb3d8bbwe!App", ""},
		{"code.exe", "Chrome.UserData.Profile1", ""},
	}
	for _, c := range cases {
		if got := Dir(c.app, c.aumid); got != c.want {
			t.Errorf("Dir(%q, %q) = %q, want %q", c.app, c.aumid, got, c.want)
		}
	}
}
