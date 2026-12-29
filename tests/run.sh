#!/bin/sh
set -eu
cd "$(dirname "$0")"
trap 'docker compose down -v' EXIT
docker compose up --build --abort-on-container-exit --exit-code-from suite
