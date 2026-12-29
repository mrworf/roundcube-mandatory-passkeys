#!/usr/bin/env bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Invoked only by the tag workflow after both reusable workflows pass.
set -euo pipefail
[[ ${GITHUB_ACTIONS:-} == true && ${GITHUB_EVENT_NAME:-} == push && ${GITHUB_REF_TYPE:-} == tag ]]
tag=$GITHUB_REF_NAME
[[ $tag =~ ^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ ]]
repo=ghcr.io/${GITHUB_REPOSITORY,,}
image=$repo:$tag
test "$(git rev-parse HEAD)" = "$GITHUB_SHA"
# Resolve annotated and lightweight tags again after any environment review.
test "$(gh api "repos/$GITHUB_REPOSITORY/commits/$tag" --jq .sha)" = "$GITHUB_SHA"
echo "$GH_TOKEN" | docker login ghcr.io -u "$GITHUB_ACTOR" --password-stdin
trap 'docker logout ghcr.io >/dev/null' EXIT
if result=$(docker manifest inspect "$image" 2>&1); then
    echo 'Image tag already exists. Refusing to overwrite it.' >&2
    exit 1
elif ! grep -Eqi 'no such manifest|manifest unknown|name unknown' <<<"$result"; then
    echo "$result" >&2
    exit 1
fi
docker tag mp-greenmail-web:latest "$image"
docker push --platform linux/amd64 "$image" | tee "$RUNNER_TEMP/image-push.log"
digest=$(awk '/digest: sha256:/ {print $3}' "$RUNNER_TEMP/image-push.log")
[[ $digest =~ ^sha256:[0-9a-f]{64}$ ]]
ref="$repo@$digest"
test "$(docker manifest inspect "$ref" | jq -r .config.digest)" = "$(docker image inspect -f '{{.Id}}' "$image")"
cosign sign --yes "$ref"

python3 -B bin/bundle.py "$tag" "$ref"
cd dist
printf '%s\n' "$ref" > image.txt
files=("passkeys-$GITHUB_SHA.tar.gz" "passkeys-$GITHUB_SHA.tar.gz.manifest.json"
       "passkeys-$GITHUB_SHA.tar.gz.sha256" "passkeys-$tag-deploy.tar.gz"
       image.txt image.cdx.json vulnerabilities.json)
sha256sum "${files[@]}" > SHA256SUMS
cosign sign-blob --yes --bundle SHA256SUMS.sigstore.json SHA256SUMS
identity="https://github.com/$GITHUB_REPOSITORY/.github/workflows/release.yml@refs/tags/$tag"
issuer=https://token.actions.githubusercontent.com
cosign verify --certificate-identity "$identity" --certificate-oidc-issuer "$issuer" "$ref" >/dev/null
cosign verify-blob --certificate-identity "$identity" --certificate-oidc-issuer "$issuer" \
    --bundle SHA256SUMS.sigstore.json SHA256SUMS
sha256sum --check SHA256SUMS
gh release create "$tag" --verify-tag --generate-notes --title "Mandatory passkeys $tag" \
    --notes "For Portainer or Docker Compose, use **passkeys-$tag-deploy.tar.gz** and the [deployment guide](https://github.com/$GITHUB_REPOSITORY/blob/$GITHUB_SHA/docs/PORTAINER.md). The plugin archive alone cannot enforce mandatory sign-in.

Linux amd64 image: \`$ref\`

Review vulnerabilities.json for outstanding advisories. Verify the signed SHA256SUMS before extracting any files." \
    "${files[@]}" SHA256SUMS SHA256SUMS.sigstore.json
