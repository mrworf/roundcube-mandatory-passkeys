#!/bin/sh
# Export only the plugin and its locked dependency from a fresh build stage.
set -eu
cd "$(dirname "$0")/.."
version=$(git describe --tags --always --dirty)
mkdir -p dist
archive="dist/passkeys-$version.tar.gz"
image=$(docker build -q -f deploy/Dockerfile .)
docker run --rm --network none --entrypoint tar "$image" -C /usr/src/roundcubemail/plugins -czf - passkeys > "$archive"
tar -tzf "$archive" | grep -q '^passkeys/vendor/lbuchs/webauthn/LICENSE'
tar -tzf "$archive" | grep -q '^passkeys/passkeys.php$'
sha256sum "$archive" > "$archive.sha256"
cat "$archive.sha256"
