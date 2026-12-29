#!/bin/sh
set -eu
cd "$(dirname "$0")"
./run.sh
./upgrade.sh
npm ci --ignore-scripts
./start.sh
./browser.sh
