#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-or-later
set -eu
cd "$(dirname "$0")"
./run.sh
./upgrade.sh
npm ci --ignore-scripts
./start.sh
./browser.sh
