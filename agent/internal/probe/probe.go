// Package probe reads what the operating system knows about user activity.
// Window titles are never exposed: they may contain client or personal data.
package probe

import "time"

// Sample is one reading of the session state.
type Sample struct {
	At            time.Time
	InputTick     uint32 // raw GetLastInputInfo tick: compare with !=, never >
	InputAge      time.Duration
	App           string // executable base name, lower case
	AUMID         string // AppUserModelID of the foreground window
	TitleProfile  string // known profile name found at the end of the title
	SessionState  string
	Locked        bool
	Remote        bool
	ProbeWarnings []string
}

// Options configures a Probe.
type Options struct {
	// ProfileNames are compared to the title suffix, which is then discarded.
	ProfileNames []string
}

// Probe returns one Sample per call.
type Probe interface {
	Read() (Sample, error)
}
