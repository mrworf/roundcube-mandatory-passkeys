# Security review and test results

Read the [security review of revision 93499da](SECURITY-REVIEW.md) for current findings, recommended fixes and verification steps. The record below covers earlier work.

**An independent security review and production rollout are still pending.** Developers reviewed the PHP, JavaScript, PostgreSQL schema, Docker configuration and proxy configuration on 29 December 2026 UTC. The review used the working tree based on commit `58957dffcc31760d89053996d753ec634e44d131`. Later browser tests cover additional changes.

The tested flows showed no unauthorized mailbox access. The review did not assign a severity score to hypothetical attacks. The tests cannot establish how the system behaves on a compromised host.

## What the review covered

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

Follow the [GreenMail setup](../README.md#test-with-greenmail) and run `./tests/all.sh` from the repository root. The suite uses two test mailboxes, PHP, PostgreSQL, GreenMail and Chromium with virtual passkey devices.

| Script | What it checks |
|---|---|
| [run.sh](../tests/run.sh) | Database transactions, password encryption and help settings |
| [upgrade.sh](../tests/upgrade.sh) | Upstream schema differences and preservation of a sample profile |
| [start.sh](../tests/start.sh) and [browser.sh](../tests/browser.sh) | Local webmail startup, browser flows, mail delivery and service failures |

### Recorded results

- **Initial review** — 34 database, encryption and help checks passed. The upstream 1.7.6 and 1.7.7 PostgreSQL schema files matched. A sample user kept the same ID and preferences after schema installation and repeated invitations. This test covers schema compatibility only.
- **Initial browser run** — 23 checks passed on Roundcube 1.7.7. They covered Settings navigation, SMTP submission, IMAP attachment downloads, draft recovery, spare keys, deletion, changed passwords and IP addresses, missing keys, Redis failure and cleanup retries.
- **Passkey provider follow-up** — 27 checks passed. The earlier build stopped before registration when a simulated provider returned a plain array of bytes. The updated client handled that response during creation and verification, rejected invalid bytes and requested a second prompt when creation returned no PRF result. The tests also checked autofill hints.
- **Button update at `507f580`** — 33 browser checks passed. They included wizard navigation, clearing sensitive fields, replacement invitations, guided key management and automatic sign-out after deleting the current key. The user also reported successful enrollment in the manual pilot. Chromium simulations do not cover every Firefox and 1Password configuration.
- **Deployment templates** — The Nginx template passed `nginx -t` with a test proxy address. The production Compose file passed `docker compose config` with placeholder values.

## Before production

- [ ] Ask an independent reviewer to assess the encryption layers, browser trust assumptions, sign-in and replay controls, concurrent requests, session expiry and revocation.
- [ ] Verify the exact plugin versions and load order. Check each plugin’s behavior even when the gateway reports that the site is ready.
- [ ] Check login mappings against existing profiles. Rehearse upgrades, backup restoration and resets on an isolated copy.
- [ ] Verify forwarding headers, direct access restrictions, client certificate policy, secret permissions, logging and backup controls at the actual site.
- [ ] Test supported desktop and mobile devices, including Firefox with 1Password. Check enrollment, spare keys, recovery and saved drafts across session expiry.
- [ ] Repeat the [deployment checks](OPERATIONS.md#switch-the-site-to-passkeys) with the exact release. The current package supports Roundcube 1.7.7 only.
