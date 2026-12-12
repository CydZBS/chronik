//go:build !windows

package probe

import "errors"

// New is only available on Windows.
func New(Options) (Probe, error) {
	return nil, errors.New("probe: Windows only")
}
