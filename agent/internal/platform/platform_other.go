//go:build !windows

package platform

import "errors"

var errWindowsOnly = errors.New("platform: Windows only")

// AttachConsole has nothing to do outside Windows.
func AttachConsole() {}

// SingleInstance always succeeds outside Windows.
func SingleInstance() (bool, error) { return true, nil }

// EnableAutostart is only available on Windows.
func EnableAutostart(string) error { return errWindowsOnly }

// DisableAutostart is only available on Windows.
func DisableAutostart() error { return errWindowsOnly }

// StopOthers is only available on Windows.
func StopOthers() error { return errWindowsOnly }

// StartDetached is only available on Windows.
func StartDetached(string, ...string) error { return errWindowsOnly }
