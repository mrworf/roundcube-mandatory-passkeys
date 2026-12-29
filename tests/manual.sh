#!/bin/sh
set -eu
cd "$(dirname "$0")"
mkdir -p -m 700 manual
if [ ! -f manual/key.pem ]; then
    openssl req -x509 -nodes -newkey rsa:3072 -days 5 -subj /CN=webmail.localhost -addext subjectAltName=DNS:webmail.localhost -keyout manual/key.pem -out manual/cert.pem 2>/dev/null
fi
for name in server session; do
    test -s manual/$name || openssl rand -hex 32 > manual/$name
done
docker compose -f integration.yaml -f real.yaml up -d --build web gateway
