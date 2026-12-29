# Mandatory passkeys for Roundcube

This plugin requires a passkey to sign in to Roundcube webmail. Everyone needs an invitation to enroll, including people who already use Roundcube. You enter your mailbox password during enrollment. After that, you sign in with a passkey.

**This is a pre-release build.** Use test mailboxes. Before you open the service to users, arrange an independent security review, test real devices and verify your proxy and plugins.

| I want to… | Start here |
|---|---|
| Enroll, sign in or manage passkeys | [User guide](docs/USERS.md) |
| Issue an invitation or restore access | [Administrator instructions](docs/OPERATIONS.md#issue-an-invitation-or-reset-access) |
| Check existing mailbox logins | [Read-only identity check](docs/OPERATIONS.md#check-stored-identities) |
| Build or verify the plugin | [Release archive and manifest](docs/OPERATIONS.md#build-and-verify-the-plugin-archive) |
| Test with simulated mail | [GreenMail lab](#test-with-greenmail) |
| Try a real mailbox | [Manual pilot](#test-with-a-real-mailbox) |
| Upgrade an existing passkey installation | [Database and permissions migration](docs/OPERATIONS.md#upgrade-an-existing-passkey-installation) |
| Move an existing site to passkeys | [Deployment and recovery](docs/OPERATIONS.md#prepare-a-test-copy) |
| Understand why webmail still needs a password | [How passkeys and the mail server work together](docs/SECURITY.md) |
| Assess security | [Design choices](docs/SECURITY.md#why-choose-this-design) and [review record](docs/REVIEW.md) |

The project uses the unmodified Roundcube 1.7.7 Apache image, the Elastic skin, PostgreSQL 16 and Redis with persistence off. Its only direct third-party PHP package is [lbuchs/webauthn](https://github.com/lbuchs/WebAuthn) (MIT). The project has yet to choose a license for its own code.

## Test with GreenMail

GreenMail keeps test mail local. The browser tests use Playwright and Chromium with a virtual passkey device. They reset test accounts, change a test password and interrupt services. **Keep these tests separate from live systems.**

### Run the full suite

1. Install Docker with Compose, Git, a POSIX shell, OpenSSL, curl, Node.js 22 or later and npm.
2. Place a Roundcube Git checkout at `../roundcubemail` with tags `1.7.6` and `1.7.7`. The upgrade test compares their PostgreSQL schemas. For a different location, export `ROUNDCUBE_DIR` with the absolute path.
3. From this repository’s root, install Chromium once and run the suite.

```sh
(cd tests && npm ci --ignore-scripts && npx playwright install chromium)
./tests/all.sh
```

To use an existing Chromium build, export `CHROME_BIN` with its executable path. It must support the WebAuthn PRF extension that the plugin uses to protect passwords.

The suite removes its temporary database after the database and upgrade checks. It then starts the webmail lab on IPv4 loopback. Look for the browser checks to report `PASS` and the script to exit with status 0. The lab stays running. Only the isolated test browser accepts the temporary certificate automatically.

### Try the lab yourself

If the lab is already running, skip the start command. Each run of `start.sh` generates a new certificate.

```sh
./tests/start.sh
```

The next command replaces any previous invitation and revokes Lee’s test passkeys and sessions.

```sh
docker compose -f tests/integration.yaml run --rm -T admin enroll lee@example.org
openssl x509 -in tests/local/cert.pem -noout -fingerprint -sha256
```

The command starts a temporary administrator container. Keep its output private.

Open [the lab](https://localhost:8943) in a separate browser profile. Check the certificate fingerprint against the command output. Follow the [enrollment steps](docs/USERS.md#enroll-for-the-first-time) with the invitation from the terminal.

| Test mailbox | Test password |
|---|---|
| `lee@example.org` | `orchid` |
| `sam@example.org` | `peach` |

To try Sam’s mailbox, issue a separate invitation for Sam. Your browser may offer these passkeys on other localhost ports. Remove them from your passkey manager when you finish.

To stop the lab and **delete its Compose volumes**, run this command from the repository root.

```sh
docker compose -f tests/integration.yaml down -v
```

## Test with a real mailbox

**Use a dedicated test mailbox.** This pilot connects to a real mail server. Messages you send and changes you make affect that mailbox. The pilot has its own database, sessions, web address and keys. It listens on loopback and permits outbound connections. The automated tests use GreenMail only.

Set `MP_MAIL_HOST` to the server that accepts both IMAP over TLS on port 993 and SMTP with STARTTLS on port 587. Use the DNS name on the certificate, without a scheme or port. Keep certificate checks enabled. Keep site settings outside version control.

1. Choose the [login format](docs/OPERATIONS.md#choose-the-login-format). From the repository root, run the following command for a full email address. Replace `mail.example.org` with your server. For a username without a domain, change `email` to `local`. Set `MAILBOX_DOMAIN` only if Roundcube adds a default domain in email mode.

   ```sh
   export MP_MAIL_HOST=mail.example.org
   export MAILBOX_FORMAT=email
   ./tests/manual.sh
   openssl x509 -in tests/manual/cert.pem -noout -fingerprint -sha256
   ```

2. Open [the pilot](https://webmail.localhost:8944). Check the fingerprint before trusting the local certificate. If your device needs a trusted development certificate, replace `tests/manual/cert.pem` and `tests/manual/key.pem` with a matching pair and restart the pilot gateway.
3. Run the next command in the same shell so the administrator uses the same login format. Replace `YOUR_TEST_LOGIN` below with the exact test login. **Running this command again revokes that account’s pilot passkeys, invitations and sessions.**

   ```sh
   docker compose -f tests/integration.yaml -f tests/real.yaml run --rm -T admin enroll YOUR_TEST_LOGIN
   ```

4. [Enroll](docs/USERS.md), sign out and sign back in. Send yourself a message with an attachment. Check that you can read it and download the attachment.
5. Save a draft, let the session expire and check the draft after signing in again. Add a spare passkey on a second device.
6. Sign in with two browsers. Repeat the invitation command and check that both browsers lose access. Enroll again with the new code.

Both local stacks store PostgreSQL data in memory. **Stopping or replacing the database container erases local enrollments.** Use the start scripts for upgrades. They preserve a running database and apply the migration in place. Keep the generated keys and secret files private.

The production site has a different web address, so users must enroll there separately.

To stop the pilot and **delete its local Compose volumes**, run the following command in the same shell. This leaves messages on the real mail server.

```sh
docker compose -f tests/integration.yaml -f tests/real.yaml down -v
```
