# Run and recover Roundcube with mandatory passkeys

For a published image, follow [Deploy with Portainer](PORTAINER.md). The instructions below use a source checkout unless stated otherwise. The checkout includes a [build override](../deploy/compose.override.yaml). Run Compose from `deploy/` so it picks up both files.

Use the [Compose configuration](../deploy/compose.yaml) to require passkeys on a Roundcube 1.7.7 site with Apache, PostgreSQL 16, Redis and an HTTPS proxy. Keep the gateway in front of Roundcube so a missing plugin cannot leave password sign-in available.

- **First installation** — [Prepare a copy of your site](#prepare-a-test-copy), [check your setup](REVIEW.md#site-checklist) and [switch the site to passkeys](#switch-the-site-to-passkeys).
- **Existing installation** — [Update the plugin](#update-the-plugin-with-the-current-schema) or [upgrade the original schema](#upgrade-an-existing-passkey-installation).
- **Day-to-day administration** — [Issue an invitation or reset access](#issue-an-invitation-or-reset-access), [monitor cleanup](#monitor-cleanup-and-audit-events) or [recover from a failed release](#recover-from-a-failed-release).

## Issue an invitation or reset access

**Check the person’s identity and exact mailbox login first.** The command accepts a valid-looking login even if the mailbox does not exist. Check the [login format](#choose-the-login-format) and the mailbox directory. You cannot edit an invitation to correct a typo.

**Issuing another invitation immediately revokes the previous code, all passkeys and all webmail sessions for that account.** It also ends any enrollment in progress. It leaves the mailbox password and Roundcube preferences unchanged.

Use this procedure for a first invitation, a lost or expired code, five failed password checks, an interrupted enrollment after redemption, a lost final passkey or a changed mailbox password.

1. From `deploy/` on the deployment host, replace `operator-id` with your operator ID and the example login with the verified login. Run **one** command. For a full email address with the default seven-day lifetime, use this example.

   ```sh
   PASSKEYS_OPERATOR=operator-id docker compose run --rm -T admin enroll user@example.org
   ```

   For a local username and a 24-hour lifetime, use this example.

   ```sh
   PASSKEYS_OPERATOR=operator-id docker compose run --rm -T admin enroll alice --expires 24h
   ```

2. Check the reported login, mail server, expiry time and number of removed keys. The command prints the invitation once. Send it privately through a separate trusted channel. Keep it out of tickets, terminal recordings and the mailbox the user cannot access.
3. Share the [enrollment steps](USERS.md#enroll-for-the-first-time). Ask the user to confirm that they can sign in.

The `admin` container exits after the command. Its Docker log driver is off to keep invitations out of container logs. Its redacted events appear on standard error and in PostgreSQL. Avoid recording the terminal or merging the two output streams.

For a custom lifetime, use a positive whole number followed by `h` for hours or `d` for days. Restrict Docker access to trusted operators. The caller supplies the operator ID, so compare it with Docker access logs. If you omit it, the command records its effective user ID.

### Read the reset result

The reset command writes an operation ID to standard error. Keep that ID for the [audit check](#monitor-cleanup-and-audit-events). The invitation alone goes to standard output.

| Message | What to do |
|---|---|
| Cleaned a stated number of sessions | The command processed the job. Zero means it counted no session removals. |
| Cleanup is no longer queued | Another process may have finished first. Use the operation ID to find the successful cleanup event and its count. If no event exists, investigate the queue and service logs. |
| Session cleanup pending | Follow the steps below. Another worker may still be processing the job. |

### If the command exits with status 3

The reset succeeded and the new code is valid. Redis session cleanup is still pending. **Do not repeat the enrollment command.** The cleanup service retries every minute. To retry immediately, run this command.

```sh
docker compose exec -T cleanup php plugins/passkeys/bin/passkeys.php cleanup
```

Check that the pending entry clears from `mp_cleanup`. If it remains, check Redis connectivity and the cleanup service logs.

## Prepare a test copy

Keep the original installation intact. Use a separate network, database copy, volume, secrets, hostname and passkey domain (relying party ID). Adjust the test copy’s proxy, origin and host settings together. **Never let two database servers use the same volume.** Keep the automated [GreenMail tests](../README.md#test-with-greenmail) away from production data.

Record the current Roundcube version, plugin versions, database volume, trusted proxy address and IMAP host. Record the effective values of `login_lc`, `username_domain` and `username_domain_forced`. The image checks for Roundcube 1.7.7. Rehearse any database upgrade on the copy. Avoid downgrades.

### Choose the login format

Compare each login with the mailbox directory and Roundcube’s `users` table. Keep the existing IMAP hostname so Roundcube can find existing profiles. The plugin supports ASCII usernames on one fixed mail server. Disable aliases, alternative sign-in methods and integrations that rewrite usernames. Resolve conflicting mappings before issuing invitations.

| What the mail server expects | MAILBOX_FORMAT | MAILBOX_DOMAIN | Example input |
|---|---|---|---|
| Username only | `local` | Leave empty | `alice` |
| Full email address | `email` | Leave empty | `alice@example.org` |
| Full address with a default domain for short logins | `email` | `example.org` | `alice` becomes `alice@example.org` |

Match `LOGIN_LC` to the existing site. Use `0` to preserve case, `1` to lowercase the domain only or `2` to lowercase the full login. Leave the variable unset for the default of `2`. An empty value, a space or any other spelling stops startup and invitation commands.

Set `MAILBOX_DOMAIN_FORCED=1` if every address must use the configured domain. This requires `MAILBOX_FORMAT=email` and a valid `MAILBOX_DOMAIN`. The plugin rejects a different domain. The default is `0`. Leave the domain empty in local mode. Use the same settings for the web and admin services.

### Check stored identities

**Run this check before opening traffic after an upgrade, and before changing how the site maps logins.** First rehearse the proposed settings on an isolated copy. Recreate the web service with the proposed settings and current image. From `deploy/`, run the check against that running web container.

```sh
docker compose exec -T web php plugins/passkeys/bin/passkeys.php check-identities
```

The command uses the web role in a read-only transaction. It checks stored passkey accounts and Roundcube profiles against the configured host, login format, domain and case rules. It identifies incompatible records by table type and numeric ID. It leaves accounts, invitations and profiles unchanged.

- Exit `0` means all stored rows match the proposed rules.
- Exit `1` means a mismatch or a failed check. Read the message on standard error.
- Exit `2` indicates invalid settings or command usage.

Stop on any error. Compare the reported IDs with your mailbox directory, restore the previous settings if needed and repeat the check. **Do not issue invitations to correct spelling differences.** A changed login can select another account. The check cannot determine whether your mail server treats aliases or different spellings as the same mailbox. Confirm that separately, including when changing from lowercase to case-sensitive logins.

### Configure the services

Create `deploy/.env` with the login settings above and the following values.

| Variable | Value to supply |
|---|---|
| `MP_WEB_HOST` | Public webmail hostname, such as `webmail.example.org`. It sets the HTTPS origin and the passkey domain. |
| `MP_MAIL_HOST` | Existing mail server hostname for both IMAP and SMTP, such as `mail.example.org`. |
| `MP_CERT_NAME` | Certificate name configured on the HTTPS proxy. |
| `DATABASE_VOLUME` | Exact name of the PostgreSQL 16 volume. Use the copy during rehearsal. |
| `EDGE_IP` | Fixed address of the trusted HTTPS proxy as the gateway sees it. |
| `MP_REDIS_MEMORY` | Redis memory limit. The default is `256mb`. Size it for your workload and leave room for process overhead. |
| `PINNED_PLUGINS` | Optional. Leave empty for built-in plugins only, or supply all four site packages below as a comma-separated list in `package:exact-version` format. |

Enter hostnames in lowercase without a scheme, path or port. Keep site names and credentials in local configuration. Never commit the `.env` file.

The optional site configuration uses `radialapps/banner-ics`, `johndoh/contextmenu`, `jfcherng-roundcube/show-folder-size` and `kitist/html5_notifier`. The image entrypoint installs these packages. Test all four with `archive`, `zipdownload` and `newmail_notifier`. Load `passkeys` first. Keep the tested dependency lock and image digest. Prevent automatic updates from replacing tested components.

Mount `/srv/roundcube` read-only. Create an empty `zz-passkeys.php` mount point there if it is missing. Check it for old credentials and conflicting settings. Make sure `zz-passkeys.php` runs after all other overrides.

### Set the help text

In [deploy/settings.php](../deploy/settings.php), set any combination of `passkeys_help_message`, `passkeys_help_url` (HTTPS) and `passkeys_help_email`. If you omit all three or leave them as `null`, the English **Need help?** panel says “Please contact your administrator.” Check that users can reach support while signed out.

### Protect the secrets

Run `./create-secrets.sh` from `deploy/`. It creates missing passwords for three dedicated PostgreSQL roles and preserves existing files. Keep the directory private and the generated files readable only by their owner. Reserve the role names for this installation.

| Role | Service and permissions |
|---|---|
| `mp_web` | Serves webmail and handles passkeys. It can consume invitations and queue cleanup of one key. |
| `mp_admin` | Issues invitations, resets accounts and processes whole-generation resets. It has no access to the wrapping or session keys. |
| `mp_cleanup_worker` | Processes queued jobs and appends audit events. It has no access to mailbox credentials. |

Put the existing PostgreSQL administrator username and password in `deploy/secrets/db-user` and `deploy/secrets/db-password`. Only the database container mounts those two files. Remove any old database credentials from `/srv/roundcube` and replace old web containers with the new image. Rotate any previously shared administrator password using your database maintenance procedure. Updating a secret file alone does not change the password in an existing PostgreSQL cluster.

The web container stages its own password in memory at `/run/mp/web-password`. Its startup scripts restrict the generated configuration to root and the PHP group. Restrict the separate wrapping and session keys to root and the PHP group. For example, use mode `0440` with group `www-data` if its numeric ID matches the container. Verify that PHP can read both keys.

For a new installation, run `openssl rand -hex 32` separately for each key. Store the outputs in `deploy/secrets/wrapping-key` and `deploy/secrets/session-key`. **Never overwrite either key during an update.**

- Back up the wrapping key separately from the database. Losing or replacing it requires everyone to enroll again.
- If you replace the session key, clear all active sessions.

### Check the network

- The edge proxy must terminate HTTPS, discard client-supplied forwarding headers, set `X-Real-IP` from the connection and set `X-Forwarded-Proto` to `https`.
- Of the services in this stack, only the gateway joins `common_network`. Only the trusted proxy should reach it. Block direct access to Apache, including old routes. Recreate the gateway when Apache’s IP changes.
- Test header handling and access restrictions through the actual proxy. Verify IMAP over TLS on port 993 and SMTP with STARTTLS on port 587 at the configured mail host. The configuration assumes neither service requires a client certificate.

## Update the plugin with the current schema

If you already use schema version 2, these fixes require no database migration or new invitations. Keep the same web address, mail server, login rules and encryption keys. Update the deployment settings, Compose file and image together. Recreate the web and cleanup services with traffic blocked. [Check stored identities](#check-stored-identities) before issuing invitations or reopening access. Verify that an existing passkey opens the same profile.

## Update the approval flow

If you already use the version 2 schema, this change needs no database migration or new invitations. Deploy the updated server and browser files together. Clear any cached copy of `client.js` at the proxy. Ask users to finish setup before the update and reload open webmail tabs afterward. Approvals started with the previous version will expire. Anyone who used an invitation but did not finish setup will need a new one.

## Upgrade an existing passkey installation

Use this procedure for a site that already has this plugin’s original `mp_` tables. Preserve the database, login rules, web address and both encryption keys. No new invitation is needed. A replacement Redis container signs users out.

1. Rehearse on an isolated copy. Check that you can restore the database and keys. Set the three [site variables](#configure-the-services) for the web host, mail host and certificate. Complete [secret setup](#protect-the-secrets). Build the new web image from `deploy/`.
2. Block public requests. Stop the old gateway, web and cleanup containers. Leave PostgreSQL running. Check the database name and owner. The commands below assume local administrator access inside the PostgreSQL container.
3. Apply the [version 2 migration](../migrations/002.sql) once. Skip it if `mp_cleanup.operation_id` already exists and you verified the rest of the migration. The script preserves old audit entries and queued resets. Older events have no historical key references.

   ```sh
   docker compose exec -T roundcubedb psql -X -v ON_ERROR_STOP=1 -U "$(cat secrets/db-user)" -d roundcube < ../migrations/002.sql
   ./provision.sh
   ```

4. Verify the roles and service settings as described below. Start `cache`, `web`, `cleanup` and `gateway` together. Keep traffic blocked until checks pass. [Check stored identities](#check-stored-identities). Test a previously enrolled key and check the same user ID, settings and passkey list. Review the queue and logs before reopening.

### Check database permissions

Run [provision.sh](../deploy/provision.sh) after the Roundcube 1.7.7 tables and current plugin schema exist. It applies [roles.sql](../deploy/roles.sql) and sets the three passwords through PostgreSQL’s password prompt. Use a dedicated database. The script removes public schema creation rights and replaces table and sequence grants for the three runtime roles. It rejects roles with elevated privileges, inherited memberships or object ownership. Check existing public grants, local authentication rules, third-party plugin permissions and table prefixes before rollout.

Run the following check as the database administrator. It stops on unexpected grants. Run any future database migrations as the owner before starting the restricted web service.

```sh
docker compose exec -T roundcubedb psql -X -v ON_ERROR_STOP=1 -U "$(cat secrets/db-user)" -d roundcube < ../tests/permissions.sql
```

### Monitor cleanup and audit events

The cleanup worker runs every minute. The database rejects a revoked key immediately, even if Redis cleanup has to wait. A job with `credential_ref` set to `NULL` covers a whole generation. A job with a key reference affects only that key. If a job remains after several retries, check the worker logs and Redis capacity. Retry cleanup without issuing another invitation.

Use an authorized read-only reporting account to match events by `operation_id`. Each event has its own `id`. For a deletion or reset, look for a pending cleanup event followed by a successful cleanup with the count of removed sessions. Failures have a reason code. The worker reports `redis_capacity` when memory use reaches 80%, the limit is missing or Redis has reported an out-of-memory error since startup. Redis refuses new writes when full. Investigate these warnings before users lose access.

Restrict access to audit records, which can contain client IP addresses and operator IDs. Set retention under your site policy. The application can append records but cannot update or erase them. The web and worker logs contain a reduced copy. If the audit database is unavailable, check for `audit_store` warnings. Match operator labels to your authenticated infrastructure logs.

## Switch the site to passkeys

Rehearse these steps on the copy first. Run Compose commands from `deploy/`. Validate the configuration and build the image before the maintenance window.

```sh
docker compose config --quiet
docker compose build web
```

1. **Block external traffic.** During the maintenance window, confirm you can restore the backup. Stop the old web and database services. Check that the selected volume holds the expected initialized PostgreSQL 16 cluster. Keep the existing credentials and database name. Remove the old web container and its proxy route. Compose names the new container from the project and the `web` service.
2. **Prepare storage.** Run `docker compose up -d roundcubedb cache`. Once PostgreSQL is ready, apply [schema.sql](../schema.sql) to the `roundcube` database once as its owner with `ON_ERROR_STOP` enabled. The script needs `pgcrypto` and creates tables with the `mp_` prefix. For this first installation, everyone needs an invitation. The script imports no old credentials. Run `./provision.sh` and [check database permissions](#check-database-permissions) before starting the application.
3. **Clear previous sessions.** For PostgreSQL sessions, clear only the verified Roundcube session table. Invalidate any old Redis session namespaces. Start the private Redis service empty with persistence off. Exclude sessions, request bodies and intermediate key data from backups and diagnostic captures. Apply existing retention rules to historical snapshots.
4. **Start the application.** Run `docker compose up -d web cleanup gateway`. Keep public traffic blocked. Check the effective configuration and [stored identities](#check-stored-identities). The gateway checks readiness before forwarding requests. Confirm it denies access if the plugin or a required service is missing.
5. **Test with a dedicated mailbox.** Check that a correct password alone cannot sign in. Test enrollment, spare keys, sending mail, attachments, polling, saved drafts, client IP reporting, network changes, reset and recovery. Compare the Roundcube user ID, preferences, identities, folders and address books with the original profile. Inspect logs at each proxy and service.
6. **Open access once the [site checks](REVIEW.md#site-checklist) pass.** Send individual invitations through a separate trusted channel. Monitor HTTP denials, gateway checks, authentication failures, `mp_audit` events and the age and number of pending `mp_cleanup` jobs. Investigate persistent errors or a growing queue.

## Recover from a failed release

Close the public route first. Use a tested image that requires passkeys and a compatible database. Keep password-only login disabled.

A restored backup may revive revoked keys or invitations. Before reopening, discard all sessions and issue a fresh invitation for every restored account. A reset leaves historical backups and copies on users’ devices intact.

## Upgrade or package a release

Build each candidate from an unmodified upstream release in isolation. Review Roundcube hooks and session behavior before changing the candidate’s version check. Repeat the full test suite and site checks, including denial tests. The current build targets 1.7.7. The team has not evaluated Roundcube 1.6.

### Build and verify the plugin archive

Use a clean checkout of the commit you intend to release. You need Git, Docker and Python 3.9 or later. Run these commands from the project root.

```sh
./bin/package.sh
archive="dist/passkeys-$(git rev-parse HEAD).tar.gz"
./bin/package.sh --verify "$archive"
python3 -ISB tests/release.py "$archive"
```

The build packages only the mandatory passkey plugin, its administrator command and its locked PHP dependency. It writes a compressed archive, a `.sha256` checksum and a `.manifest.json` file under `dist/`. Keep the three files together. The manifest lists the full Git revision, dependency version and references, the archive checksum and a SHA-256 hash for every file.

Keep the license files with the plugin when you redistribute it. The verifier compares the [project license](../LICENSE) (`GPL-3.0-or-later`) with the selected commit and checks that the MIT notices for Composer and `lbuchs/webauthn` are present.

To verify an existing release offline, use a clean checkout of the intended commit and run the `--verify` command with the path to the archive. Verification needs Git and Python. It reads the archive without unpacking or running its contents. The test command checks that altered copies fail. It leaves the original release intact.

**Stop if verification fails.** Obtain a fresh copy from the trusted build or rebuild from the intended commit. A checksum alone can match an older release. The manifest is unsigned. Keep a trusted copy of it to check vendor file hashes independently of the download.

Deploy the plugin with the matching gateway, settings and schema. The archive alone cannot block traffic if the plugin is missing. This check covers only the mandatory passkey plugin.
