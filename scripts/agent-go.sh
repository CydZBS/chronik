#!/usr/bin/env bash
# Runs the Go toolchain from a pinned image: no local Go install is needed.
set -euo pipefail
IMAGE=golang:1.26-bookworm@sha256:23ce71337b726608afb1bc00986e630a05034a87a87ea1fc2cd1ae5cf33387eb
ROOT=$(cd "$(dirname "$0")/.." && pwd)
exec docker run --rm -u "$(id -u):$(id -g)" \
  -v "$ROOT:/src" -w /src/agent \
  -v chronik-go-cache:/cache -e GOCACHE=/cache/build -e GOMODCACHE=/cache/mod \
  -e GOOS -e GOARCH -e CGO_ENABLED=0 \
  "$IMAGE" "$@"
