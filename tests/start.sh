#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-or-later
set -eu
cd "$(dirname "$0")"
mkdir -p local
openssl req -x509 -nodes -newkey rsa:2048 -days 5 -subj /CN=localhost -addext subjectAltName=DNS:localhost -keyout local/key.pem -out local/cert.pem 2>/dev/null
for key in session server; do
    test -s local/$key || openssl rand -hex 32 > local/$key
done
docker compose -f integration.yaml stop gateway web
python3 -ISB stage.py local
./provision.sh lab
docker compose -f integration.yaml up -d cache mail
docker compose -f integration.yaml up --no-deps --force-recreate -d web gateway
for attempt in $(seq 1 60); do
    if curl --cacert local/cert.pem -fs https://localhost:8943/ | grep -q 'id="mp-sign"'; then
        exit 0
    fi
    sleep 1
done
echo "Passkey gate did not become ready" >&2
exit 1
