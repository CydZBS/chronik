// Package chrome maps Chrome windows to Chrome profiles.
package chrome

import (
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
)

// App is the Chrome executable, as probe reports it.
const App = "chrome.exe"

var aumidProfile = regexp.MustCompile(`\.UserData\.Profile(\d{1,4})$`)

// Profile is one entry of Chrome's profile cache. E-mail fields are not read.
type Profile struct {
	Dir          string `json:"dir"`
	Name         string `json:"name"`
	ShortcutName string `json:"shortcut_name,omitempty"`
}

// LocalStatePath returns the default location of Chrome's Local State file.
func LocalStatePath() string {
	return filepath.Join(os.Getenv("LOCALAPPDATA"), "Google", "Chrome", "User Data", "Local State")
}

// ParseLocalState extracts the profiles from a Local State document.
func ParseLocalState(data []byte) ([]Profile, error) {
	var state struct {
		Profile struct {
			InfoCache map[string]struct {
				Name         string `json:"name"`
				ShortcutName string `json:"shortcut_name"`
			} `json:"info_cache"`
		} `json:"profile"`
	}
	if err := json.Unmarshal(data, &state); err != nil {
		return nil, fmt.Errorf("local state: %w", err)
	}
	profiles := make([]Profile, 0, len(state.Profile.InfoCache))
	for dir, entry := range state.Profile.InfoCache {
		profiles = append(profiles, Profile{Dir: dir, Name: entry.Name, ShortcutName: entry.ShortcutName})
	}
	sort.Slice(profiles, func(i, j int) bool { return profiles[i].Dir < profiles[j].Dir })
	return profiles, nil
}

// Names lists every display name a window title may end with.
func Names(profiles []Profile) []string {
	seen := map[string]bool{}
	var names []string
	for _, p := range profiles {
		for _, name := range []string{p.Name, p.ShortcutName} {
			if name != "" && !seen[name] {
				seen[name] = true
				names = append(names, name)
			}
		}
	}
	return names
}

// Dir returns the profile directory of a Chrome window, "" when unknown.
// Chromium builds the AppUserModelID from "User Data.<directory>", keeping only
// letters, digits and dots, and leaves it out for the default profile. Real
// values: "Chrome", "Chrome.UserData.Profile1". The format is internal to Chromium.
func Dir(app, aumid string) string {
	if app != App || aumid == "" {
		return ""
	}
	if m := aumidProfile.FindStringSubmatch(aumid); m != nil {
		return "Profile " + m[1]
	}
	if strings.Contains(aumid, ".UserData.") {
		return ""
	}
	return "Default"
}
