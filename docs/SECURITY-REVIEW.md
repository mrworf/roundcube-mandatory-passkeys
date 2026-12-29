# Archived security review of mandatory passkeys for Roundcube

**This review describes the earlier pilot.** The findings and test results below apply to the revision listed in the table. See the [hardening follow-up](REVIEW.md#hardening-follow-up) for changes since then, including the remaining issue with concurrent passkey changes.

## Original recommendation

**Recommendation — keep the release in the pilot.** First separate database privileges and stop the readiness check from creating sessions. Then verify that each passkey change applies to the operation the user approved and that revocation cleanup survives a service interruption.

The test suite passed. The review found no demonstrated way to open a mailbox with a password alone or to regain access using a revoked key. Those results cover the tested configuration. They do not establish production readiness.

| Review detail | Scope |
|---|---|
| Repository | `roundcube-mandatory-passkeys`, clean at the start |
| Revision | `93499da726d5e047800d0ddb830f8717ff83cd72` |
| Started | 2026-12-29 06:19:40 UTC |
| Reviewer | Codex, application security review |
| Method | Source and configuration review against the design brief, upstream Roundcube 1.7.7 comparison, existing automated tests and local configuration checks |
| Environments | Disposable PostgreSQL and GreenMail. No access to the real-mail pilot, production services, private proxy settings or production secrets. |

## What to address first

| ID | Priority | Finding | Evidence |
|---|---|---|---|
| [SEC-01](#sec-01) | High, conditional | The web and cleanup services share the database initialization role. The web container also writes the database login to a broadly readable file. | Confirmed in the lab. Verify privileges on the existing volume. |
| [SEC-02](#sec-02) | Medium | A gateway readiness check leaves a new Redis session even for a stylesheet. | Observed in GreenMail. Service capacity remains untested. |
| [SEC-03](#sec-03) | Low, conditional | Concurrent key changes in one session share an approval slot. | Confirmed in code. The effect on two simultaneous wizards needs a regression test. |
| [SEC-04](#sec-04) | Address before rollout | A single-key deletion can commit before session cleanup fails. The worker has no record to retry. | Confirmed in code. The database still blocks the revoked key. |
| [SEC-05](#sec-05) | Address before rollout | The audit trail cannot identify which key changed or track cleanup outcomes per reset. | Confirmed in the schema and event writers. |

The scores below use [CVSS v3.1](https://www.first.org/cvss/v3.1/specification-document). They describe the stated conditions, not the likelihood of a production incident. The last two findings concern cleanup and accountability. Neither establishes a separate loss of access control, so they have no standalone CVSS score.

## SEC-01

### Separate application access from database administration

**High under the conditions below · open.** CVSS 7.8 `CVSS:3.1/AV:L/AC:L/PR:L/UI:N/S:U/C:H/I:H/A:H`.

[Compose](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/deploy/compose.yaml#L3-L25) supplies the same PostgreSQL credentials to database initialization, the web service and the [cleanup worker](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/deploy/compose.yaml#L55-L63). The [plugin](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/deploy/settings.php#L3-L5) uses this login for normal requests. The [official PostgreSQL image](https://hub.docker.com/_/postgres) creates a superuser with that name when it initializes an empty database. An existing volume retains its existing roles. Compose alone cannot establish their current privileges.

The pinned web image reads the mounted secrets and writes a database connection string to `config/config.docker.inc.php` in its startup script (lines 60–81 and 176–188). In GreenMail, the generated file was mode `0644` with traversable parent directories. The lab role had superuser, role creation and database creation privileges. The review checked permissions and role flags without printing the connection string. The lab uses environment variables for its test credentials. The production template uses files that feed the same startup code.

**Impact and assumptions.** The score assumes an otherwise unprivileged local process inside the web container, a readable generated file, network access to PostgreSQL and a role that controls the database. This requires local access. A webmail account alone does not grant it. Under these conditions, a process could read, change or remove the application's data, including the audit history. Database access alone does not establish recovery of dormant mailbox passwords. Reassess the impact if local access or database privileges are more limited.

**Fix and verify**

1. Check role flags, memberships, object ownership and grants on a restored copy. Separate the database administrator and schema owner from routine web, enrollment and cleanup operations. Run migrations with a dedicated role. Account for the image’s automatic database update at startup.
2. Restrict cleanup to reading and completing queued jobs. Give the web service only the rights it needs. Protect audit records from changes by runtime roles. Follow [OWASP database privilege guidance](https://cheatsheetseries.owasp.org/cheatsheets/Database_Security_Cheat_Sheet.html).
3. Restrict the generated configuration to the account or group that runs PHP. Exclude it from image exports, snapshots and support bundles. Check the permissions again after a container restart.
4. On the copy, confirm that ordinary sign-in, reset and cleanup work. Verify from the privilege catalog that the runtime roles cannot administer the cluster or rewrite audit history.

## SEC-02

### Keep readiness checks from writing unused sessions

**Medium · open.** CVSS 5.3 `CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:N/I:N/A:L`.

The [production gateway](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/deploy/proxy.template#L18-L30) and [lab gateway](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/deploy/gateway.conf#L15-L27) run a separate check for every request. They omit the browser’s cookies. [The check](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/deploy/check.php#L2-L8) starts Roundcube, which [starts a session](https://github.com/roundcube/roundcubemail/blob/1.7.7/program/include/rcmail.php#L108-L115). The [Redis driver](https://github.com/roundcube/roundcubemail/blob/1.7.7/program/lib/Roundcube/session/redis.php#L184-L205) saves it on shutdown. With the configured lifetime, a newly saved record can last about 31 minutes.

**Observed behavior.** After the lab suite finished, one normal request for the plugin stylesheet returned HTTP 200. The aggregate Redis key count rose from 2 to 3. The lab reported `maxmemory 0`. The [production template](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/deploy/compose.yaml#L13-L17) sets no explicit memory budget. The [plugin’s request limit](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/passkeys.php#L113-L132) runs after readiness and covers only selected actions.

**Impact and assumptions.** Ordinary public requests can consume shared session storage without authentication or user interaction. Sufficient traffic could interrupt sign-in and active sessions. The estimate covers limited availability impact. There was no load test or observed outage. Actual impact depends on edge limits, memory and traffic.

**Fix and verify.** Keep the independent readiness check and its denial behavior. Discard the check’s temporary session before PHP writes it, including on error paths. Verify this against the stock session handler. Set capacity alerts and a tested memory budget for Redis and its container. Review [Redis memory limits](https://redis.io/docs/latest/develop/reference/eviction/) before choosing an eviction policy for authentication state.

In a quiet GreenMail lab, repeat the single stylesheet check and verify that it leaves no additional session. Repeat the existing missing-plugin, missing-key and Redis outage checks. They must still deny traffic.

## SEC-03

### Bind each final confirmation to its own operation

**Low, conditional · needs an integration test.** CVSS 2.6 `CVSS:3.1/AV:N/AC:H/PR:L/UI:R/S:U/C:N/I:L/A:N`.

The server records the intended action and target with the [challenge](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/src/Ceremonies.php#L171-L187). Each [Redis slot](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/src/Ceremonies.php#L50-L65) is identified by the session and step type. A successful assertion writes to one shared [release slot](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/src/Ceremonies.php#L206-L229) for 30 seconds. The [final request](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/client.js#L346-L358) contains the account’s encrypted intermediate value and a name. The [server](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/src/Ceremonies.php#L268-L295) selects the operation from the current slot and accepts the new label at that point.

**Impact and assumptions.** Two tabs sharing a signed-in session can replace each other’s pending state. A late response can consume the other tab’s approval. A user could see a result that does not match the operation that completed. The name on a rename is also absent from the original approval. The narrow timing window, shared session and user verification limit the impact. The score assumes a limited change within the same account. No cross-account access or change without a valid assertion was demonstrated. The distinct-key requirement for deletion still applies.

**Fix and verify.** Give each operation an unpredictable identifier. Bind the session, account, generation, action, target and proposed name to that identifier before verification. Carry it through verification and completion. Keep the current one-use and expiry checks. Reject mismatches without consuming another operation’s approval. See [OWASP transaction authorization guidance](https://cheatsheetseries.owasp.org/cheatsheets/Transaction_Authorization_Cheat_Sheet.html).

Use two benign rename operations on disposable keys in separate tabs. Each confirmation must change only the intended label or return a clear conflict. Check cancellation, expiry, duplicate submission and reset while a change is pending.

## SEC-04

### Retry cleanup after deleting one key

**Confirmed control gap · open.** A full [account reset](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/src/Enrollment.php#L56-L69) records a cleanup job inside the database transaction. A [single-key deletion](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/src/Ceremonies.php#L276-L295) commits first, then calls Redis. If that call fails or the worker stops, the [cleanup queue](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/schema.sql#L51-L57) has no entry for this key. The browser can report failure even though the key is gone. The redirect for the current key runs only after a successful response.

The [startup checks](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/passkeys.php#L90-L108) require a [current verified credential](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/src/Ceremonies.php#L75-L81). They block later protected requests from the deleted key. Other sessions can leave encrypted data in Redis until it expires. An operation already in progress can still finish. No continued mailbox access was demonstrated.

**Fix and verify.** Record a credential-specific cleanup job in the same transaction as the deletion. Make retries safe to repeat. Preserve sessions belonging to other keys. Distinguish a committed deletion with pending cleanup from a failed deletion. Return the user to sign-in when the deleted key opened the current session.

Use a test double that fails during cleanup after commit. Check that the deleted key immediately loses access, that the job survives a restart and that the [worker](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/src/Sessions.php#L67-L78) removes only the affected session data. Keep the existing normal-path sign-out tests.

## SEC-05

### Record which change completed and whether cleanup finished

**Confirmed audit gap · open.** The [audit table](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/schema.sql#L59-L69) records the account, generation, actor, event and removal counts. The [web event writer](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/src/Ceremonies.php#L44-L48) uses the same actor for every web request and records no reference to the authorizing or affected key. The [failure log](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/passkeys.php#L70-L73) contains a generic message and an IP address. The [command](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/bin/passkeys.php#L26-L48) accepts an operator label and reports the combined cleanup count across queued resets. Failed issuance and per-reset cleanup outcomes have no durable record in this implementation.

**Impact.** During an incident, an operator can establish that a change happened but may be unable to identify the affected key, distinguish a failed reset from an unfinished cleanup or independently verify who ran a command. External operator logs may fill part of this gap.

**Fix and verify.** Record a nonsecret event ID, action, result, safe reason category, internal key references and per-job cleanup result. Correlate operator labels with authenticated infrastructure logs. Record failed transactions separately so a rollback cannot erase the failure record. Keep passwords, invitations, session IDs, request bodies, intermediate values and raw key material out of logs. Limit access and retention using [OWASP logging guidance](https://cheatsheetseries.owasp.org/cheatsheets/Logging_Cheat_Sheet.html).

Verify the event sequence for a successful change, a rejected change, a rolled-back reset and cleanup after an outage. Extend the existing checks for sensitive values to failure logs and worker output.

## Other checks before release

- **Pin the complete release.** The [Dockerfile](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/deploy/Dockerfile#L1-L10) pins Roundcube by digest and installs the plugin’s locked PHP dependency. The [site configuration](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/deploy/compose.yaml#L25-L35) asks the upstream entrypoint to run Composer at startup. The variable check requires a nonempty string. It does not enforce exact versions or lock transitive dependencies. Build and test the full plugin set once, preserve the dependency lock and verify the deployed artifact. GreenMail uses a [smaller plugin set](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/tests/settings.php#L3-L10).
- **Check secret handling beyond the plugin.** The [browser](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/client.js#L44-L98) sends selected WebAuthn fields and keeps the PRF output local. The server sees the enrollment password and the reusable encrypted intermediate value. Verify request and response capture settings, temporary storage, proxy errors, crash dumps, session backups and tracing. The [existing test](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/tests/browser.mjs#L136-L159) samples a plugin database dump and web and gateway logs. It cannot establish what other services retain.
- **Check the site’s identity and network rules.** Verify that every mailbox maps to one [canonical login](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/src/Mailbox.php#L12-L46) and host. Compare the production proxy’s client IP and HTTPS headers with the [template](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/deploy/proxy.template#L1-L17). Check that Apache has no direct public route. Test the real plugin versions, certificates and both mail protocols on a dedicated mailbox before release. Direct IMAP and SMTP clients remain outside the webmail controls.
- **Keep an independent review on the release checklist.** Have a separate reviewer assess the trust assumptions in the [password storage design](SECURITY.md#how-the-plugin-protects-the-mailbox-password), client behavior and session lifecycle. A browser simulation cannot establish the behavior of every real authenticator.

## What passed and how to interpret it

| Check | Result |
|---|---|
| PostgreSQL, storage and help tests | 34 passed. These included invitation replay, concurrent redemption, failed reset rollback, account separation and the attempt cap. |
| Upgrade test | 1 passed. A synthetic profile kept its user ID and preferences across schema installation and two invitation commands. |
| GreenMail browser suite | 34 passed. The covered paths include password-only rejection, rejection of invalid CSRF tokens, separate verification after registration, revocation, logout, key changes, session expiry, service outages and mail delivery. |
| Source and deployment checks | Compared hooks and Redis storage with the local Roundcube 1.7.7 tag. Checked the pinned image’s startup script, lab file modes, role flags and aggregate Redis counts. |

The [startup and authentication hooks](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/passkeys.php#L90-L161) require a verified request-local login before Roundcube receives the password. The [WebAuthn integration](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/src/Ceremonies.php#L139-L154) checks the exact origin and rejects cross-origin client data. The installed library’s parameter order matches the plugin’s user verification and presence requirements. The [assertion handler](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/src/Ceremonies.php#L206-L220) also checks account and key state. The tests confirmed that registration alone did not open mail and a reset interrupted an unfinished sign-in.

The test for a Redis outage [stops and restarts the cache](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/tests/browser.mjs#L431-L444). Persistence is off, so that test proves queue handling and recovery after an empty restart. It does not demonstrate cleanup of surviving records after a temporary network interruption. The absolute-timeout check uses a [synthetic expired reference](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/tests/check-session.php#L15-L28). The IP test changes proxy trust in a fixture. Test these boundaries separately on an isolated deployment copy.

### Reproduction record and limits

I ran `git rev-parse HEAD`, `git status --short`, `date -u`, source inspection and `./tests/all.sh`. The [lab startup script](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/tests/start.sh#L4-L16) replaced its certificate while the running gateway still served the previous one. I compared the fingerprints and restarted only the GreenMail gateway. The suite completed with exit status 0. Reload the lab gateway when the script rotates its certificate. Keep TLS verification enabled.

The [lock file](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/93499da726d5e047800d0ddb830f8717ff83cd72/composer.lock#L8-L21) selects `lbuchs/webauthn` v2.2.0. The [Packagist listing](https://packagist.org/packages/lbuchs/webauthn) displayed zero advisories when checked. npm reported zero known vulnerabilities for the test dependencies. These are limited checks. They do not cover the production plugin graph, operating system packages or container images.

This review used the new plugin repository, its tests and the unmodified Roundcube tag. It did not change application code, run a load test, assess the live mail server or perform an independent cryptographic assessment. No combined path to unauthorized mailbox access was established.
