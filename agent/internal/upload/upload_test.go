package upload

import (
	"context"
	"encoding/json"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"

	"github.com/CydZBS/chronik/agent/internal/core"
)

func TestSendPostsTheExpectedBatch(t *testing.T) {
	var got map[string]any
	var auth string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		auth = r.Header.Get("Authorization")
		body, _ := io.ReadAll(r.Body)
		json.Unmarshal(body, &got)
		io.WriteString(w, `{"accepted":1,"duplicates":0}`)
	}))
	defer srv.Close()

	c := Client{URL: srv.URL, Token: "tst-abcdef-123456", Version: "dev", HTTP: srv.Client()}
	res, err := c.Send(context.Background(), []core.Span{{ID: "a", App: "code.exe", EndReason: "idle"}}, []int64{60000})
	if err != nil || res.Accepted != 1 {
		t.Fatalf("res=%+v err=%v", res, err)
	}
	if auth != "Bearer tst-abcdef-123456" {
		t.Fatalf("auth = %q", auth)
	}
	for _, field := range []string{"agent_version", "sent_at", "spans", "heartbeats"} {
		if _, ok := got[field]; !ok {
			t.Fatalf("missing %s in %v", field, got)
		}
	}
	span := got["spans"].([]any)[0].(map[string]any)
	if _, ok := span["profile"]; ok {
		t.Fatalf("an empty profile must be left out: %v", span)
	}
}

func TestEmptyListsAreNotNull(t *testing.T) {
	var body string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		data, _ := io.ReadAll(r.Body)
		body = string(data)
		io.WriteString(w, `{"accepted":0,"duplicates":0}`)
	}))
	defer srv.Close()
	c := Client{URL: srv.URL, Token: "tst-abcdef-123456", Version: "dev", HTTP: srv.Client()}
	if _, err := c.Send(context.Background(), nil, nil); err != nil {
		t.Fatal(err)
	}
	if strings.Contains(body, "null") {
		t.Fatalf("body = %s", body)
	}
}

func TestSendReportsRefusalWithoutTheToken(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusUnauthorized)
		io.WriteString(w, `{"error":"unauthorized"}`)
	}))
	defer srv.Close()
	c := Client{URL: srv.URL, Token: "tst-abcdef-123456", Version: "dev", HTTP: srv.Client()}
	_, err := c.Send(context.Background(), nil, nil)
	if err == nil || !strings.Contains(err.Error(), "401") || strings.Contains(err.Error(), c.Token) {
		t.Fatalf("err = %v", err)
	}
}

func TestRedirectIsRefusedAndNeverFollowed(t *testing.T) {
	var followed bool
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/elsewhere" {
			followed = true
			return
		}
		w.Header().Set("Location", "/elsewhere")
		w.WriteHeader(http.StatusTemporaryRedirect)
	}))
	defer srv.Close()
	c := Client{URL: srv.URL, Token: "tst-abcdef-123456", Version: "dev"}
	if _, err := c.Send(context.Background(), nil, nil); err == nil || !strings.Contains(err.Error(), "307") {
		t.Fatalf("err = %v", err)
	}
	if followed {
		t.Fatal("the redirect was followed")
	}
}

// A server that moved keeps answering on a kept-alive connection: every
// upload must open its own, so it resolves the name again, success or not.
func TestEveryUploadOpensANewConnection(t *testing.T) {
	var status atomic.Int32
	status.Store(http.StatusOK)
	srv := httptest.NewUnstartedServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		io.ReadAll(r.Body)
		w.WriteHeader(int(status.Load()))
		io.WriteString(w, `{"accepted":0,"duplicates":0}`)
	}))
	var opened atomic.Int32
	srv.Config.ConnState = func(_ net.Conn, state http.ConnState) {
		if state == http.StateNew {
			opened.Add(1)
		}
	}
	srv.Start()
	defer srv.Close()
	c := Client{URL: srv.URL, Token: "tst-abcdef-123456", Version: "dev"}

	for range 2 {
		if _, err := c.Send(context.Background(), nil, nil); err != nil {
			t.Fatal(err)
		}
	}
	status.Store(http.StatusNotFound)
	if _, err := c.Send(context.Background(), nil, nil); err == nil {
		t.Fatal("a 404 must fail")
	}
	if n := opened.Load(); n != 3 {
		t.Fatalf("each upload must open its own connection, opened %d", n)
	}
}
