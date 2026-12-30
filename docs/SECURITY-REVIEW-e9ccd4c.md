# Archived security review of revision e9ccd4c

The recommendation below applies to the revision reviewed on 29 December 2026. See the [follow-up and current test results](REVIEW.md#follow-up-on-revision-e9ccd4c) for the fixes in `025c4a5`.

## Original recommendation

**Keep this revision in the pilot. Do not distribute the existing local archive as this release.** It has a matching checksum but contains older plugin files. Build a fresh release from the reviewed revision and verify the exact plugin set before rollout.

The review found **one open defect in reset reporting** and **one conditional concern about mailbox identity**. Four earlier findings are resolved in the supplied source. The remaining part of SEC-05 concerns the count shown to the operator. I found no evidence in these results that the reporting error restores revoked access.

## Recommended order of work

| Order | ID | Action and reason | Classification | Evidence | Severity | Status |
|---|---|---|---|---|---|---|
| 1 | SEC-06 | Verify what will ship. The local archive differs from this revision and the site plugin versions are supplied separately. | Hardening recommendation | Source-confirmed | Informational | Open |
| 2 | SEC-07 | Validate login case rules before issuing invitations. A reset depends on matching one existing mailbox record. | Potential defect | Conditional | Unrated | Needs verification |
| 3 | SEC-05 | Distinguish zero removals from cleanup completed by another process. | Security defect | Source-confirmed | Low, qualitative | Open |

The release check comes first because all other conclusions depend on deploying the code reviewed here. The identity check comes before resets because a mistaken mapping could affect which account an operator selects.

## Scope and coverage

I reviewed the initially clean working tree of `roundcube-mandatory-passkeys` at `e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f`, starting 2026-12-29 17:41:10 UTC. This was a full project review by one reviewer. I gathered evidence, then checked each conclusion against the enforcing code, contrary evidence and tests. The [archived report](SECURITY-REVIEW.md) and [follow-up](REVIEW.md#hardening-follow-up) supply the original IDs and prior results. Historical test passes do not count as new runs.

An operator selects a mailbox and issues an invitation. A new user must redeem it, verify the mailbox password and complete a separate passkey sign-in before gaining mail access. A signed-in user must approve sensitive changes again. PostgreSQL controls account and key validity. Redis holds short-lived approvals and sessions. The gateway, browser, server and mail services must enforce their respective parts of this policy.

| Area | Coverage | Evidence or limit |
|---|---|---|
| Invitation, reset and identity | Reviewed | `bin/passkeys.php`, `src/Enrollment.php`, `src/Mailbox.php`, `schema.sql` and configuration. Actual mailbox rules unknown. |
| Sign-in, registration, passkey changes and session lifecycle | Reviewed | `passkeys.php`, `src/Ceremonies.php`, `src/Sessions.php`, `client.js` and related tests. Four client checks ran in isolation. |
| Credential storage, rendering and logging | Reviewed | `src/Envelope.php`, `src/Help.php`, client field selection, `src/Audit.php` and deployment settings. No independent cryptographic assessment. |
| Database roles, migration, gateway and recovery | Reviewed | `deploy/`, migration 002, privilege checks, upgrade fixtures and cleanup tests. No running database, cache or proxy was inspected. |
| Release and dependencies | Partial | Build files, package locks, deployment template and a local archive comparison. No assurance about the installed site extensions, image contents or current advisories. |
| Runtime integration | Skipped | No sibling projects, host configuration, private environment files, running services, live mailboxes or external sources were used as product evidence. |

The review used local file inspection, Git revision and status checks, an in-memory archive comparison and isolated client tests. The security checks focused on access decisions, identity, state transitions, audit accuracy, failure handling and release integrity. This report does not certify production readiness.

## SEC-06 — Verify the release artifact and site plugins

**Hardening recommendation · Source-confirmed · Informational · Open**

The ignored local file `dist/passkeys-aa5d125.tar.gz` matched its adjacent SHA-256 file. I compared its contents in memory without extracting or running the package. Its `composer.lock` matched the project. Its `passkeys.php`, `client.js`, `bin/passkeys.php`, `src/Ceremonies.php`, `src/Enrollment.php` and `src/Sessions.php` differed. The archive lacked `src/Audit.php`, which the current [enrollment code](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Enrollment.php#L35-L38) uses.

**What limits this finding.** The archive is [ignored by Git](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/.gitignore#L11). The [Dockerfile](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/deploy/Dockerfile#L1-L10) copies source directly, so the archive does not determine the deployed image. There is no evidence that anyone installed this archive. The [packaging script](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/bin/package.sh#L5-L13) checks for two files and records a checksum. That confirms neither the chosen revision nor the completeness of a package selected later.

The Dockerfile pins the Roundcube image by digest and installs the plugin's locked dependency. However, [Compose](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/deploy/compose.yaml#L41) requires a nonempty package list and leaves version selection to the operator. The [site instructions](OPERATIONS.md#configure-the-services) describe installation at startup. The [production policy](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/deploy/settings.php#L15) includes more extensions than the [GreenMail fixture](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/tests/settings.php#L7). The [startup check](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/passkeys.php#L31-L34) verifies plugin names and loading, not the bytes or dependency versions.

**Release check.** Build the complete site image once with the reviewed extension lock. Record its digest, source revision and package manifest. Test and promote that same image. For the archive, have the release job compare the packaged source and required files against the selected revision. Verify a matching build passes and an older archive or changed extension fails the release check. This adds build work but avoids repeating dependency selection at startup. No CVSS score applies.

## SEC-07 — Validate the identity policy before a reset

**Potential defect · Conditional · Unrated · Needs verification**

A reset must select the same account that the user enrolled. [The operator guide](OPERATIONS.md#choose-the-login-format) defines three case modes. [Deployment settings](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/deploy/settings.php#L9-L11) convert the environment string to an integer before [the resolver](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Mailbox.php#L17-L45) checks it. A nonnumeric value becomes the valid case-preserving mode 0. The [startup comparison](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/passkeys.php#L35-L37) and [Roundcube configuration](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/deploy/config.php#L6-L10) use that same converted value.

[Account creation and reset](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Enrollment.php#L39-L55) select by backend and mailbox. The [schema](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/schema.sql#L3-L13) makes that pair unique. If the mail service treats case variants as equivalent while the database distinguishes them, a change in normalization could make a reset select a different record from the one the operator intended. The earlier record could then remain active.

**What limits this finding.** [Compose](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/deploy/compose.yaml#L42-L44) defaults to mode 2, and [the admin service](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/deploy/compose.yaml#L79-L81) uses the same setting. Correctly configured sites with a single consistent spelling may never encounter this. The guide requires a directory and profile comparison. No effective site setting, directory behavior or duplicate identity was established. CVSS is unscored.

**Correction and check.** Validate the raw setting against the strings `0`, `1` and `2` before converting it. Use the documented default only when appropriate. Reject invalid settings in both web and administrative startup before changing any records. Document how operators verify continuity when changing case rules.

The [existing tests](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/tests/run.php#L27-L36) exercise resolved settings. Add synthetic configuration tests for each valid mode, malformed values and both login formats. Verify invalid input leaves all generations unchanged. With a case-insensitive mail fixture, confirm that supported spellings resolve to the same intended record and that a second mailbox is unaffected. These tests were not run.

## SEC-05 — A completed reset can show the wrong cleanup count

**Security defect · Source-confirmed · Low, qualitative · Open**

The original audit work is largely complete. [Audit records](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Audit.php#L45-L77) now carry operation IDs, outcomes and separate key references. [Key changes](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Ceremonies.php#L273-L280) identify the affected and approving keys. [Reset failures](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Enrollment.php#L58-L65) receive a separate logging attempt after rollback.

One reporting case remains. [Issuance](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Enrollment.php#L45-L62) commits a cleanup job. The [background worker](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/deploy/compose.yaml#L83-L96) and [reset command](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/bin/passkeys.php#L42-L49) can both process it. If the worker finishes first, it records the count and deletes the job in [one transaction](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Sessions.php#L127-L132). The command's [lookup](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Sessions.php#L109-L123) then finds no row and returns zero. The command labels that number as the total for this reset, even if the worker removed sessions.

**What limits this finding.** The lookup already distinguishes a job still locked by the worker and reports pending cleanup. The completed-job case is different. The durable audit event remains the best record, subject to the [documented receipt lifetime](SECURITY.md#L128-L132). Generation checks still reject old sessions. The demonstrated consequence is inaccurate incident reporting to the operator. No independent loss of mailbox confidentiality, integrity or availability was established, so CVSS is unscored.

**Correction and check.** Return a distinct result for an operation whose job is already gone. Print the operation ID and direct the operator to the audit event if the exact count is unavailable. Reserve a numeric zero for a measured zero. Keep the administrator's database privileges narrow.

[Existing cleanup tests](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/tests/cleanup.php#L21-L41) cover locked jobs and retries. Add a disposable test where the worker removes one synthetic session and commits before the command checks the job. Expect the recorded count or a clear handoff message. Compare that with an empty job, a still-locked job and an unrelated session. This timing case was reviewed in source only.

## Earlier findings checked again

| ID | Status in this revision | Evidence and scope |
|---|---|---|
| SEC-01 | Resolved · Source-confirmed | [Dedicated roles and grants](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/deploy/roles.sql#L8-L74), [password staging](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/deploy/prepare-web.sh#L3-L4) and [file permissions](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/deploy/protect-web.sh#L3-L6) address the original shared database owner and generated configuration concerns. Effective grants and mounted file modes remain deployment checks. |
| SEC-02 | Resolved · Source-confirmed | The [gateway](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/deploy/proxy.template#L18-L29) separates the internal request and [the probe](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/deploy/check.php#L2-L18) aborts its session and removes cookies. [Static request tests](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/tests/browser.mjs#L78-L88) cover the original symptom. Per-request processing cost and capacity remain unmeasured. |
| SEC-03 | Resolved · Source-confirmed | [One-use slots](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Ceremonies.php#L35-L67) bind the session, operation and proof. [Final changes](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Ceremonies.php#L312-L334) check the original name under the account lock. [Two-tab tests](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/tests/browser.mjs#L373-L401) cover conflicts, duplicate use and expiry. |
| SEC-04 | Resolved · Source-confirmed | [Single-key deletion](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Ceremonies.php#L315-L345) queues cleanup before commit. [The worker](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Sessions.php#L99-L146) retries outstanding jobs. [Session validation](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Ceremonies.php#L78-L84) checks key validity independently of cleanup. |
| SEC-05 | Open · Source-confirmed | The audit trail is improved. The completed-job count shown to the operator remains unresolved as described above. |

## Additional control evidence

- **Login and enrollment.** [Redemption](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Enrollment.php#L73-L104) limits password checks per valid invitation, then checks the generation and expiry again. [Registration and assertion](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Ceremonies.php#L148-L178) are separate. [The authentication hook](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/passkeys.php#L173-L201) consumes a request-local candidate and checks the final identity before approving the session.
- **Storage.** The [client](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/client.js#L45-L87) selects specific response fields and keeps the provider's PRF output local. The [server](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Envelope.php#L33-L73) binds storage to account context and purpose. The [security guide](SECURITY.md#L113-L119) correctly treats the intermediate value and active sessions as sensitive. The actual capture and backup policies remain unknown.
- **Session duration.** [Server checks](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Sessions.php#L32-L40) enforce a separate idle marker and absolute deadline. [Session creation](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/src/Ceremonies.php#L282-L294) sets the eight-hour limit. The client check below verifies event selection only.

## Verification performed for this review

I ran the unchanged `client.js` in an unprivileged, disposable Node process with a simulated document, clock and request recorder. The sandbox had no project mount, credentials or external network route. It had a temporary filesystem and limits on memory, time and output. The process ended and the temporary filesystem was discarded.

| Test-confirmed client behavior | Result |
|---|---|
| [Activity events](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/client.js#L476-L485) | Initialization and an untrusted event sent nothing. A simulated trusted event sent a token-bearing POST. A repeated event inside 30 seconds was suppressed and one at the boundary was accepted. |
| [Enrollment navigation](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/client.js#L143-L165) | Back and Cancel each cleared both synthetic secret fields without submitting them. |
| [Last-key protection](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/client.js#L301-L328) | With one key, the next action opened the add flow and sent no deletion request. |
| [Current-key warning](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/client.js#L329-L347) | With two keys, the client warned about sign-out twice and identified the spare before any request. |

These are client unit checks. They do not demonstrate server enforcement or real authenticator behavior. I did not run GreenMail. The [suite](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/tests/all.sh#L4-L8) installs dependencies, the [upgrade test](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/tests/upgrade.sh#L5-L15) uses another repository and the [lab](https://github.com/mrworf/roundcube-mandatory-passkeys/blob/e9ccd4c25f18611bc53de4d2ae4cc4988fbafc5f/tests/integration.yaml#L37-L48) uses local state and a second gateway network. This review required isolated synthetic tests confined to this project. No project service was started, stopped or contacted.
