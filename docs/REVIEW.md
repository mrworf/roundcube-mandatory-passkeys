# Implementation security review

Reviewed the roundcube-mandatory-passkeys working tree based on 58957dffcc31760d89053996d753ec634e44d131 on 2026-12-29 UTC. This is a developer review of the new PHP, JS, PostgreSQL schema, Docker and proxy configuration. An independent reviewer has not assessed the design. See SECURITY.md for the threat model.

The protected interfaces are the login POST, enrollment and assertion endpoints, settings, mail requests, attachments, Redis sessions, operator CLI and gateway. The principal assets are invitation tokens, key material, backend passwords, active sessions and message contents. The trust model includes unauthenticated browsers, different mailbox owners, authorized operators and custodians of persistent stores. The runtime, deployed JavaScript and proxy must be trusted.

## Evidence and corrections

| Control | Observation | Status |
|---|---|---|
| Request metadata | The stock Apache access log included native request tokens from query strings and referrers. The image now uses method, path, status and time. The gateway strips the upstream referrer. | Corrected locally. Check the external proxy separately. |
| Concurrent logout | Background mail requests could finish after the logout response. The old session index entry is now required at shutdown and the temporary login page gets a new session ID. | Regression tested through immediate sign-in after logout. |
| Session revocation | Generation and active credential checks precede normal action dispatch. Removing a key deletes its indexed sessions. A durable account cleanup job survives cache failure. | Verified locally including interruption after assertion. |
| Dependency failure | The private gateway requires a separate successful check before forwarding. | Missing plugin, unsupported authentication plugin, missing key and Redis outage tested. |
| Storage separation | The test plugin dump and application access logs excluded the fixture password, invitation and intermediate. A sampled live session record contained no clear fixture password. | Sample-based only. Inspect real monitoring, backup and TLS termination separately. |

These are control observations and hardening corrections. No demonstrated unauthorized mailbox access was found in the tested flows. No CVSS score is assigned to an unverified attack scenario.

## Reproduction and limits

Use tests/run.sh for PostgreSQL and envelope tests, then tests/start.sh and tests/browser.sh for Chromium and the isolated mail stack. The tests use two test accounts, real PHP and PostgreSQL, browser-managed virtual authenticators and GreenMail. They do not prove security against a compromised host. Readiness is a necessary condition for access, not a substitute for reviewing each installed plugin.

Before deployment, independently assess the envelope and auth design. Confirm the site's exact plugin versions, imported identity mappings, forwarding headers, mTLS policy, persistent secret permissions, backup controls, restore process, mobile/desktop device behavior, saved drafts around session expiry and upgrade path. The packaged release is intentionally restricted to 1.7.7. No claim of compatibility with another release is made.

## Local verification record

On 2026-12-29 UTC, 34 PostgreSQL, encryption and help checks passed. The upgrade check found unchanged upstream 1.7.6 and 1.7.7 PostgreSQL schema files and preserved a synthetic user ID and preferences across schema installation and repeated issuance. This covers schema compatibility only. The 1.7.7 browser suite reported 23 passing checkpoints including verified SMTP submission to GreenMail, IMAP attachment download, saved draft recovery, sign-in with a second key, deletion, stale password, changed IP, key and Redis outages, actual Settings navigation and cleanup retry via the CLI. The edge Nginx template passed nginx -t with a fixture proxy address. The production Compose definition passed docker compose config validation with placeholders. No production rollout or independent assessment was performed.

The follow-up browser suite passed 27 checkpoints, including a simulated plain byte array response on creation and assertion, missing creation-time PRF results requiring a second prompt, invalid byte rejection and enrollment autofill hints. The original build stopped before submitting registration with the simulated array. The simulation exercises the application code in Chromium. Firefox with the actual 1Password extension still requires a user test.
