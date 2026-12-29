# Mandatory passkeys for Roundcube

Independent implementation in progress. No project license has been selected. The sole third-party Composer package is [lbuchs/webauthn](https://github.com/lbuchs/WebAuthn), distributed under MIT with its own notice.

## Current boundary

This first slice implements invitation issuance, reset and redemption against PostgreSQL 16. It is not yet a loadable Roundcube plugin. Do not deploy it to protect mailboxes. It does not enforce login, revoke actual webmail sessions, register authenticators or store a real mailbox password.

Run the integration suite with Docker Compose from this repository:

```sh
./tests/run.sh
```

This builds a PHP test runner from a pinned stock Roundcube 1.7.7 image and creates an isolated, disposable PostgreSQL database. No host ports or mail connections are used. Test callbacks simulate IMAP outcomes. Separate PostgreSQL connections exercise overlapping requests at the verification boundary.

## Development CLI

Install dependencies with Composer and apply schema.sql once in an empty development database. Use PASSKEYS_CONFIG to point at a private PHP file returning the settings illustrated in tests/config.php. Keep credentials outside the web root. Use a dedicated database role. Set PASSKEYS_OPERATOR to the operator identity provided by the caller, otherwise the CLI records the effective UID.

```sh
php bin/passkeys.php enroll alice@example.org
php bin/passkeys.php enroll alice@example.org --expires 24h
```

Only the invitation is printed to stdout. Protect the terminal and deliver it independently of the mailbox. Issuing again deletes that account's old credentials, encrypted vault and enrollment, advances its generation and queues cleanup. A worker and request-time generation checks are still required. The CLI cannot determine whether a mailbox exists. This first version supports a fixed TLS backend and ASCII logins, with explicit local or email format. Configuration must match Roundcube. No alias resolution is attempted.

The redemption service verifies the invitation before calling a trusted server-side password verifier. It permits five verification attempts per invitation. It rechecks generation, state, digest and expiry after verification, then exchanges the invitation for a ten-minute binding to a random secret provided by the future browser-session adapter. This grants registration only.

## Next integration work

Connect the resolver to effective Roundcube settings, implement isolated IMAP verification, add the enrollment UI and WebAuthn ceremonies, and enforce the generation on every protected request. Add Redis cleanup retries, failure auditing, credential encryption and session checks before any live mail testing. The CLI and web endpoints must share the same identity and generation rules.
