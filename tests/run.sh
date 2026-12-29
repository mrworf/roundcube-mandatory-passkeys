#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-or-later
set -eu
export COMPOSE_FILE=compose.yaml
cd "$(dirname "$0")"
trap 'docker compose down -v' EXIT
docker compose up --build --abort-on-container-exit --exit-code-from suite
