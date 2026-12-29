#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-or-later
# Run after Roundcube and plugin migrations. Never put a password in argv or SQL logs.
set -eu
cd "$(dirname "$0")"
umask 077
service=${MP_DB_SERVICE:-roundcubedb}
secrets=${MP_SECRET_DIR:-secrets}
owner=${MP_DB_OWNER:-$(cat "$secrets/db-user")}
sql() {
    docker compose exec -T "$service" psql -X -q -v ON_ERROR_STOP=1 -U "$owner" -d roundcube "$@"
}
sql < roles.sql
for role in mp_web mp_admin mp_cleanup_worker; do
    password=$(cat "$secrets/$role-password")
    case "$password" in *[!0-9a-f]*) exit 1;; esac
    test "${#password}" = 64
    printf '%s\n%s\n' "$password" "$password" | sql -c "\\password $role"
done
