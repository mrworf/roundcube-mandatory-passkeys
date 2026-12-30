#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-or-later
# Runs only in a short-lived PostgreSQL client, with no public or outbound network.
set -eu
umask 077
cd /entrypoint-tasks
sql() {
    psql -XAtq -v ON_ERROR_STOP=1 "$@"
}
test "$(sql -c "SELECT current_database()")" = roundcube
test "$(sql -c "SELECT value FROM public.system WHERE name='roundcube-version'")" = 2025092300 || {
    echo "Unsupported Roundcube database. Rehearse its upgrade separately." >&2
    exit 1
}
exists=$(sql -c "SELECT to_regclass('public.mp_account') IS NOT NULL")
if [ "$exists" = f ]; then
    # Do not assume unrelated roles with the same names belong to this installation.
    test "$(sql -c "SELECT count(*) FROM pg_roles WHERE rolname IN ('mp_web','mp_admin','mp_cleanup_worker')")" = 0 || {
        echo "Reserved roles already exist. Check the database and backup." >&2
        exit 1
    }
    for file in web/wrapping_key web/session_key web/mp_password admin/mp_password worker/mp_password; do
        if [ ! -e "/keys/$file" ]; then
            (set -C; od -An -N32 -tx1 /dev/urandom | tr -d ' \n' > "/keys/$file")
        fi
    done
fi
for file in web/wrapping_key web/session_key web/mp_password admin/mp_password worker/mp_password; do
    grep -Eq '^[0-9a-f]{64}$' "/keys/$file" || {
        echo "Missing or invalid $file. Restore the matching key volumes." >&2
        exit 1
    }
done
! cmp -s /keys/web/wrapping_key /keys/web/session_key || exit 1
# www-data in the official Debian Apache image.
chgrp 33 /keys/web /keys/web/wrapping_key /keys/web/session_key
chmod 0750 /keys/web
chmod 0440 /keys/web/wrapping_key /keys/web/session_key
chmod 0600 /keys/*/mp_password
if [ "$exists" = f ]; then
    sql < schema.sql
fi
# Refuse an unknown or older plugin schema. Never upgrade an existing site implicitly.
sql -c 'SELECT operation_id,credential_ref FROM mp_cleanup LIMIT 0; SELECT authorizer_ref,removed_sessions FROM mp_audit LIMIT 0'
if [ "$exists" = f ] || [ ! -e /keys/web/provisioned ]; then
    sql < roles.sql
    for pair in web:mp_web admin:mp_admin worker:mp_cleanup_worker; do
        password=$(cat "/keys/${pair%:*}/mp_password")
        printf '%s\n%s\n' "$password" "$password" | sql -c "\\password ${pair#*:}"
    done
fi
sql < permissions.sql
for pair in web:mp_web admin:mp_admin worker:mp_cleanup_worker; do
    PGUSER="${pair#*:}" PGPASSWORD="$(cat "/keys/${pair%:*}/mp_password")" psql -Xq -v ON_ERROR_STOP=1 -c 'SELECT 1' >/dev/null
done
touch /keys/web/provisioned
echo "Verified passkey database and service roles."
