# Publish a release

Use [the Portainer guide](PORTAINER.md) to install a release. This page is for maintainers.

## Before the first tag

- Restrict creation, changes and deletion of `v*` tags to trusted maintainers. Protect `main` and review workflow changes. A tag must point to a commit on `main`.
- Set up the GitHub [release environment](https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/manage-environments). Limit it to release tags. Configure a required reviewer if you want a pause to inspect the image report. The workflow does not create a review rule.
- Allow the publishing job to publish releases and obtain a GitHub OIDC identity. GitHub issues temporary credentials. The job uses [Cosign](https://docs.sigstore.dev/cosign/signing/signing_with_blobs/) for keyless signing. It needs no long-lived signing key or registry token.
- Enable [immutable releases](https://docs.github.com/en/code-security/supply-chain-security/understanding-your-software-supply-chain/immutable-releases) in GitHub.

## Create a release

Choose an unused stable version in the form `vMAJOR.MINOR.PATCH`. Check the target commit and the results of both workflows on `main`. The following example **publishes a release** when the gates pass. Replace the example tag.

```sh
git fetch origin main --tags
git log -1 origin/main
git tag -a v1.0.0 origin/main -m "Release v1.0.0"
git push origin refs/tags/v1.0.0
```

The [release workflow](../.github/workflows/release.yml) calls both test and dependency workflows on that tag. It checks database permissions and migrations, runs GreenMail with Chromium, rehearses the deployment on isolated networks and verifies the archive. The rehearsal uses synthetic accounts and a temporary proxy. It has no access to the live site.

The runner builds the plugin once and packages it with startup hooks, SQL and gateway configuration. [The bundle builder](../bin/bundle.py) writes the exact GitHub release URL and archive checksum into `stack.yaml`. GreenMail uses that bundle with the official Roundcube Apache image. The [deployment rehearsal](../tests/deployment.py) uses a local HTTPS server. It checks a bad download, installation, offline reuse, key preservation and denial of access when the plugin is missing.

Trivy scans the upstream Linux amd64 image used by GreenMail. Fixable high and critical findings block publication. Review remaining advisories in the Actions artifact `image-reports`. Composer checks the plugin lock file separately. These checks exclude the gateway, PostgreSQL, Redis and optional site plugins.

The candidate expires after seven days. Only the publishing job gets write access. It compares the plugin, startup files and stack with the tagged commit and checks that the tag still points there. It signs and verifies the checksum list before creating the GitHub release. The official image stays on Docker Hub.

## What to distribute

| File | Purpose |
|---|---|
| `stack.yaml` | Ready to paste into Portainer after verification |
| `passkeys-vX.Y.Z-deploy.tar.gz` | Plugin and support files downloaded automatically by the stack |
| `passkeys-COMMIT.tar.gz`, `.manifest.json` and `.sha256` | Plugin, CLI and locked dependency for [offline verification](OPERATIONS.md#build-and-verify-the-plugin-archive) |
| `roundcube-image.txt` | Official Roundcube image digest tested for this release |
| `image.cdx.json`, `plugin.cdx.json` and `vulnerabilities.json` | Separate software inventories and the upstream image advisory report |
| `SHA256SUMS` and `SHA256SUMS.sigstore.json` | Checksums for all nine files and the signature bundle |

After publication, [verify the release](PORTAINER.md#2-verify-a-release) from a separate directory. Keep the assets public so the installer can download the archive without credentials. Use a new version for any correction. Never move a published tag.
