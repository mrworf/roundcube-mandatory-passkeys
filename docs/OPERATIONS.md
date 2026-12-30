# Run and recover Roundcube with mandatory passkeys

Use [the Portainer guide](PORTAINER.md) for the official Roundcube Apache image. The commands below run in a shell in the named container. You can open that shell from Portainer. Keep the gateway in front of Roundcube so a missing plugin cannot leave password sign-in available.

- **First installation** — [Prepare a copy of your site](#prepare-a-test-copy), [check your setup](REVIEW.md#site-checklist) and [switch the site to passkeys](#switch-the-site-to-passkeys).
- **Existing installation** — [Update the plugin](#update-the-plugin-with-the-current-schema) or [upgrade the original schema](#upgrade-an-existing-passkey-installation).
- **Day-to-day administration** — [Issue an invitation or reset access](#issue-an-invitation-or-reset-access), [monitor cleanup](#monitor-cleanup-and-audit-events) or [recover from a failed release](#recover-from-a-failed-release).

## Issue an invitation or reset access

**Check the person’s identity and exact mailbox login first.** The command accepts a valid-looking login even if the mailbox does not exist. Check the [login format](#choose-the-login-format) and the mailbox directory. You cannot edit an invitation to correct a typo.

**Issuing another invitation immediately revokes the previous code, all passkeys and all webmail sessions for that account.** It also ends any enrollment in progress. It leaves the mailbox password and Roundcube preferences unchanged.

Use this procedure for a first invitation, a lost or expired code, five failed password checks, an interrupted enrollment after redemption, a lost final passkey or a changed mailbox password.

1. In the **admin** console, replace `operator-id` with your operator ID and the example login with the verified login. Run **one** command. For a full email address with the default seven-day lifetime, use this example.

   ```sh
   PASSKEYS_OPERATOR=operator-id passkeys enroll user@example.org
   ```

   For a local username and a 24-hour lifetime, use this example.

   ```sh
   PASSKEYS_OPERATOR=operator-id passkeys enroll alice --expires 24h
   ```

2. Check the reported login, mail server, expiry time and number of removed keys. The command prints the invitation once. Send it privately through a separate trusted channel. Keep it out of tickets, terminal recordings and the mailbox the user cannot access.
3. Share the [enrollment steps](USERS.md#enroll-for-the-first-time). Ask the user to confirm that they can sign in.

The `admin` container stays idle between commands. Its Docker log driver is off to keep invitations out of container logs. Its redacted events appear on standard error and in PostgreSQL. Avoid recording the terminal or merging the two output streams.

For a custom lifetime, use a positive whole number followed by `h` for hours or `d` for days. Restrict Docker access to trusted operators. The caller supplies the operator ID, so compare it with Docker access logs. If you omit it, the command records its effective user ID.

### Read the reset result

The reset command writes an operation ID to standard error. Keep that ID for the [audit check](#monitor-cleanup-and-audit-events). The invitation alone goes to standard output.

| Message | What to do |
|---|---|
| Cleaned a stated number of sessions | The command processed the job. Zero means it counted no session removals. |
| Cleanup is no longer queued | Another process may have finished first. Use the operation ID to find the successful cleanup event and its count. If no event exists, investigate the queue and service logs. |
| Session cleanup pending | Follow the steps below. Another worker may still be processing the job. |

### If the command exits with status 3

The reset succeeded and the new code is valid. Redis session cleanup is still pending. **Do not repeat the enrollment command.** The cleanup service retries every minute. To retry immediately, run this command in **cleanup**.

```sh
php /entrypoint-tasks/passkeys/bin/passkeys.php cleanup
```

Check that the pending entry clears from `mp_cleanup`. If it remains, check Redis connectivity and the cleanup service logs.

## Prepare a test copy

Keep the original installation intact. Use a separate network, database copy, volume, secrets, hostname and passkey domain (relying party ID). Adjust the test copy’s proxy, origin and host settings together. **Never let two database servers use the same volume.** Keep the automated [GreenMail tests](../README.md#test-with-greenmail) away from production data.

Record the current Roundcube version, plugin versions, database volume, trusted proxy address and IMAP host. Record the effective values of `login_lc`, `username_domain` and `username_domain_forced`. The installer accepts stable 1.7 releases from 1.7.7 onward. It checks for database version `2025092300` during provisioning. Rehearse any database upgrade on the copy. Avoid downgrades.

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

**Run this check before opening traffic after an upgrade, and before changing how the site maps logins.** First rehearse the proposed settings on an isolated copy. Recreate the web service with the proposed settings and current image. Run the check in **web**.

```sh
php /var/www/html/plugins/passkeys/bin/passkeys.php check-identities
```

The command uses the web role in a read-only transaction. It checks stored passkey accounts and Roundcube profiles against the configured host, login format, domain and case rules. It identifies incompatible records by table type and numeric ID. It leaves accounts, invitations and profiles unchanged.

- Exit `0` means all stored rows match the proposed rules.
- Exit `1` means a mismatch or a failed check. Read the message on standard error.
- Exit `2` indicates invalid settings or command usage.

Stop on any error. Compare the reported IDs with your mailbox directory, restore the previous settings if needed and repeat the check. **Do not issue invitations to correct spelling differences.** A changed login can select another account. The check cannot determine whether your mail server treats aliases or different spellings as the same mailbox. Confirm that separately, including when changing from lowercase to case-sensitive logins.

### Configure the services

Enter the [Portainer variables](PORTAINER.md#3-enter-the-site-settings), including the login settings above.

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

The optional site configuration uses `radialapps/banner-ics`, `johndoh/contextmenu`, `jfcherng-roundcube/show-folder-size` and `kitist/html5_notifier`. The image entrypoint installs these packages. Test all four with `archive`, `zipdownload` and `newmail_notifier`. Load `passkeys` first. Record the resolved versions and image digest. The stack passes this list to Composer as supplied. It does not lock indirect dependencies. Prevent automatic updates from replacing tested components.

The stack mounts `/srv/roundcube` read-only. The startup hook links its PHP files into the official configuration directory. Remove old credentials and conflicting overrides. Reserve `zz-passkeys.php` for the plugin and keep all other overrides earlier in the load order. Use letters, digits, dots, underscores and hyphens in filenames.

### Set the help text

Set any combination of `PASSKEYS_HELP_MESSAGE`, `PASSKEYS_HELP_URL` (HTTPS) and `PASSKEYS_HELP_EMAIL`. If you leave all three empty, the English **Need help?** panel says “Please contact your administrator.” Check that users can reach support while signed out.

### Protect the secrets

On first installation, [provisioning](../deploy/bootstrap.sh) creates credentials for three dedicated PostgreSQL roles and two separate encryption keys. Only the database and the short-lived provisioning service receive the database administrator credentials. Restrict Docker and Portainer access, including access to stopped containers and backups.

| Role | Service and permissions |
|---|---|
| `mp_web` | Serves webmail and handles passkeys. It can consume invitations and queue cleanup of one key. |
| `mp_admin` | Issues invitations, resets accounts and processes whole-generation resets. It has no access to the wrapping or session keys. |
| `mp_cleanup_worker` | Processes queued jobs and appends audit events. It has no access to mailbox credentials. |

Back up the three named volumes securely. Keep the key backups separate from the database and preserve file ownership and permissions. The stack name forms part of each volume name.

- `web_keys` holds `mp_password`, `wrapping_key`, `session_key` and a provisioning marker. Losing the wrapping key requires everyone to enroll again. Replacing the session key requires discarding active sessions.
- `admin_keys` and `worker_keys` each hold their own `mp_password`.

The web container stages its password in memory at `/run/mp/web-password`. Remove any old database administrator credentials from site files. Rotate credentials previously shared with webmail through your database maintenance procedure. Changing a Portainer variable alone cannot change a password in an existing PostgreSQL cluster.

### Check the network

- The edge proxy must terminate HTTPS, discard client-supplied forwarding headers, set `X-Real-IP` from the connection and set `X-Forwarded-Proto` to `https`.
- Of the services in this stack, only the gateway joins `common_network`. Only the trusted proxy should reach it. Block direct access to Apache, including old routes. Recreate the gateway when Apache’s IP changes.
- Test header handling and access restrictions through the actual proxy. Verify IMAP over TLS on port 993 and SMTP with STARTTLS on port 587 at the configured mail host. The configuration assumes neither service requires a client certificate.

## Update the plugin with the current schema

If you already use schema version 2, these fixes require no database migration or new invitations. Keep the same web address, mail server, login rules and encryption keys. With traffic blocked, update the stack using the [verified release](PORTAINER.md#5-update-or-recover). [Check stored identities](#check-stored-identities) before issuing invitations or reopening access. Verify that an existing passkey opens the same profile.

## Update the approval flow

If you already use the version 2 schema, this change needs no database migration or new invitations. Deploy the updated server and browser files together. Clear any cached copy of `client.js` at the proxy. Ask users to finish setup before the update and reload open webmail tabs afterward. Approvals started with the previous version will expire. Anyone who used an invitation but did not finish setup will need a new one.

## Upgrade an existing passkey installation

If your site already uses the release stack and schema version 2, [update the stack](#update-the-plugin-with-the-current-schema). Use the following steps for an older installation. Rehearse the change on a restored copy first.

1. Back up the database and secrets. Preserve the web address, login rules and mail host. Block traffic. Stop the old gateway, web service and cleanup worker.
2. For the original schema only, apply [migration 002](../migrations/002.sql) once to the `roundcube` database as its owner with `psql -X -v ON_ERROR_STOP=1`. Verify the migration before continuing. It preserves queued resets, existing keys and older events. Skip it if you already have the full version 2 schema.
3. Stop the old database server. Before starting the new stack, restore the [three key volumes](#protect-the-secrets) under the intended stack name. For the earlier file-based setup, copy `wrapping-key` and `session-key` into `web_keys` as `wrapping_key` and `session_key`. Copy the passwords for `mp_web`, `mp_admin` and `mp_cleanup_worker` as `mp_password` in their respective volumes. Each value must contain 64 lowercase hexadecimal characters. Leave the marker absent on this first import so provisioning applies the roles and passwords.
4. [Deploy the stack](PORTAINER.md#4-deploy-and-check-the-result). Clear old sessions. Verify the same user ID, preferences and passkey list with a previously enrolled key. Check the queue and logs before reopening.

### Check database permissions

Provisioning applies [roles.sql](../deploy/roles.sql) on initial setup and runs [permission checks](../tests/permissions.sql) and login checks on each run. Use a dedicated database. The role script removes public schema creation rights and replaces grants for the three runtime roles. Review public grants, memberships, ownership, local authentication rules and third-party plugin permissions. Run future schema upgrades as the owner before starting the restricted web service.

### Monitor cleanup and audit events

The cleanup worker runs every minute. The database rejects a revoked key immediately, even if Redis cleanup has to wait. A job with `credential_ref` set to `NULL` covers a whole generation. A job with a key reference affects only that key. If a job remains after several retries, check the worker logs and Redis capacity. Retry cleanup without issuing another invitation.

Use an authorized read-only reporting account to match events by `operation_id`. Each event has its own `id`. For a deletion or reset, look for a pending cleanup event followed by a successful cleanup with the count of removed sessions. Failures have a reason code. The worker reports `redis_capacity` when memory use reaches 80%, the limit is missing or Redis has reported an out-of-memory error since startup. Redis refuses new writes when full. Investigate these warnings before users lose access.

Restrict access to audit records, which can contain client IP addresses and operator IDs. Set retention under your site policy. The application can append records but cannot update or erase them. The web and worker logs contain a reduced copy. If the audit database is unavailable, check for `audit_store` warnings. Match operator labels to your authenticated infrastructure logs.

## Switch the site to passkeys

Rehearse these steps on a copy first.

1. **Block external traffic.** Check your backup, stop the old web and database services and remove the old proxy route. Retain the existing database volume.
2. **Deploy the verified stack.** Follow the [Portainer guide](PORTAINER.md). Check that installation and provisioning exit successfully. The setup uses pgcrypto and creates `mp_` tables. It imports no old credentials. Back up the new keys.
3. **Clear previous sessions.** For PostgreSQL sessions, clear only the verified Roundcube session table. Invalidate any old Redis session namespaces. Start the private Redis service empty with persistence off. Exclude sessions, request bodies and intermediate key data from backups and diagnostic captures. Apply existing retention rules to historical snapshots.
4. **Check the application.** Keep public traffic blocked. Check the effective configuration and [stored identities](#check-stored-identities). The gateway checks readiness before forwarding requests. Confirm it denies access if the plugin or a required service is missing.
5. **Test with a dedicated mailbox.** Check that a correct password alone cannot sign in. Test enrollment, spare keys, sending mail, attachments, polling, saved drafts, client IP reporting, network changes, reset and recovery. Compare the Roundcube user ID, preferences, identities, folders and address books with the original profile. Inspect logs at each proxy and service.
6. **Open access once the [site checks](REVIEW.md#site-checklist) pass.** Send individual invitations through a separate trusted channel. Monitor HTTP denials, gateway checks, authentication failures, `mp_audit` events and the age and number of pending `mp_cleanup` jobs. Investigate persistent errors or a growing queue.

## Recover from a failed release

Close the public route first. Restore the previous verified stack, its tested official image and the matching keys and database. Keep password-only login disabled.

A restored backup may revive revoked keys or invitations. Before reopening, discard all sessions and issue a fresh invitation for every restored account. A reset leaves historical backups and copies on users’ devices intact.

## Upgrade or package a release

Build each candidate from an unmodified upstream release in isolation. Review Roundcube hooks and session behavior before changing the candidate’s version check. Repeat the full test suite and site checks, including denial tests. Check the [version policy](../src/Compatibility.php) and database schema before adopting another release series.

### Build and verify the plugin archive

Use a clean checkout of the commit you intend to release. You need Git, Docker and Python 3.12 or later. Run these commands from the project root.

```sh
./bin/package.sh
archive="dist/passkeys-$(git rev-parse HEAD).tar.gz"
./bin/package.sh --verify "$archive"
python3 -ISB tests/release.py "$archive"
```

The build packages only the mandatory passkey plugin, its administrator command and its locked PHP dependency. It writes a compressed archive, a `.sha256` checksum and a `.manifest.json` file under `dist/`. Keep the three files together. The manifest lists the full Git revision, dependency version and references, the archive checksum and a SHA-256 hash for every file.

Keep the license files with the plugin when you redistribute it. The verifier compares the [project license](../LICENSE) (`GPL-3.0-or-later`) with the selected commit and checks that the MIT notices for Composer and `lbuchs/webauthn` are present.

To verify an existing release offline, use a clean checkout of the intended commit and run the `--verify` command with the path to the archive. Verification needs Git and Python. It reads the archive without unpacking or running its contents. The test command checks that altered copies fail. It leaves the original release intact.

**Stop if verification fails.** Obtain a fresh copy from the trusted build or rebuild from the intended commit. A checksum alone can match an older release. For a published release, [verify the signature](PORTAINER.md#2-verify-a-release) and check the manifest against the signed checksum list. Keep a trusted copy for local builds.

Deploy the plugin with the matching gateway, settings and schema. The archive alone cannot block traffic if the plugin is missing. This check covers only the mandatory passkey plugin.
