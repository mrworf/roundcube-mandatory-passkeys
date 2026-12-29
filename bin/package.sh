#!/bin/sh
set -eu
exec python3 -ISB "$(dirname "$0")/release.py" "$@"
