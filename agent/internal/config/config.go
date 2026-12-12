// Package config locates the agent's data and reads its settings.
package config

import (
	"encoding/json"
	"errors"
	"fmt"
	"net/url"
	"os"
	"path/filepath"
	"strings"
)

// Config lives in the data directory, protected by the ACL of %LOCALAPPDATA%.
type Config struct {
	URL   string `json:"url"`
	Token string `json:"token"`
}

// Dir returns the data directory: CHRONIK_HOME, or %LOCALAPPDATA%\Chronik.
func Dir() (string, error) {
	if dir := os.Getenv("CHRONIK_HOME"); dir != "" {
		return dir, nil
	}
	base := os.Getenv("LOCALAPPDATA")
	if base == "" {
		return "", errors.New("config: LOCALAPPDATA is not set")
	}
	return filepath.Join(base, "Chronik"), nil
}

// Load reads and checks the configuration in dir.
func Load(dir string) (Config, error) {
	var c Config
	data, err := os.ReadFile(filepath.Join(dir, "config.json"))
	if err != nil {
		return c, fmt.Errorf("config: %w", err)
	}
	if err := json.Unmarshal(data, &c); err != nil {
		return c, fmt.Errorf("config: %w", err)
	}
	return c, c.Check()
}

// Save writes the configuration to dir.
func Save(dir string, c Config) error {
	if err := c.Check(); err != nil {
		return err
	}
	data, err := json.Marshal(c)
	if err != nil {
		return fmt.Errorf("config: %w", err)
	}
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return fmt.Errorf("config: %w", err)
	}
	if err := os.WriteFile(filepath.Join(dir, "config.json"), data, 0o600); err != nil {
		return fmt.Errorf("config: %w", err)
	}
	return nil
}

// CleanURL trims what a copy and paste tends to add: spaces and a final slash.
func CleanURL(raw string) string {
	return strings.TrimRight(strings.TrimSpace(raw), "/")
}

// Check refuses an address that is not https, or a missing token.
func (c Config) Check() error {
	u, err := url.Parse(c.URL)
	if err != nil || u.Hostname() == "" {
		return errors.New("config: invalid url") // the parser error would repeat the value
	}
	local := u.Scheme == "http" && u.Hostname() == "127.0.0.1"
	if u.Scheme != "https" && !local {
		return errors.New("config: the server url must use https")
	}
	if u.User != nil || u.RawQuery != "" || u.Fragment != "" {
		return errors.New("config: the server url takes no credentials, query or fragment")
	}
	if c.Token == "" {
		return errors.New("config: missing token")
	}
	return nil
}
