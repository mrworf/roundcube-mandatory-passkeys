#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-or-later
# Executed by the official Apache entrypoint before it populates the document root.
set -eu
hooks=/entrypoint-tasks
php "$hooks/check-version.php" /usr/src/roundcubemail
install -m 0644 "$hooks/check.php" /opt/check.php
install -m 0644 "$hooks/guard.conf" /etc/apache2/conf-enabled/guard.conf
printf 'display_errors=Off\nzend.exception_ignore_args=On\nsession.cookie_httponly=On\n' > /usr/local/etc/php/conf.d/mandatory.ini
# Native Roundcube URLs can contain request tokens.
sed -i 's@^\s*CustomLog .*@CustomLog /proc/self/fd/1 "%t %m %U %>s"@' /etc/apache2/sites-available/000-default.conf
# Link only the site overrides. The original directory stays read-only.
for f in /etc/roundcube-site/*.php; do
    test -f "$f" || continue
    name=$(basename "$f")
    case "$name" in *[!a-zA-Z0-9._-]*|zz-passkeys.php) echo 'Unsupported site override name' >&2; exit 1;; esac
    ln -sf "$f" "/var/roundcube/config/$name"
done
ln -sf "$hooks/config.php" /var/roundcube/config/zz-passkeys.php
cp -a "$hooks/passkeys" /usr/src/roundcubemail/plugins/
