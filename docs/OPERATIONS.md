# Run and recover Roundcube with mandatory passkeys

Use this guide to [issue an invitation](#issue-an-invitation-or-reset-access), [prepare a test copy](#prepare-a-test-copy), [switch an existing site](#switch-the-site-to-passkeys) or [recover from a failed release](#recover-from-a-failed-release).

The [Compose configuration](../deploy/compose.yaml) targets the existing Apache and PostgreSQL 16 installation. It has yet to run in production. Complete the [review checklist](REVIEW.md#before-production) before you admit users.

## Issue an invitation or reset access

**Check the person’s identity and exact mailbox login first.** The command accepts a valid-looking login even if the mailbox does not exist. Check the [login format](#choose-the-login-format) and the mailbox directory. You cannot edit an invitation to correct a typo.

**Issuing another invitation immediately revokes the previous code, all passkeys and all webmail sessions for that account.** It also ends any enrollment in progress. It leaves the mailbox password and Roundcube preferences unchanged.

Use this procedure for a first invitation, a lost or expired code, five failed password checks, an interrupted enrollment after redemption, a lost final passkey or a changed mailbox password.

1. On the deployment host, replace `operator-id` with your operator ID and the example login with the verified login. Run **one** command. For a full email address with the default seven-day lifetime, use this example.

   ```sh
   docker exec -it -e PASSKEYS_OPERATOR=operator-id roundcubemail php plugins/passkeys/bin/passkeys.php enroll user@example.org
   ```

   For a local username and a 24-hour lifetime, use this example.

   ```sh
   docker exec -it -e PASSKEYS_OPERATOR=operator-id roundcubemail php plugins/passkeys/bin/passkeys.php enroll alice --expires 24h
   ```

2. Check the reported login, mail server, expiry time and number of removed keys. The command prints the invitation once. Send it privately through a separate trusted channel. Keep it out of tickets, terminal recordings and the mailbox the user cannot access.
3. Share the [enrollment steps](USERS.md#enroll-for-the-first-time). Ask the user to confirm that they can sign in.

For a custom lifetime, use a positive whole number followed by `h` for hours or `d` for days. Restrict Docker access to trusted operators. The caller supplies the operator ID, so compare it with Docker access logs. If you omit it, the command records its effective user ID.

### If the command exits with status 3

The reset succeeded and the new code is valid. Redis session cleanup is still pending. **Do not repeat the enrollment command.** The cleanup service retries every minute. To retry immediately, run this command.

```sh
docker exec roundcubemail php plugins/passkeys/bin/passkeys.php cleanup
```

Check that the pending entry clears from `mp_cleanup`. If it remains, check Redis connectivity and the cleanup service logs.

## Prepare a test copy

Keep the original installation intact. Use a separate network, database copy, volume, secrets, hostname and passkey domain (relying party ID). Adjust the test copy’s proxy, origin and host settings together. **Never let two database servers use the same volume.** Keep the automated [GreenMail tests](../README.md#test-with-greenmail) away from production data.

Record the current Roundcube version, plugin versions, database volume, trusted proxy address and IMAP host. Record the effective values of `login_lc`, `username_domain` and `username_domain_forced`. The image checks for Roundcube 1.7.7. Rehearse any database upgrade on the copy. Avoid downgrades.

### Choose the login format

Compare each login with the mailbox directory and Roundcube’s `users` table. Keep `smtp.example.org` as the IMAP host so Roundcube can find existing profiles. The plugin supports ASCII usernames on one fixed mail server. Disable aliases, alternative sign-in methods and integrations that rewrite usernames. Resolve conflicting mappings before issuing invitations.

| What the mail server expects | MAILBOX_FORMAT | MAILBOX_DOMAIN | Example input |
|---|---|---|---|
| Username only | `local` | Leave empty | `alice` |
| Full email address | `email` | Leave empty | `alice@example.org` |
| Full address with a default domain for short logins | `email` | `example.org` | `alice` becomes `alice@example.org` |

Match `LOGIN_LC` to the existing site. Use `0` to preserve case, `1` to lowercase the domain only or `2` to lowercase the full login. The default is `2`. Verify any forced-domain rule against the effective plugin and Roundcube settings.

### Configure the services

Create `deploy/.env` with the three login settings above and the following values.

| Variable | Value to supply |
|---|---|
| `DATABASE_VOLUME` | Exact name of the PostgreSQL 16 volume. Use the copy during rehearsal. |
| `EDGE_IP` | Fixed address of the trusted HTTPS proxy as the gateway sees it. |
| `PINNED_PLUGINS` | Comma-separated Composer packages with exact reviewed versions in `package:version` format. |

The supplied site uses `radialapps/banner-ics`, `johndoh/contextmenu`, `jfcherng-roundcube/show-folder-size` and `kitist/html5_notifier`. The image entrypoint installs these packages. Test all four with `archive`, `zipdownload` and `newmail_notifier`. Load `passkeys` first. Keep the tested dependency lock and image digest. Prevent automatic updates from replacing tested components.

Mount `/srv/roundcube` read-only. Check it for old credentials and conflicting settings. Make sure `zz-passkeys.php` runs after all other overrides.

### Set the help text

In [deploy/settings.php](../deploy/settings.php), set any combination of `passkeys_help_message`, `passkeys_help_url` (HTTPS) and `passkeys_help_email`. If you omit all three or leave them as `null`, the English **Need help?** panel says “Please contact your administrator.” Check that users can reach support while signed out.

### Protect the secrets

Put the existing database username and password in `deploy/secrets/db-user` and `deploy/secrets/db-password`. Restrict access on the host and check that the web worker can read the mounted files.

For a new installation, run `openssl rand -hex 32` separately for each key. Store the outputs in `deploy/secrets/wrapping-key` and `deploy/secrets/session-key`. **Never overwrite either key during an update.**

- Back up the wrapping key separately from the database. Losing or replacing it requires everyone to enroll again.
- If you replace the session key, clear all active sessions.

### Check the network

- The edge proxy must terminate HTTPS, discard client-supplied forwarding headers, set `X-Real-IP` from the connection and set `X-Forwarded-Proto` to `https`.
- Of the services in this stack, only the gateway joins `common_network`. Only the trusted proxy should reach it. Block direct access to Apache, including old routes. Recreate the gateway when Apache’s IP changes.
- Test header handling and access restrictions through the actual proxy. Verify IMAP over TLS on port 993 and SMTP with STARTTLS on port 587 at `smtp.example.org`. The configuration assumes neither service requires a client certificate.

## Switch the site to passkeys

Rehearse these steps on the copy first. Run Compose commands from `deploy/`. Validate the configuration and build the image before the maintenance window.

```sh
docker compose config --quiet
docker compose build web
```

1. **Block external traffic.** During the maintenance window, confirm you can restore the backup. Stop the old web and database services. Check that the selected volume holds the expected initialized PostgreSQL 16 cluster. Keep the existing credentials and database name. The new web service uses the container name `roundcubemail`. If the stopped web container has that name, rename it before starting the replacement.
2. **Prepare storage.** Run `docker compose up -d roundcubedb cache`. Once PostgreSQL is ready, apply [schema.sql](../schema.sql) to the `roundcube` database once as its owner with `ON_ERROR_STOP` enabled. The script needs `pgcrypto` and creates tables with the `mp_` prefix. Everyone needs a new invitation. The script imports no old credentials.
3. **Clear previous sessions.** For PostgreSQL sessions, clear only the verified Roundcube session table. Invalidate any old Redis session namespaces. Start the private Redis service empty with persistence off. Exclude sessions, request bodies and intermediate key data from backups and diagnostic captures. Apply existing retention rules to historical snapshots.
4. **Start the application.** Run `docker compose up -d web cleanup gateway`. Keep public traffic blocked. Check the effective configuration. The gateway checks readiness before forwarding requests. Confirm it denies access if the plugin or a required service is missing.
5. **Test with a dedicated mailbox.** Check that a correct password alone cannot sign in. Test enrollment, spare keys, sending mail, attachments, polling, saved drafts, client IP reporting, network changes, reset and recovery. Compare the Roundcube user ID, preferences, identities, folders and address books with the original profile. Inspect logs at each proxy and service.
6. **Open access after approval.** Send individual invitations through a separate trusted channel. Monitor HTTP denials, gateway checks, authentication failures, `mp_audit` events and the age and number of pending `mp_cleanup` jobs. Investigate persistent errors or a growing queue.

## Recover from a failed release

Close the public route first. Use a tested image that requires passkeys and a compatible database. Keep password-only login disabled.

A restored backup may revive revoked keys or invitations. Before reopening, discard all sessions and issue a fresh invitation for every restored account. A reset leaves historical backups and copies on users’ devices intact.

## Upgrade or package a release

Build each candidate from an unmodified upstream release in isolation. Review Roundcube hooks and session behavior before changing the candidate’s version check. Repeat the full test suite and site checks, including denial tests. The current build targets 1.7.7. The team has not evaluated Roundcube 1.6.

From a clean repository root, run `./bin/package.sh`. It writes the plugin, its locked PHP dependency and a SHA-256 checksum under `dist/`. Use the image, gateway, configuration and schema from the same revision. The archive alone cannot block access if the plugin is missing. The project has yet to choose a license for its own code.
