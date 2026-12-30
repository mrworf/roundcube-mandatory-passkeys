#!/usr/bin/env bash
# SPDX-License-Identifier: GPL-3.0-or-later
# Invoked only by the tag workflow after both reusable workflows pass.
set -euo pipefail
[[ ${GITHUB_ACTIONS:-} == true && ${GITHUB_EVENT_NAME:-} == push && ${GITHUB_REF_TYPE:-} == tag ]]
tag=$GITHUB_REF_NAME
[[ $tag =~ ^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ ]]
test "$(git rev-parse HEAD)" = "$GITHUB_SHA"
# Resolve annotated and lightweight tags again after any environment review.
test "$(gh api "repos/$GITHUB_REPOSITORY/commits/$tag" --jq .sha)" = "$GITHUB_SHA"
cd dist
files=("passkeys-$GITHUB_SHA.tar.gz" "passkeys-$GITHUB_SHA.tar.gz.manifest.json"
       "passkeys-$GITHUB_SHA.tar.gz.sha256" "passkeys-$tag-deploy.tar.gz" stack.yaml
       roundcube-image.txt image.cdx.json plugin.cdx.json vulnerabilities.json)
sha256sum "${files[@]}" > SHA256SUMS
cosign sign-blob --yes --bundle SHA256SUMS.sigstore.json SHA256SUMS
identity="https://github.com/$GITHUB_REPOSITORY/.github/workflows/release.yml@refs/tags/$tag"
issuer=https://token.actions.githubusercontent.com
cosign verify-blob --certificate-identity "$identity" --certificate-oidc-issuer "$issuer" \
    --bundle SHA256SUMS.sigstore.json SHA256SUMS
sha256sum --check SHA256SUMS
gh release create "$tag" --verify-tag --generate-notes --title "Mandatory passkeys $tag" \
    --notes "Use **stack.yaml** in Portainer with the official Roundcube Apache image. See the [setup guide](https://github.com/$GITHUB_REPOSITORY/blob/$GITHUB_SHA/docs/PORTAINER.md). Verify the signed SHA256SUMS before trusting the stack. The installer downloads and verifies the plugin automatically.

The official image tested for this release is recorded in roundcube-image.txt. Review its advisories in vulnerabilities.json. The plugin inventory is in plugin.cdx.json." \
    "${files[@]}" SHA256SUMS SHA256SUMS.sigstore.json
