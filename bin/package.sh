#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-or-later
set -eu
exec python3 -ISB "$(dirname "$0")/release.py" "$@"
