// Package upload sends spans and heartbeats to the server. The token can only
// write: nothing here ever reads data back.
package upload

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"time"

	"github.com/CydZBS/chronik/agent/internal/core"
)

const timeout = 30 * time.Second

// A redirect could carry the token to plain http: it counts as a refusal.
//
// Every upload opens a new connection, so it resolves the host name again.
// A kept-alive connection used every minute never goes idle: when the server
// changed IP, the agent kept posting to the old one. One TLS handshake a
// minute costs nothing.
var defaultClient = &http.Client{
	Transport:     newTransport(),
	CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
}

func newTransport() *http.Transport {
	t := http.DefaultTransport.(*http.Transport).Clone()
	t.DisableKeepAlives = true
	return t
}

// Client posts batches to one server.
type Client struct {
	URL     string
	Token   string
	Version string
	HTTP    *http.Client
}

type batch struct {
	AgentVersion string      `json:"agent_version"`
	SentAt       int64       `json:"sent_at"`
	Spans        []core.Span `json:"spans"`
	Heartbeats   []int64     `json:"heartbeats"`
}

// Result is the server's answer to an accepted batch.
type Result struct {
	Accepted   int `json:"accepted"`
	Duplicates int `json:"duplicates"`
}

// Send posts one batch. Sending the same spans twice stores them once.
func (c *Client) Send(ctx context.Context, spans []core.Span, heartbeats []int64) (Result, error) {
	var result Result
	if spans == nil {
		spans = []core.Span{}
	}
	if heartbeats == nil {
		heartbeats = []int64{}
	}
	body, err := json.Marshal(batch{
		AgentVersion: c.Version, SentAt: time.Now().UnixMilli(), Spans: spans, Heartbeats: heartbeats,
	})
	if err != nil {
		return result, fmt.Errorf("upload: %w", err)
	}
	ctx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.URL+"/api/ingest", bytes.NewReader(body))
	if err != nil {
		return result, fmt.Errorf("upload: %w", err)
	}
	req.Header.Set("Authorization", "Bearer "+c.Token)
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("User-Agent", "chronik-agent/"+c.Version)

	client := c.HTTP
	if client == nil {
		client = defaultClient
	}
	res, err := client.Do(req)
	if err != nil {
		return result, fmt.Errorf("upload: %w", err)
	}
	defer res.Body.Close()
	answer, err := io.ReadAll(io.LimitReader(res.Body, 4096))
	if err != nil {
		return result, fmt.Errorf("upload: %w", err)
	}
	if res.StatusCode != http.StatusOK {
		return result, fmt.Errorf("upload: server said %d: %s", res.StatusCode, answer)
	}
	if err := json.Unmarshal(answer, &result); err != nil {
		return result, fmt.Errorf("upload: %w", err)
	}
	return result, nil
}
