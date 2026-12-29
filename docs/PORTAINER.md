# Deploy mandatory passkeys with Portainer

Use this guide to replace a Roundcube web container on **Docker Standalone, Linux amd64**. You need Portainer stack access and a shell on the Docker host. The stack assumes an existing Roundcube 1.7.7 database on PostgreSQL 16, a supported mailbox login format and an HTTPS proxy on `common_network`. Use a separate stack, restored database and test hostname for rehearsal.

**Keep the existing database, mailbox host and public webmail address.** The gateway takes over the proxy route. The web app, cleanup worker and invitation command use the same image digest. Only the gateway joins `common_network`. The stack creates a private network for PostgreSQL and Redis and a separate outbound network for webmail. It does not join the old shared `roundcube` network. Check for other services that need that network before switching.

## 1. Record the current installation

Save the current stack, settings and image references. Back up PostgreSQL and test a restore. With the original container names, these read-only commands show the actual database volume, Roundcube version and installed Composer packages.

```sh
docker inspect roundcubedb --format '{{range .Mounts}}{{if eq .Destination "/var/lib/postgresql/data"}}{{.Type}} {{.Name}}{{end}}{{end}}'
docker exec roundcubedb cat /var/lib/postgresql/data/PG_VERSION
docker exec roundcubemail grep RCMAIL_VERSION /var/www/html/program/include/iniset.php
docker exec roundcubemail composer --working-dir=/var/www/html show --no-ansi
```

Stop if the mount is not a named volume, the volume name is empty, the cluster is not version 16 or the database is not named `roundcube`. **Never guess a volume name from a Compose key.** Confirm the pinned PostgreSQL image is suitable for the existing cluster. If Roundcube differs from 1.7.7, reconcile versions and schema on the copy first. Do not downgrade a newer site.

Record the proxy’s fixed address on `common_network`, the certificate name, and [how the site maps mailbox logins](OPERATIONS.md#choose-the-login-format). The proxy must replace incoming forwarding headers with the actual client address and HTTPS scheme. The gateway checks the proxy address, scheme and hostname.

## 2. Verify a release

Use a published tag from [GitHub Releases](https://github.com/mrworf/roundcube-mandatory-passkeys/releases). The example version is a placeholder. Use GitHub CLI, Cosign 3 and GNU coreutils. Run these commands in an empty directory. Stop on any error.

```sh
set -eu
tag=v1.0.0
repo=mrworf/roundcube-mandatory-passkeys
gh release download "$tag" --repo "$repo"
identity="https://github.com/$repo/.github/workflows/release.yml@refs/tags/$tag"
issuer=https://token.actions.githubusercontent.com
cosign verify-blob --certificate-identity "$identity" --certificate-oidc-issuer "$issuer" \
  --bundle SHA256SUMS.sigstore.json SHA256SUMS
sha256sum --check SHA256SUMS
cosign verify --certificate-identity "$identity" --certificate-oidc-issuer "$issuer" "$(cat image.txt)"
docker pull "$(cat image.txt)"
mkdir -p /srv/passkeys
tar -xzf "passkeys-$tag-deploy.tar.gz" -C /srv/passkeys
cd "/srv/passkeys/passkeys-$tag/deploy"
```

Review `vulnerabilities.json` before installation. The image inventory is in `image.cdx.json`. If the package is private, authenticate Docker and configure the matching GHCR registry in Portainer. Use the deployment archive for this procedure. The plugin archive alone lacks the gateway, role setup and worker.

## 3. Prepare the host

Copy `portainer.env.example` to `.env` in the extracted `deploy/` directory. Use the **same values** in Portainer and on the host. Use absolute paths on the Docker host. Keep the release directory read-only to untrusted users.

| Setting | What to use |
|---|---|
| `MP_DEPLOY_DIR` | Absolute path printed by `pwd` in the extracted `deploy/` directory. Use a new directory for each upgrade. |
| `MP_SECRET_DIR` | A permanent, private directory outside the release, such as `/srv/passkeys/secrets`. Use a separate directory for rehearsal. |
| `MP_SITE_CONFIG` | Existing read-only overrides, usually `/srv/roundcube`. Remove old database credentials and conflicting overrides. Create an empty `zz-passkeys.php` mount point here if absent. The release mounts its own file over it. Check that no later override changes the policy. |
| `DATABASE_VOLUME` | Exact Docker volume name from step 1. Use the restored copy for rehearsal. |
| `MP_WEB_HOST`, `MP_CERT_NAME`, `EDGE_IP` | Current public webmail hostname, proxy certificate name and trusted proxy IP. |
| `MP_MAIL_HOST` | Existing mail server hostname without a scheme or port. The stack uses IMAP over TLS on 993 and SMTP with STARTTLS on 587. |
| `MAILBOX_FORMAT`, `MAILBOX_DOMAIN`, `MAILBOX_DOMAIN_FORCED`, `LOGIN_LC` | Match the existing login rules. Choose `local` for usernames or `email` for full addresses. |
| `PINNED_PLUGINS` | Leave empty for built-in plugins only. To restore the four site extensions, follow the instructions below. |

The optional extension set is `radialapps/banner-ics`, `johndoh/contextmenu`, `jfcherng-roundcube/show-folder-size` and `kitist/html5_notifier`. Enter all four as a comma-separated list of `package:exact-version` pairs using the versions from step 1. They install at startup and require outbound access. They are outside the signed image and its scan. Check them on the copy first. The release keeps the Elastic skin, 200 MB upload limit, archive, zip download and new mail notifier. It loads `passkeys` first.

From the extracted `deploy/` directory, set the project name to your **existing Portainer stack name**. Repeat the exports in each new shell. The helper scripts use the exported secret directory. Compose reads the remaining settings from `.env`.

```sh
export COMPOSE_PROJECT_NAME=your_stack_name
export MP_SECRET_DIR=/srv/passkeys/secrets
umask 077
./create-secrets.sh
docker compose --profile admin config --quiet
```

Follow [Protect the secrets](OPERATIONS.md#protect-the-secrets) using `$MP_SECRET_DIR` in place of `deploy/secrets`. Put the existing database owner and password in `db-user` and `db-password`. For the first installation only, create separate random `wrapping-key` and `session-key` files and give the container’s PHP group read access. Preserve them on every update. Keep all secret values out of Portainer environment variables and away from the web configuration directory.

## 4. Switch the stack

1. Block public traffic at the HTTPS proxy. Stop the old web container and disable automatic updates. Leave the original database running **alone** for the setup commands. Verify that `docker compose ps roundcubedb` identifies the intended database. Take a final backup.
2. On a first installation only, run the following commands from the extracted `deploy/` directory. They assume the existing `roundcubedb` service supports local owner access. For an existing plugin installation, follow the [upgrade instructions](OPERATIONS.md#upgrade-an-existing-passkey-installation) instead.

   ```sh
   set -eu
   owner=$(cat "$MP_SECRET_DIR/db-user")
   docker compose exec -T roundcubedb psql -X -v ON_ERROR_STOP=1 -U "$owner" -d roundcube < ../schema.sql
   ./provision.sh
   docker compose exec -T roundcubedb psql -X -v ON_ERROR_STOP=1 -U "$owner" -d roundcube < ../tests/permissions.sql
   ```

3. Invalidate prior Roundcube sessions as described in [Switch the site](OPERATIONS.md#switch-the-site-to-passkeys). Stop the old database before attaching the volume to its replacement. Keep the volume. Remove the obsolete web container and any orphaned proxy route. A stopped container with a restart policy can return after a reboot.
4. In Portainer, edit the **same stack**. Replace the entire YAML with the verified bundle’s `deploy/compose.yaml`. Load the values from `.env` into the stack variables. Remove the old password and plugin environment variables. Deploy without deleting any volumes. Confirm the new database sees the original profiles. Check that only the gateway advertises the public hostname.
5. Keep the public route restricted. Check the host command below and complete the [site checklist](REVIEW.md#site-checklist). Use a dedicated mailbox to check enrollment, passkey sign-in, profile identity, contacts, drafts, sending mail, resets and the client IP. Test from the trusted proxy. Verify that password-only sign-in fails.

   ```sh
   docker compose exec -T web php plugins/passkeys/bin/passkeys.php check-identities
   ```

6. Once the checks pass, reopen the route. [Issue individual invitations](OPERATIONS.md#issue-an-invitation-or-reset-access) from the host using the same project name and directory. Use a private terminal and deliver each code through a separate trusted channel. Everyone needs an invitation on first rollout. Existing Roundcube preferences and address books stay in PostgreSQL.

## Updates and recovery

For each update, verify the new release, rehearse it on the copy and point `MP_DEPLOY_DIR` at the new version. Keep the existing secret directory and database volume. Review changes to `settings.php`, including help text. Recreate the gateway when the web container changes IP. Check identities and sign-in again.

If checks fail, keep public traffic blocked. Restore the last compatible passkey stack and its settings, keys and database backup as needed. On first rollout keep maintenance mode active until the mandatory gate is working. Do not silently restore public password-only access.
