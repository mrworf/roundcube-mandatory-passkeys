#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-or-later
set -eu
for file in config/config.inc.php config/config.docker.inc.php; do
    chown root:www-data "$file"
    chmod 0640 "$file"
done
# Existing document roots go through installto.sh instead of the initial tar copy.
php /entrypoint-tasks/check-version.php "$PWD"
diff -qr --no-dereference /entrypoint-tasks/passkeys plugins/passkeys
