# Deployment and recovery

The files under deploy/ are a candidate Compose configuration for the supplied Apache and PostgreSQL 16 stack. They have not been deployed to production. Keep the old installation intact while rehearsing on a separate copy. Never attach two database servers to one volume. Use an isolated network and distinct hostname, RP ID, secrets and volume for rehearsal.

## Prepare

1. Record the effective Roundcube version, login_lc, username_domain, username_domain_forced, canonical IMAP host, database volume, proxy IP and actual installed plugin versions. The image currently requires 1.7.7. Rehearse schema upgrades on a database copy, including existing preferences, identities, folders and address books. Avoid version downgrades.
2. Compare the canonical logins against the users table and the authoritative mailbox directory. The implementation accepts ASCII local usernames or full addresses on one fixed TLS host. It cannot resolve aliases or multiple possible hosts. Disable alternate authentication, aliases and username-rewriting integrations. Resolve any ambiguity before issuing invitations. Keep smtp.example.org as the IMAP host to preserve existing user lookups.
3. Set deploy/.env with DATABASE_VOLUME (the existing named volume), MAILBOX_FORMAT (email or local), MAILBOX_DOMAIN (optional), LOGIN_LC (0, 1 or 2), EDGE_IP (one fixed trusted TLS proxy address), and PINNED_PLUGINS. Supply the existing packages as a comma-separated list with exact reviewed versions using package:version notation. The packages in the supplied setup are radialapps/banner-ics, johndoh/contextmenu, jfcherng-roundcube/show-folder-size and kitist/html5_notifier. Rehearse all four, archive, zipdownload and newmail_notifier with passkeys loaded first. The web image uses the official entrypoint for Composer packages. Preserve the tested dependency lock and image digest for releases. Prevent external auto-update jobs from replacing any component before verification.
4. Mount the existing /srv/roundcube configuration read-only. Review it for conflicts and legacy credentials. The final zz-passkeys.php include applies the new policy. Confirm all other overrides run before it. Customize deploy/settings.php with any combination of passkeys_help_message, passkeys_help_url (HTTPS), and passkeys_help_email. Omit or null all three for the default administrator message.
5. Supply deploy/secrets/db-user and db-password using the existing credentials. Generate separate wrapping-key and session-key files once using `openssl rand -hex 32` for each. Restrict host access and ensure the web worker can read the mounted secrets. Never overwrite a key during an update. The wrapping key must be backed up separately from the database. Loss or replacement requires fresh enrollment. Replacing the session key requires clearing all active sessions.
6. The existing edge must terminate HTTPS, overwrite X-Real-IP from the connection, overwrite X-Forwarded-Proto and discard client-supplied forwarding headers. Only the gateway belongs to common_network. Keep the Apache origin inaccessible from users, including through old routes. Only the trusted edge may reach the gateway. Recreate the gateway after origin IP changes. Test origin isolation and header handling with the actual proxy. No client certificates are assumed for backend mail.

## Rehearse and cut over

From deploy/, validate with `docker compose config --quiet`, then build with `docker compose build web`. The gateway performs a separate authorization subrequest before forwarding. The web plugin also checks the configured version, plugin order, storage, security settings and keys. An absent dependency or disabled plugin should close the route. Run the negative browser tests on every release and retest a known valid mailbox password without a passkey before exposing the new instance.

1. During an authorized maintenance window, block external traffic, stop the old web instance and ensure a restorable backup exists. Stop the old database before taking exclusive ownership of its volume. Ensure the volume contains the expected initialized PostgreSQL 16 cluster. Preserve the original credentials and database name.
2. Start roundcubedb and cache. Install schema.sql exactly once as the application database owner with ON_ERROR_STOP enabled. The initial schema requires pgcrypto. It creates only mp_ tables and does not import previous credentials. Never run the test harness against production. Verify the schema on a restored copy first.
3. Drain all previous session stores. For stock PostgreSQL sessions clear only the confirmed Roundcube session table during maintenance. Invalidate old Redis namespaces if applicable. Keep sessions, request bodies and intermediate values out of backups and diagnostic captures. Start the new private cache empty with persistence disabled. Keep externally retained snapshots subject to existing retention rules.
4. Start web, cleanup and gateway with external traffic still blocked. Check the effective configuration and the independent gate. Test a dedicated administrator-controlled mailbox, failed password-only login, adding a spare, SMTP delivery, attachments, polling, drafts, real client IP, network changes, reset and recovery. Verify the same pre-existing Roundcube user ID and preferences. Review logging at every proxy and service.
5. After review and acceptance, distribute individual invitations out of band. Monitor HTTP denials, gate failures, authentication failure logs, mp_audit records and the age and size of mp_cleanup. Investigate sustained failures or a backlog. The cleanup service retries every minute.

## First enrollment or immediate reset

```sh
docker exec -it -e PASSKEYS_OPERATOR=operator-id roundcubemail php plugins/passkeys/bin/passkeys.php enroll user@example.org
docker exec -it -e PASSKEYS_OPERATOR=operator-id roundcubemail php plugins/passkeys/bin/passkeys.php enroll alice --expires 24h
```

Choose the single command matching the configured login format. Default lifetime is seven days. Specify positive hours or days. The operator label is supplied by the caller, so correlate with Docker access logs. Without a label the CLI records its effective UID. Restrict Docker access to trusted operators. The CLI creates an invitation even for a syntactically valid unknown account. Verify the exact canonical login first. A typo cannot be corrected by editing the token.

A repeat command revokes access immediately. The token prints once on stdout. Never record it in tickets, transcripts or the locked mailbox. Exit 3 means the reset committed and a token was issued but session cleanup remains queued. Retry only the cleanup job with `docker exec roundcubemail php plugins/passkeys/bin/passkeys.php cleanup`. Another enroll command supersedes the invitation. Expired or lost invitations, consumed enrollment sessions, five failed password attempts, loss of the final key and stale mailbox passwords require fresh enrollment.

## Rollback and upgrades

On any failure close the edge route. Return to a tested mandatory-authentication image and compatible database only. Do not expose password-only login. A restored snapshot may include revoked keys and invitations. Keep the route closed, discard all sessions and require fresh enrollment for every restored account before reopening. Reset does not erase historical backups or copies on authenticators.

For upgrades, build from the new unmodified upstream release in isolation, review hook and session behavior, adjust the version check only for the candidate and repeat the complete test suite and site-specific checks. Production configuration pins the baseline image. Roundcube 1.6 has not been evaluated.

## Package

Run `./bin/package.sh` from a clean checkout to export the image's passkeys directory and locked PHP dependency with a SHA-256 checksum under dist/. Use the Compose image and the separate gateway, configuration and schema from the same revision. The PHP archive by itself cannot enforce the missing-plugin gate. No license has been selected for distribution of original project code.
