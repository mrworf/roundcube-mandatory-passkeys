#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-or-later
set -eu
cd "$(dirname "$0")"
if [ -z "${CHROME_BIN:-}" ]; then
    for shell in "$HOME"/.cache/ms-playwright/chromium_headless_shell-*/chrome-headless-shell-linux64/chrome-headless-shell; do
        if [ -x "$shell" ]; then export CHROME_BIN="$shell"; fi
    done
fi
node browser.mjs
