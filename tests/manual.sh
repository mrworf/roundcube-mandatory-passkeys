#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-or-later
set -eu
cd "$(dirname "$0")"
mkdir -p -m 700 manual
if [ ! -f manual/key.pem ]; then
    openssl req -x509 -nodes -newkey rsa:3072 -days 5 -subj /CN=webmail.localhost -addext subjectAltName=DNS:webmail.localhost -keyout manual/key.pem -out manual/cert.pem 2>/dev/null
fi
for name in server session; do
    test -s manual/$name || openssl rand -hex 32 > manual/$name
done
export COMPOSE_FILE=integration.yaml:real.yaml
# Keep PostgreSQL and Redis running while updating roles and schema.
docker compose stop gateway web cleanup
python3 -ISB stage.py manual
./provision.sh manual
docker compose up -d --no-recreate cache mail
# Apply a new budget without restarting the volatile pilot session store.
docker compose exec -T cache redis-cli CONFIG SET maxmemory "${MP_REDIS_MEMORY:-256mb}" maxmemory-policy noeviction | grep -qx OK
docker compose up --no-deps --force-recreate -d web cleanup gateway
