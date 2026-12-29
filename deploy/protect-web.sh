#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-or-later
set -eu
for file in config/config.inc.php config/config.docker.inc.php; do
    chown root:www-data "$file"
    chmod 0640 "$file"
done
