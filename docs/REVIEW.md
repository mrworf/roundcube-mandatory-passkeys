# Security review and test results

The [deployment rehearsal](../tests/deployment.py) checks the official Roundcube image, release installer, private service roles and gateway with a disposable database. The results below describe earlier revisions. All 130 checks passed for revision `025c4a5`. These checks cover the plugin, its release archive and a simulated mail service. Use the [site checklist](#site-checklist) to verify your own configuration.

The project has undergone code review and automated testing. It has not had an independent security audit. The [security guide](SECURITY.md) explains which systems must remain trustworthy and what happens if a component fails.

## Follow-up on revision e9ccd4c

The [second review](SECURITY-REVIEW-e9ccd4c.md) identified three items for the mandatory passkey plugin. On 29 December 2026 the updated implementation passed 71 database and service checks, 3 migration and permission checks, 46 GreenMail browser checks and 10 release checks. The lab used disposable accounts and storage. The review and earlier results below describe their original revisions.

| Finding | Result for the plugin | What we verified |
|---|---|---|
| SEC-05 | Resolved | The [cleanup tests](../tests/cleanup.php) distinguish an empty reset from a worker that finishes first. A job held by another worker remains pending without recording a false failure. The audit event retains the worker’s count. |
| SEC-06 | Resolved for the passkey archive | The [release tests](../tests/release.py) accepted the matching archive and rejected a dirty build, a stale revision, missing or altered files, changed dependency versions or references, and incorrect checksums or manifests. The old local archive was set aside. Site plugin management is outside this release check. |
| SEC-07 | Resolved for configuration validation | The [identity tests](../tests/identity.php) cover both login formats, each supported case setting and forced domains. GreenMail checks covered the read-only command, incompatible mappings, rejected web and administrator settings, and unchanged account generations. |

Before switching an existing site, [check stored identities](OPERATIONS.md#check-stored-identities) on a copy of the site and confirm that the mail server treats each login as intended. A read-only database comparison cannot determine which aliases the server accepts. The changes require no new database permissions or schema update on version 2.

## Hardening follow-up

The [original review](SECURITY-REVIEW.md) covered revision `93499da`. Developers checked the following fixes in a working tree based on `58957df`. The [follow-up](#follow-up-on-revision-e9ccd4c) covers the additional cleanup reporting fix for SEC-05.

| Finding | What changed | What we verified |
|---|---|---|
| [SEC-01](SECURITY-REVIEW.md#sec-01) | Webmail, invitation commands and cleanup use separate database roles. The current stack limits administrator credentials to the database and a short-lived provisioning service. | We checked the grants, generated file permissions, sign-in, resets and cleanup. The runtime roles cannot edit existing audit entries. |
| [SEC-02](SECURITY-REVIEW.md#sec-02) | The gateway discards the session created during a readiness check. Redis has a memory limit and the worker reports capacity warnings. | Repeated stylesheet requests left no sessions or cookies. Missing dependencies still blocked access. We have yet to measure production capacity. |
| [SEC-03](SECURITY-REVIEW.md#sec-03) | Each operation has its own challenge and one-use approval. The server checks the action, key and reviewed names. | Two tabs renamed different keys. Conflicting changes to one key, mismatched details, duplicate submissions, expired approvals and a reset during a change all failed safely. |
| [SEC-04](SECURITY-REVIEW.md#sec-04) | Deleting one key now queues cleanup in the same transaction. The worker can retry the job. | We interrupted cleanup, retried after a restart and checked unrelated sessions. Deleting the current key signed the user out. Old cookies failed and the spare worked. |
| [SEC-05](SECURITY-REVIEW.md#sec-05) | Operation IDs link a change to its outcome and cleanup count. The audit table uses separate references for the affected key and the key that approved the change. | We checked successful changes, rejected requests, a rolled-back reset, retry counts and sample logs for exposed test secrets. |

The run passed 40 database and service checks, 3 migration and permission checks and 45 GreenMail browser checks. The migration test restored a sample database with the original plugin schema. It preserved the enrolled key, encrypted password record, pending reset, audit history and Roundcube preferences.

The [two-tab tests](../tests/browser.mjs) used two Settings pages in one Chromium session. Both used the first page’s virtual passkey device. We paused requests before verification and again before saving. A canceled prompt and a mismatched response left the other tab’s request usable. Both tabs could finish their own changes. We shortened the Redis expiry in the test after checking the 30-second limit.

We also updated the local test installation without replacing its database or session store. We checked the gateway, worker, role setup and existing enrollment record. This check did not sign in to a live mailbox or send mail.

## What the earlier review covered

The review followed sign-in requests, enrollment and passkey verification, Settings, mail and attachments, Redis sessions, administrator commands and gateway checks. It considered access by signed-out visitors, other mailbox owners, operators and people who manage stored data.

The assets at risk include invitation codes, encryption keys, mailbox passwords, active sessions and messages. The [security design](SECURITY.md) explains which components must remain trustworthy.

## Findings and follow-up

| Area | What developers found or changed | What the tests covered |
|---|---|---|
| Access logs | Apache logged tokens in query strings and referrers. The image now logs method, path, status and time. The gateway removes the referrer before forwarding requests. | Local logs only. Check the external proxy separately. |
| Logout | A background request could finish after logout. The plugin now checks the old session’s index entry at shutdown and gives the temporary login page a fresh session ID. | Immediate sign-in after logout. |
| Revocation | The plugin checks the account generation and active passkey before processing a request. It removes sessions for deleted keys and queues reset cleanup in PostgreSQL. | Reset during sign-in, key deletion and cleanup after a Redis outage. |
| Missing dependencies | The gateway checks readiness before it forwards traffic. | Missing plugin, unsupported authentication plugin, missing key and unavailable Redis. |
| Stored data | A sample database export and application logs contained no test password, invitation or intermediate key value. A sampled session contained no readable test password. | Samples only. Check monitoring, backups and the HTTPS proxy at the deployment site. |

## Reproduce the checks

Follow the [GreenMail setup](../README.md#test-with-greenmail) and run `./tests/all.sh` from the repository root. The suite uses two test mailboxes, PHP, PostgreSQL, GreenMail and Chromium with virtual passkey devices. Run the [archive checks](OPERATIONS.md#build-and-verify-the-plugin-archive) separately to verify a packaged release.

| Script | What it checks |
|---|---|
| [run.sh](../tests/run.sh) | Database transactions, password encryption, help settings, concurrent cleanup and retries |
| [upgrade.sh](../tests/upgrade.sh) | Upstream schema differences, restored data, role permissions and a sample profile |
| [start.sh](../tests/start.sh) and [browser.sh](../tests/browser.sh) | Local webmail startup, browser flows, mail delivery and service failures |

### Recorded results

- **Initial review** — 34 database, encryption and help checks passed. The upstream 1.7.6 and 1.7.7 PostgreSQL schema files matched. A sample user kept the same ID and preferences after schema installation and repeated invitations. This test covers schema compatibility only.
- **Initial browser run** — 23 checks passed on Roundcube 1.7.7. They covered Settings navigation, SMTP submission, IMAP attachment downloads, draft recovery, spare keys, deletion, changed passwords and IP addresses, missing keys, Redis failure and cleanup retries.
- **Passkey provider follow-up** — 27 checks passed. The earlier build stopped before registration when a simulated provider returned a plain array of bytes. The updated client handled that response during creation and verification, rejected invalid bytes and requested a second prompt when creation returned no PRF result. The tests also checked autofill hints.
- **Button update at `507f580`** — 33 browser checks passed. They included wizard navigation, clearing sensitive fields, replacement invitations, guided key management and automatic sign-out after deleting the current key. A user also confirmed successful enrollment with Firefox and 1Password on the local test site. Chromium simulations do not cover every Firefox and 1Password configuration.
- **Deployment templates** — The Nginx template passed `nginx -t` with a test proxy address. The production Compose file passed `docker compose config` with placeholder values.

<a id="before-production"></a>

## Site checklist

Use a dedicated mailbox to check the configuration you plan to deploy. Repeat these checks when you change the webmail image, login rules or proxy.

- [ ] Verify the exact plugin versions and load order. Check each plugin’s behavior even when the gateway reports that the site is ready.
- [ ] Check login mappings against existing profiles. Rehearse upgrades, backup restoration and resets on an isolated copy.
- [ ] Verify forwarding headers, direct access restrictions, client certificate policy, secret permissions, logging and backup controls at the actual site.
- [ ] Test supported desktop and mobile devices, including Firefox with 1Password. Check enrollment, spare keys, recovery and saved drafts across session expiry.
- [ ] Confirm that password-only sign-in fails, that the gateway blocks access if the plugin is missing and that a reset ends existing sessions.
- [ ] Check Redis capacity under the expected workload and confirm that you receive [cleanup and capacity warnings](OPERATIONS.md#monitor-cleanup-and-audit-events).

If your organization requires an independent assessment, ask the reviewer to cover password storage, browser trust, sign-in, concurrent requests, session expiry and revocation.
