# Publish a release

Use [the Portainer guide](PORTAINER.md) to install a release. This page is for maintainers.

## Before the first tag

- Restrict creation, changes and deletion of `v*` tags to trusted maintainers. Protect `main` and review workflow changes. A tag must point to a commit on `main`.
- Set up the GitHub [release environment](https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/manage-environments). Limit it to release tags. Configure a required reviewer if you want a pause to inspect the image report. The workflow does not create a review rule.
- Allow the publishing job to write packages and releases and obtain a GitHub OIDC identity. GitHub issues temporary credentials. The job uses [Cosign](https://docs.sigstore.dev/cosign/signing/signing_with_blobs/) for keyless signing. It needs no long-lived signing key or registry token.
- Enable [immutable releases](https://docs.github.com/en/code-security/supply-chain-security/understanding-your-software-supply-chain/immutable-releases) in GitHub. Check [GHCR access](https://docs.github.com/en/packages/working-with-a-github-packages-registry/working-with-the-container-registry) after the first push. A public repository can have a private package. Set the package to public if anyone should be able to pull it.

## Create a release

Choose an unused stable version in the form `vMAJOR.MINOR.PATCH`. Check the target commit and the results of both workflows on `main`. The following example **publishes a release** when the gates pass. Replace the example tag.

```sh
git fetch origin main --tags
git log -1 origin/main
git tag -a v1.0.0 origin/main -m "Release v1.0.0"
git push origin refs/tags/v1.0.0
```

The [release workflow](../.github/workflows/release.yml) calls both test and dependency workflows on that tag. It checks database permissions and migrations, runs GreenMail with Chromium, rehearses the deployment on isolated networks and verifies the archive. The rehearsal uses synthetic accounts and a temporary proxy. It has no access to the live site.

The runner exports the plugin from the exact Linux amd64 image used by GreenMail. Trivy produces a CycloneDX inventory and a separate vulnerability report. Fixable high and critical image findings block publication. The report includes findings without a listed fix. Review those separately. The scanner covers the web image, including the plugin. It excludes the separate database, Redis and gateway images and any extensions the site installs at startup.

Download `image-reports` from the Actions run before approving a protected release. The candidate expires after seven days. Only the publishing job receives write access. It checks the tag, refuses an existing image tag, pushes the tested image and signs its digest. The deployment file pins the digest for web, admin and cleanup. The job signs the checksum list, verifies both signatures and creates the GitHub release with generated notes.

## What to distribute

| File | Purpose |
|---|---|
| `passkeys-vX.Y.Z-deploy.tar.gz` | Portainer and Docker Compose stack, settings, proxy, schema, migration, role scripts and guides |
| `passkeys-COMMIT.tar.gz`, `.manifest.json` and `.sha256` | Plugin with the CLI and PHP dependency for [offline verification](OPERATIONS.md#build-and-verify-the-plugin-archive) against a clean checkout |
| `image.txt` | Exact GHCR image reference, including its signed digest |
| `image.cdx.json` and `vulnerabilities.json` | Software inventory and advisory report for that image |
| `SHA256SUMS` and `SHA256SUMS.sigstore.json` | Checksums for all seven files and the signature bundle that authenticates them |

After publication, [verify the release](PORTAINER.md#2-verify-a-release) from a separate directory. A tag is convenient for discovery. Use the signed digest for deployment.

If a job fails after pushing the image, there may be an image without a completed GitHub release. Do not deploy it. Inspect the failed run and use a new version for a corrected release. Never move a published tag.
