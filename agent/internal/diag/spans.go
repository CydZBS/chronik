package diag

import (
	"bufio"
	"encoding/json"
	"fmt"
	"io"
	"time"

	"github.com/CydZBS/chronik/agent/internal/core"
	"github.com/CydZBS/chronik/agent/internal/probe"
)

// Spans rebuilds the spans of a trace with the live agent's Builder. A record
// only tells whether input changed, so the tick is rebuilt from that flag.
func Spans(trace io.Reader) ([]core.Span, error) {
	var builder core.Builder
	var spans []core.Span
	var tick uint32
	scanner := bufio.NewScanner(trace)
	for scanner.Scan() {
		var r Record
		if err := json.Unmarshal(scanner.Bytes(), &r); err != nil {
			return nil, fmt.Errorf("trace: %w", err)
		}
		if r.InputChanged {
			tick++
		}
		spans = append(spans, builder.Feed(probe.Sample{
			At:           r.TS,
			InputTick:    tick,
			InputAge:     time.Duration(r.InputAgeMS) * time.Millisecond,
			App:          r.App,
			AUMID:        r.AUMID,
			SessionState: r.Session,
			Locked:       r.Locked,
		})...)
	}
	if err := scanner.Err(); err != nil {
		return nil, fmt.Errorf("trace: %w", err)
	}
	return append(spans, builder.Flush("stop")...), nil
}
