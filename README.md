# Mandatory passkeys for Roundcube

[![License: GPL-3.0-or-later](https://img.shields.io/badge/license-GPL--3.0--or--later-blue.svg)](LICENSE)
[![Tests](https://github.com/mrworf/roundcube-mandatory-passkeys/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/mrworf/roundcube-mandatory-passkeys/actions/workflows/tests.yml)
[![Dependency audit](https://github.com/mrworf/roundcube-mandatory-passkeys/actions/workflows/dependencies.yml/badge.svg?branch=main)](https://github.com/mrworf/roundcube-mandatory-passkeys/actions/workflows/dependencies.yml)

This plugin requires everyone to sign in to Roundcube with a passkey. A mailbox password alone is no longer enough to access webmail.

To [set up your first passkey](docs/USERS.md#enroll-for-the-first-time), you’ll need an invitation from your administrator, your mailbox password and a device or password manager that supports the WebAuthn PRF extension. Once you’ve signed in, [add a spare passkey](docs/USERS.md#add-a-spare) so you can get back in if you lose a device.

## Deploy on an existing Roundcube site

Use the **official Roundcube Apache image**. Paste the verified `stack.yaml` from a [GitHub release](https://github.com/mrworf/roundcube-mandatory-passkeys/releases) into Portainer and enter your site settings. The stack downloads the matching plugin and startup files, checks the download and prepares your existing PostgreSQL 16 database. You don’t need to build or maintain a Roundcube image.

The [Portainer guide](docs/PORTAINER.md) covers Docker Standalone, the Elastic skin and an existing HTTPS proxy. The stack accepts stable Roundcube 1.7 releases from 1.7.7 onward with the supported database schema. A private Redis service holds sessions in memory. A gateway blocks webmail if the plugin fails to load. Installing the plugin archive alone omits this protection.

1. [Prepare a copy of your site](docs/OPERATIONS.md#prepare-a-test-copy). Match your existing mailbox logins and configure the services, secrets and proxy.
2. [Verify your setup](docs/REVIEW.md#site-checklist) with a dedicated mailbox. Check that password-only sign-in fails and that a passkey opens the correct profile.
3. [Switch the site to passkeys](docs/OPERATIONS.md#switch-the-site-to-passkeys) and [send invitations](docs/OPERATIONS.md#issue-an-invitation-or-reset-access). Existing users keep their preferences and address books. Everyone needs an invitation the first time.

This protects Roundcube webmail. Direct IMAP and SMTP access still follows your mail server’s rules. See [how the plugin protects mailbox passwords](docs/SECURITY.md#how-the-plugin-protects-the-mailbox-password).

## Screenshots

| Sign in | Name your passkey | Create your passkey |
|:---:|:---:|:---:|
| ![Roundcube offers passkey sign-in, invitation enrollment and help](docs/screenshots/login.png) | ![The first enrollment step shows a sample mailbox and the name Personal laptop](docs/screenshots/enroll.png) | ![The second step asks for the invitation code and mailbox password](docs/screenshots/create.png) |

After you save your first passkey, [sign in with it to finish enrollment](docs/USERS.md#enroll-for-the-first-time).

In **Settings → Passkeys**, you can add a spare, rename or delete a key, and check when and where you last used it. **Current session** marks the key you used to sign in.

![Passkey settings with Personal laptop marked as current and Travel key listed as a spare](docs/screenshots/settings.png)

## Quick links

| I want to… | Start here |
|---|---|
| Enroll, sign in or manage passkeys | [User guide](docs/USERS.md) |
| Issue an invitation or restore access | [Administrator instructions](docs/OPERATIONS.md#issue-an-invitation-or-reset-access) |
| Check existing mailbox logins | [Read-only identity check](docs/OPERATIONS.md#check-stored-identities) |
| Build or verify the plugin | [Release archive and manifest](docs/OPERATIONS.md#build-and-verify-the-plugin-archive) |
| Update the plugin | [Current schema](docs/OPERATIONS.md#update-the-plugin-with-the-current-schema) or [upgrade from the original schema](docs/OPERATIONS.md#upgrade-an-existing-passkey-installation) |
| Test with simulated mail | [GreenMail lab](#test-with-greenmail) |
| Check a real mail server from a local installation | [Manual test](#test-with-a-real-mailbox) |
| Understand why webmail still needs a password | [How passkeys and the mail server work together](docs/SECURITY.md) |
| Assess security | [Design choices](docs/SECURITY.md#why-choose-this-design) and [review record](docs/REVIEW.md) |

## Automated checks

GitHub runs the test and dependency workflows on pull requests, merge queue changes and pushes to `main`. You can also start either workflow from the **Actions** tab.

- The [Tests workflow](.github/workflows/tests.yml) checks database permissions, upgrades, sign-in and mail delivery with GreenMail. It also builds the plugin archive and tests the release verifier.
- The [Dependency audit workflow](.github/workflows/dependencies.yml) checks the PHP packages in `composer.lock` and the browser test tools in `tests/package-lock.json` for known vulnerabilities. It runs daily as well, so new advisories can surface between code changes.

The [release workflow](.github/workflows/release.yml) runs both checks for new version tags such as `v1.0.0`. It rehearses installation over local HTTPS, scans the official image and signs the checksums for the stack, plugin, deployment files and reports. See [Publish a release](docs/RELEASES.md).

## Test with GreenMail

GreenMail keeps test mail local. The browser tests use Playwright and Chromium with a virtual passkey device. They reset test accounts, change a test password and interrupt services. **Keep these tests separate from live systems.**

### Run the full suite

1. Install Docker with Compose, Python 3.12 or later, Git, a POSIX shell, OpenSSL, curl, Node.js 22 or later and npm.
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

This optional local setup connects to a real mail server. **Use a dedicated test mailbox.** Messages you send and changes you make affect that mailbox. The local installation has its own database, sessions, web address and keys. It listens on loopback and permits outbound connections. The automated tests use GreenMail only.

Set `MP_MAIL_HOST` to the server that accepts both IMAP over TLS on port 993 and SMTP with STARTTLS on port 587. Use the DNS name on the certificate, without a scheme or port. Keep certificate checks enabled. Keep site settings outside version control.

1. Choose the [login format](docs/OPERATIONS.md#choose-the-login-format). From the repository root, run the following command for a full email address. Replace `mail.example.org` with your server. For a username without a domain, change `email` to `local`. Set `MAILBOX_DOMAIN` only if Roundcube adds a default domain in email mode.

   ```sh
   export MP_MAIL_HOST=mail.example.org
   export MAILBOX_FORMAT=email
   ./tests/manual.sh
   openssl x509 -in tests/manual/cert.pem -noout -fingerprint -sha256
   ```

2. Open [the local webmail site](https://webmail.localhost:8944). Check the fingerprint before trusting the local certificate. If your device needs a trusted development certificate, replace `tests/manual/cert.pem` and `tests/manual/key.pem` with a matching pair and restart the local gateway.
3. Run the next command in the same shell so the administrator uses the same login format. Replace `YOUR_TEST_LOGIN` below with the exact test login. **Running this command again revokes that account’s passkeys, invitations and sessions on the local site.**

   ```sh
   docker compose -f tests/integration.yaml -f tests/real.yaml run --rm -T admin enroll YOUR_TEST_LOGIN
   ```

4. [Enroll](docs/USERS.md), sign out and sign back in. Send yourself a message with an attachment. Check that you can read it and download the attachment.
5. Save a draft, let the session expire and check the draft after signing in again. Add a spare passkey on a second device.
6. Sign in with two browsers. Repeat the invitation command and check that both browsers lose access. Enroll again with the new code.

Both local stacks store PostgreSQL data in memory. **Stopping or replacing the database container erases local enrollments.** Use the start scripts for upgrades. They preserve a running database and apply the migration in place. Keep the generated keys and secret files private.

The production site has a different web address, so users must enroll there separately.

To stop the local test site and **delete its local Compose volumes**, run the following command in the same shell. This leaves messages on the real mail server.

```sh
docker compose -f tests/integration.yaml -f tests/real.yaml down -v
```

## License

You can use, modify and redistribute this project’s original code under the [GNU General Public License](LICENSE), version 3 or any later version (`GPL-3.0-or-later`). The software comes without warranty.

The plugin’s only direct PHP dependency is [lbuchs/webauthn](https://github.com/lbuchs/WebAuthn). The release archive includes the MIT license notices for that library and the Composer autoloader. [Roundcube](https://roundcube.net/license/) retains its own license.
