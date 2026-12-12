// Package journal keeps spans on disk, append-only, one JSON file per month.
// It survives crashes and network outages, and can rebuild the server.
package journal

import (
	"bufio"
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"time"

	"github.com/CydZBS/chronik/agent/internal/core"
)

const (
	prefix     = "journal-"
	suffix     = ".jsonl"
	cursorName = "cursor.json"
)

// Cursor marks the first byte not yet accepted by the server.
type Cursor struct {
	File   string `json:"file"`
	Offset int64  `json:"offset"`
}

// Journal is safe for one writer and one reader in different goroutines:
// a line only counts once its newline is on disk.
type Journal struct {
	dir string
}

// Open prepares the journal directory.
func Open(dir string) (*Journal, error) {
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return nil, fmt.Errorf("journal: %w", err)
	}
	return &Journal{dir: dir}, nil
}

// Append stores spans in the file of the month of their start time.
func (j *Journal) Append(spans []core.Span) error {
	for _, span := range spans {
		line, err := json.Marshal(span)
		if err != nil {
			return fmt.Errorf("journal: %w", err)
		}
		name := prefix + time.UnixMilli(span.Start).UTC().Format("2006-01") + suffix
		if err := appendLine(filepath.Join(j.dir, name), line); err != nil {
			return err
		}
	}
	return nil
}

func appendLine(path string, line []byte) error {
	file, err := os.OpenFile(path, os.O_CREATE|os.O_APPEND|os.O_RDWR, 0o600)
	if err != nil {
		return fmt.Errorf("journal: %w", err)
	}
	defer file.Close()
	info, err := file.Stat()
	if err != nil {
		return fmt.Errorf("journal: %w", err)
	}
	if info.Size() > 0 {
		// A crash can leave a line without its newline: it must not swallow this one.
		last := make([]byte, 1)
		if _, err := file.ReadAt(last, info.Size()-1); err != nil {
			return fmt.Errorf("journal: %w", err)
		}
		if last[0] != '\n' {
			line = append([]byte{'\n'}, line...)
		}
	}
	if _, err := file.Write(append(line, '\n')); err != nil {
		return fmt.Errorf("journal: %w", err)
	}
	return file.Close()
}

// Cursor reads the saved position. A missing cursor means nothing was sent.
func (j *Journal) Cursor() (Cursor, error) {
	var c Cursor
	data, err := os.ReadFile(filepath.Join(j.dir, cursorName))
	if errors.Is(err, fs.ErrNotExist) {
		return c, nil
	}
	if err != nil {
		return c, fmt.Errorf("cursor: %w", err)
	}
	if err := json.Unmarshal(data, &c); err != nil {
		return c, fmt.Errorf("cursor: %w", err)
	}
	return c, nil
}

// SaveCursor replaces the position atomically.
func (j *Journal) SaveCursor(c Cursor) error {
	data, err := json.Marshal(c)
	if err != nil {
		return fmt.Errorf("cursor: %w", err)
	}
	tmp := filepath.Join(j.dir, cursorName+".tmp")
	if err := os.WriteFile(tmp, data, 0o600); err != nil {
		return fmt.Errorf("cursor: %w", err)
	}
	if err := os.Rename(tmp, filepath.Join(j.dir, cursorName)); err != nil {
		return fmt.Errorf("cursor: %w", err)
	}
	return nil
}

// ReadFrom returns up to limit spans after c, and the cursor that follows them.
func (j *Journal) ReadFrom(c Cursor, limit int) ([]core.Span, Cursor, error) {
	files, err := j.files()
	if err != nil {
		return nil, c, err
	}
	var spans []core.Span
	for _, name := range files {
		if name < c.File {
			continue
		}
		offset := int64(0)
		if name == c.File {
			offset = c.Offset
		}
		got, next, err := readFile(filepath.Join(j.dir, name), offset, limit-len(spans))
		if err != nil {
			return nil, c, err
		}
		spans = append(spans, got...)
		c = Cursor{File: name, Offset: next}
		if len(spans) >= limit {
			break
		}
	}
	return spans, c, nil
}

func readFile(path string, offset int64, limit int) ([]core.Span, int64, error) {
	file, err := os.Open(path)
	if err != nil {
		return nil, offset, fmt.Errorf("journal: %w", err)
	}
	defer file.Close()
	if _, err := file.Seek(offset, 0); err != nil {
		return nil, offset, fmt.Errorf("journal: %w", err)
	}
	reader := bufio.NewReader(file)
	var spans []core.Span
	for len(spans) < limit {
		line, err := reader.ReadBytes('\n')
		if err != nil {
			break // end of file, or a line still being written
		}
		offset += int64(len(line))
		if len(bytes.TrimSpace(line)) == 0 {
			continue
		}
		var span core.Span
		// The line stays on disk, but the server refuses a whole batch for one
		// bad span: a torn line or a wrong clock must not block what follows.
		if err := json.Unmarshal(line, &span); err != nil || !span.Valid(time.Now()) {
			continue
		}
		spans = append(spans, span)
	}
	return spans, offset, nil
}

// Since returns every span that started at or after from, for a replay.
func (j *Journal) Since(from time.Time, visit func([]core.Span) error) error {
	const batch = 1000
	cursor := Cursor{}
	limit := from.UnixMilli()
	for {
		spans, next, err := j.ReadFrom(cursor, batch)
		if err != nil {
			return err
		}
		var kept []core.Span
		for _, span := range spans {
			if span.Start >= limit {
				kept = append(kept, span)
			}
		}
		if len(kept) > 0 {
			if err := visit(kept); err != nil {
				return err
			}
		}
		if len(spans) < batch {
			return nil
		}
		cursor = next
	}
}

func (j *Journal) files() ([]string, error) {
	matches, err := filepath.Glob(filepath.Join(j.dir, prefix+"*"+suffix))
	if err != nil {
		return nil, fmt.Errorf("journal: %w", err)
	}
	names := make([]string, len(matches))
	for i, match := range matches {
		names[i] = filepath.Base(match)
	}
	sort.Strings(names)
	return names, nil
}
