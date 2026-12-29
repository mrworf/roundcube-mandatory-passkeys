#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-or-later
# Only for the two local test stacks. Their PostgreSQL volumes are tmpfs.
set -eu
cd "$(dirname "$0")"
case "${1:-}" in
  lab) export COMPOSE_FILE="$PWD/integration.yaml" MP_SECRET_DIR="$PWD/.lab-secrets";;
  manual) export COMPOSE_FILE="$PWD/integration.yaml:$PWD/real.yaml" MP_SECRET_DIR="$PWD/manual";;
  *) exit 2;;
esac
export MP_DB_SERVICE=db MP_DB_OWNER=postgres
../deploy/create-secrets.sh
umask 077
test -s "$MP_SECRET_DIR/owner-password" || openssl rand -hex 32 > "$MP_SECRET_DIR/owner-password"
docker compose up -d --no-recreate --wait db
sql() {
    docker compose exec -T db psql -X -Atq -U postgres -d roundcube -v ON_ERROR_STOP=1 "$@"
}
# Also rotate the legacy test owner password on an existing tmpfs cluster.
cat "$MP_SECRET_DIR/owner-password" "$MP_SECRET_DIR/owner-password" | sql -c '\password postgres'
if [ "$(sql -c "SELECT to_regclass('public.users') IS NULL")" = t ]; then
    git -C "${ROUNDCUBE_DIR:-../../roundcubemail}" show 1.7.7:SQL/postgres.initial.sql | sql
fi
if [ "$(sql -c "SELECT to_regclass('public.mp_account') IS NULL")" = t ]; then
    sql < ../schema.sql
elif [ "$(sql -c "SELECT count(*) FROM information_schema.columns WHERE table_name='mp_cleanup' AND column_name='operation_id'")" = 0 ]; then
    sql < ../migrations/002.sql
fi
../deploy/provision.sh
