#!/usr/bin/env bash
# Tests the agent, then cross-compiles chronik-agent.exe into dist/.
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd)
VERSION=$(git -C "$ROOT" describe --always --dirty 2>/dev/null || echo dev)
mkdir -p "$ROOT/dist"
"$ROOT/scripts/agent-go.sh" go test ./...
export GOOS=windows GOARCH=amd64
"$ROOT/scripts/agent-go.sh" go vet ./...
"$ROOT/scripts/agent-go.sh" go build -trimpath \
  -ldflags "-s -w -H windowsgui -X main.version=$VERSION" \
  -o /src/dist/chronik-agent.exe ./cmd/chronik-agent
ls -l "$ROOT/dist/chronik-agent.exe"
