# Why Roundcube needs more than a passkey prompt

**This plugin requires a passkey to open Roundcube, even when the mail server still requires a password.** You enter your mailbox password during setup. On later visits, you approve a prompt on your device.

There are two sign-ins behind that one prompt.

1. **You sign in to Roundcube.** Your device proves that you have a passkey registered for this webmail site. You may confirm with your fingerprint, face or device PIN.
2. **Roundcube signs in to your mail server.** It needs your mailbox password to read messages through IMAP and send them through SMTP. A passkey can prove who you are to webmail. It cannot tell Roundcube your password.

That second sign-in explains most of the design. Roundcube needs the password while you use mail. Between visits, even a copy of the database and the server’s permanent keys should leave it protected.

For setup instructions, see the [user guide](USERS.md) or [administrator guide](OPERATIONS.md).

**The protection applies to this webmail site.** Someone who learns your password cannot use it alone to open Roundcube. They may still be able to connect directly to your mail server. Administrators must protect those connections separately.

## How it works for an existing user

### 1. Alex gets an invitation

An administrator checks Alex’s identity and mailbox login, then sends a single-use code through a separate trusted channel. Alex enters the code and password in Roundcube.

The plugin checks the code and tests the password with the mail server. It closes that connection without opening the inbox. Once both checks pass, the code expires. Only the browser that started setup can continue.

**Why require both?** A person who knows Alex’s password could otherwise be the first to register a passkey. Someone who finds the invitation also needs the password. Existing users follow the same steps and keep their Roundcube preferences and address books.

### 2. Alex saves a passkey and tests it

Alex names and saves a passkey, then selects **Continue to sign in** and approves a second prompt.

Some providers can save a passkey but lack the feature needed to protect the password. The second prompt tests that the key can unlock the password. Only a successful sign-in activates the passkey and opens the inbox.

### 3. Alex signs in on a later visit

Alex selects **Sign in with a passkey**. Roundcube sends a new, random request to the browser. Alex’s device confirms the user and signs the request for this site. The plugin checks the signature, site address, account and passkey status. An answer from an earlier sign-in will not work.

The browser and server then unlock the saved password together. Roundcube uses it to sign in to the mail server over an encrypted connection. The browser does not need to send Alex’s mailbox password again.

### 4. Alex reads mail, sends a reply and signs out

The browser keeps a cookie that identifies Alex’s session. Roundcube keeps an encrypted copy of the password in temporary server memory. It can now reconnect to read mail, download attachments and send replies without prompting Alex for each message.

The plugin checks access on every protected request. The session ends when Alex signs out, after 30 minutes without activity or eight hours after sign-in. Automatic mail checks do not extend it. An IP address change can also end it.

### 5. Alex loses a device

Alex signs in with a spare and uses it to delete the lost key in **Settings → Passkeys**. Webmail ends every session opened with the lost key. If you delete the key you used for your current session, this signs you out too.

A passkey can sync across devices. Deleting it in Roundcube revokes every copy for this site. It cannot remove the saved entry from a device or password manager.

**If Alex loses the last key**, the administrator checks Alex’s identity and [issues a fresh invitation](OPERATIONS.md#issue-an-invitation-or-reset-access). This ends existing webmail access immediately and cancels earlier invitations and unfinished setup. Alex enrolls again with the current mailbox password. The same process works after a password change.

### How the administrator selects the right account

A reset uses the mail server and the exact login stored for the account. For example, a mail server may treat `Alex` and `alex` as the same person while the database keeps two distinct names. Webmail and the invitation command now read the same login rules and reject invalid settings. Administrators must [check existing logins](OPERATIONS.md#check-stored-identities) before changing those rules. The check reports mismatches without modifying records.

## Why choose this design?

The site can keep its mail server and leave Roundcube’s own code unchanged. The plugin uses Roundcube’s built-in support for extensions. The table shows what would change if the site used a simpler option.

| Simpler option | What it would mean for Alex |
|---|---|
| Offer a passkey alongside password sign-in | Anyone with Alex’s password could skip the passkey. The site would still need to defend a password-only route. |
| Ask for the password after every passkey sign-in | The site could avoid keeping a long-term copy. Alex would still have to enter the password on every visit. |
| Let the server unlock every saved password by itself | Someone who copied the database and the server’s permanent keys could recover passwords for users who had been signed out for months. |
| Allow only one passkey | Losing the last copy would leave Alex dependent on the administrator. Separate passkeys make it possible to keep a verified spare. |

Setup takes longer, users need a compatible provider and administrators handle recovery. If your server already lets Roundcube read and send mail without a mailbox password, consider that option first. It may let you avoid storing passwords altogether.

## How the plugin protects the mailbox password

During setup, the plugin encrypts the password with a new random key. It protects that key twice.

1. **The server** encrypts the key with a secret it keeps. This lets the browser help with later sign-ins without learning the password.
2. **The browser** encrypts that protected copy again with a secret the passkey provider can reproduce for this passkey. It sends the protected copy back to the server and keeps that secret out of the request.

At sign-in, the browser removes its layer only after the plugin verifies the signed request and returns the matching copy. The server removes its layer and recovers the password in memory. Each spare gets its own protected copy of the key. Removing one leaves the others working.

**What if someone copies the database and the server’s permanent keys?** The server key can remove only one layer. For a signed-out user, those files alone should be insufficient to recover the password. That protection depends on keeping live sessions and the values exchanged during sign-in out of backups, logs and recordings.

**What if someone takes control of the running site?** The site can see a password while using it. An attacker who controls the site can capture it or change the code sent to the browser. A compromised browser can also expose mail. The design assumes the web server, proxy, browser and passkey provider are trustworthy.

## Why does the site check again when I change a passkey?

An open inbox lets someone read mail. Adding a key would let that person come back after sign-out. Webmail therefore asks for fresh approval to add, rename or delete a passkey. A new spare must pass its own sign-in test. Deletion requires a different working key, so you cannot remove the last one.

Suppose Alex renames **Laptop** in one tab and **Phone** in another. The site gives each request its own ID. It remembers the key, the action and the names Alex reviewed. Each approval works once for its own request. The tabs can finish in either order.

If both tabs try to rename **Laptop**, the first saved change wins. The other tab asks Alex to check the list. This prevents an older screen from silently undoing a newer decision.

## What happens if something goes wrong?

- **The plugin fails to load.** A missing plugin cannot block access on its own. A separate gateway checks that it works before passing requests to Roundcube. Administrators must [block direct access to Roundcube](OPERATIONS.md#check-the-network).
- **The database or session store is unavailable.** Webmail denies access if it cannot check permissions. A restart of the temporary session store signs users out. They can sign back in with their existing passkeys when service returns.
- **Removing old session data takes longer than expected.** The database records the revocation and the cleanup work together. Once saved, the change blocks the next protected request. A worker retries cleanup every minute. A request already in progress can still finish.
- **Someone copies an active session cookie.** The IP check and time limits reduce the opportunity to use it. Someone on the same public IP address may still use a valid cookie. Sign out on shared devices and report lost devices promptly.

## Implementation details for reviewers

The startup checks allow stable Roundcube 1.7 releases from 1.7.7 onward. A version check cannot prove that a new patch works with your site. The [review record](REVIEW.md) describes the controls checked in the project and the fixes verified by automated tests. Use the [site checklist](REVIEW.md#site-checklist) to check your own deployment.

<details>
<summary>How the server checks identity and approval</summary>

The [mailbox rules](../src/Mailbox.php) combine one IMAP host with the login after Roundcube’s domain and case rules. A reset advances the account version, called the generation, and replaces the random user identifier. [Invitation codes](../src/Enrollment.php) contain 32 random bytes. The database stores a SHA-256 hash. The default lifetime is seven days, with up to five password checks per matching invitation.

The [plugin](../passkeys.php) checks HTTPS, the origin, the request token, the approved configuration and the plugin load order. Its authentication hook supplies credentials only for a verified login in the current request. It rejects a login that supplies a username, password or host. Roundcube rotates the session ID after sign-in.

The [verification service](../src/Ceremonies.php) stores a fresh WebAuthn challenge for up to two minutes. A verified response earns a separate random, single-use approval that lasts 30 seconds. For key changes the server binds it to the session, account, generation, passkey used to sign in, operation ID and reviewed details. The server checks those details when it looks up the approval. Redis reads and removes a match in one step. A mismatch leaves the valid approval available.

The device signs the challenge. The server associates that challenge with the change. The device prompt may show only the site name. Review the details in webmail before approving. See [OWASP’s transaction authorization guidance](https://cheatsheetseries.owasp.org/cheatsheets/Transaction_Authorization_Cheat_Sheet.html).

</details>

<details>
<summary>How the two layers and temporary sessions work</summary>

The [server](../src/Envelope.php) creates a random 32-byte data key. It uses XChaCha20-Poly1305 with fresh nonces to encrypt the password and protect the data key. Each operation checks its purpose, format version, mail host, login, account ID, generation and random user identifier.

The [browser](../client.js) uses the 32-byte output of the [WebAuthn pseudorandom function (PRF) extension](https://www.w3.org/TR/webauthn-3/#prf-extension) as an AES-GCM key. It protects the server-encrypted data key and checks the account context and credential ID. A provider that supplies this result only during sign-in can require an extra prompt during setup.

The server cannot verify how the browser handled the PRF result. The intermediate value the browser returns is reusable. Someone who captures it and obtains the database and server key can recover that generation’s password. **Keep request bodies, responses, session data and keys out of logs and diagnostic captures.**

Roundcube uses a separate session encryption key. Protect it and the active [Redis session store](../src/Sessions.php) as carefully as an unlocked mailbox. Redis runs without disk persistence. Its default 256 MB limit and [noeviction policy](https://redis.io/docs/latest/develop/reference/eviction/) can cause writes to fail when memory runs out. The [readiness check](../deploy/check.php) discards its temporary session. [Monitor capacity](OPERATIONS.md#monitor-cleanup-and-audit-events) and test the limit under expected load.

</details>

<details>
<summary>Who can change records and how to check a reset</summary>

Separate [database roles](../deploy/roles.sql) serve webmail, issue invitations and process cleanup. The database owner runs migrations. The worker can complete cleanup without reading password or passkey tables.

The [audit log](../src/Audit.php) links changes and cleanup results by operation ID. It uses separate one-way references for the affected key and the approving key. Failed transactions get a separate logging attempt. Check service logs if the audit store is unavailable.

The command and the worker can both pick up the same reset. Only the process that performed the cleanup knows how many sessions it removed. If the worker finishes first, the command gives the operator a reference for checking the audit event. Access still ends when the reset commits.

The worker locks a job during cleanup. Redis keeps the removal count for one hour so a retry can report it after an interrupted database update. A restart or longer delay can make the count too low. This does not restore access.

Runtime roles can append events and cannot edit past entries. [Database administrators](https://www.postgresql.org/docs/16/ddl-rowsecurity.html) can override those controls. Compare operator labels with independent access logs. Restrict access to IP addresses and operator IDs and set a [retention policy](https://cheatsheetseries.owasp.org/cheatsheets/Logging_Cheat_Sheet.html).

</details>

## How to check the plugin release

[Verify the signed checksum list and stack](PORTAINER.md#2-verify-a-release) before pasting the stack into Portainer. A modified stack could substitute both a download and its expected checksum. The installer checks the downloaded archive against the checksum in the verified stack before extracting it. It has no database credentials. Only the installer can write the shared release files. The official image runs the startup hooks before Apache starts.

The database and the temporary provisioning service receive the database owner’s credentials. Provisioning runs on a private network and prepares the separate keys and logins. Keep Docker and Portainer administration restricted. Anyone who can edit the stack can also change the code or access its keys.

The release signature covers the recorded image reference. A moving Docker tag can point to a newer image later. Rehearse image changes independently of plugin updates.

The [release check](OPERATIONS.md#build-and-verify-the-plugin-archive) compares the archive with the selected Git commit, the locked WebAuthn package metadata and the release manifest. It detects an old archive even when its own checksum is correct. Keep the manifest in a trusted location. This check does not authenticate the publisher or verify other Roundcube plugins.
