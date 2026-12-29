# How mandatory passkeys protect Roundcube

**A mailbox password alone cannot sign you in to this webmail service.** You need an invitation and the password to set up your first passkey. After setup, you use a verified passkey to sign in.

Roundcube still needs the password to read and send mail. The plugin keeps an encrypted copy and recovers it when you sign in. This lets the site keep its mail server, existing Roundcube profiles, address books and preferences.

This guide explains why the design works this way, what information each service handles and where the protection ends. For setup and recovery, use the [administrator guide](OPERATIONS.md). For test results and open issues, see the [review record](REVIEW.md#hardening-follow-up).

## What does this protect?

| Situation | What the design does | What still matters |
|---|---|---|
| Someone learns the mailbox password | Webmail requires a passkey. First enrollment also requires an invitation. | The mail server controls direct IMAP and SMTP access. Its own password policy still applies. |
| Someone copies the database | The database contains an encrypted password and a separately protected key for each passkey. | The copy still reveals account names, IP addresses, audit records and other Roundcube data. Restrict access to backups. |
| Someone loses a device | A spare passkey can authorize deletion of the lost key. An administrator can reset the whole account. | A synchronized passkey may exist on several devices. Deleting it in webmail revokes all copies for this site. |
| Someone copies session cookies | The plugin checks the client IP, account, passkey and time limits on each protected request. | Cookies can still work from the same public IP until the session ends. A user can read mail without approving each request. |
| A service stops responding | The gateway denies access if it cannot verify that the plugin and required services are working. | Users may lose access until the service recovers. Keep the password-only route closed during repairs. |

**The running server and browser must be trustworthy.** A compromised server can capture a password while Roundcube uses it or deliver altered JavaScript. A compromised browser can read messages and sensitive values. The design also relies on the HTTPS proxy, the passkey provider and the people who manage the host.

## Why require an invitation?

Anyone who knows a password could otherwise register the first passkey. An operator checks the person’s identity and exact login, then sends the code through a separate trusted channel. This applies to existing users too.

The [mailbox rules](../src/Mailbox.php) use the configured IMAP host and the login after Roundcube’s domain and case rules. A site may use a username or a full email address. One fixed host and one login rule help a reset reach the right account. Changing either can separate a user from an existing profile.

The [enrollment service](../src/Enrollment.php) generates 32 random bytes and gives the operator a code. PostgreSQL stores its SHA-256 hash. The default lifetime is seven days. A matching invitation allows up to five password checks. The server checks the password over a separate IMAP connection.

Once that check succeeds, the service consumes the invitation. Only the browser session that started setup can finish it. If setup stops, [issue a fresh invitation](OPERATIONS.md#issue-an-invitation-or-reset-access). Reusing a consumed code would let a second browser restart enrollment.

## Why does the user approve a second prompt?

Creating a passkey saves it with the provider. The next prompt checks that the user can sign with it and that the browser can unlock the password. This catches providers that save a key but cannot supply the required [WebAuthn PRF result](https://www.w3.org/TR/webauthn-3/#prf-extension).

1. The browser creates a passkey. If the provider omits the PRF result during creation, the browser may ask the user to select the new key again.
2. The server records a pending key and sends a fresh challenge, a random value for the passkey to sign. A pending key cannot open a mailbox.
3. The [verification code](../src/Ceremonies.php) checks the signature, site address, passkey domain, challenge, account and the provider’s confirmation that it verified the user.
4. For the first key, Roundcube signs in to IMAP. The plugin checks the account again before activating the key. A spare must also pass an IMAP check before it counts as a working key.

## How the plugin protects the mailbox password

The plugin encrypts the password once per account version. Each verified passkey has its own protected copy of the key that unlocks that password. This lets a user add or delete a spare without changing the mailbox password or updating every other device.

| Step | What happens | Why |
|---|---|---|
| Encrypt the password | The [server](../src/Envelope.php) creates a random 32-byte data key. It encrypts the password with that key and encrypts the data key with a separate server key. Both operations use XChaCha20-Poly1305 and fresh nonces. | A database copy alone lacks the server key. Each operation checks its purpose, format version, mail host, login, account ID, account version and random user identifier. This helps detect records copied between accounts. |
| Protect each passkey’s copy | The [browser](../client.js) asks the passkey provider for a 32-byte result from a pseudorandom function (PRF). It uses that result as an AES-GCM key to encrypt the server-protected data key. It includes the account context and credential ID in the check. | The stored copy also needs the passkey’s contribution. The browser keeps the PRF result out of the request. |
| Open the mailbox | After a verified signature, the server returns the protected copy for that passkey. The browser removes its layer and returns the value still encrypted under the server key. The server recovers the password for Roundcube. | The existing mail server can authenticate the user over TLS. The browser sends no mailbox password during ordinary passkey sign-in. |

**Keep request and response bodies out of logs, traces and recordings.** The intermediate value the browser returns is reusable. Someone with that value, the database and the server key could recover the password for that account version. The server cannot independently verify how the browser handled the PRF result.

The site uses a separate key for Roundcube sessions. Protect the active session store and its key as carefully as an unlocked mailbox. Keep the two server keys separate and [back them up carefully](OPERATIONS.md#protect-the-secrets).

## How does Roundcube enforce sign-in?

The HTTPS proxy sends requests to the [gateway](../deploy/proxy.template). Before forwarding a request, the gateway asks Roundcube to confirm the plugin loaded first, the configuration matches, PostgreSQL and Redis respond, and a login without approval would be rejected. This check matters because a missing plugin cannot block a login itself. Block direct access to Apache.

The [plugin](../passkeys.php) checks the request method, origin and Roundcube request token. It rejects a login that supplies a username, password or host. Only a successful passkey check can supply credentials to Roundcube’s authentication hook for that request. Roundcube rotates the session ID on sign-in.

The browser has two minutes to answer each challenge. After verification, the server grants 30 seconds to use the approval in that session. Redis removes the stored challenge or approval when the plugin reads it. This limits reuse.

**Change one passkey at a time.** Two tabs in the same session can replace each other’s pending approval. The [review tracks this issue as SEC-03](SECURITY-REVIEW.md#sec-03). An operation ID links audit entries. It does not isolate concurrent browser actions.

## How sessions start and end

Redis holds temporary challenges, approvals and webmail sessions. The site disables disk persistence so a Redis restart ends sessions. A [readiness check](../deploy/check.php) discards its temporary session to avoid filling memory with a new session for every image or stylesheet.

The default Redis memory limit is 256 MB. The [noeviction policy](https://redis.io/docs/latest/develop/reference/eviction/) refuses writes that need more memory when Redis is full. This avoids silently discarding existing session records. Sign-in can fail at the limit. The worker warns at 80% usage, when the limit is missing or when Redis reports a memory error. Test capacity at the deployment site.

For every protected request, the plugin checks the Roundcube cookies, IP address, mailbox, account version, active key and [session records](../src/Sessions.php).

- A session ends after 30 minutes without activity or eight hours after sign-in. Background polling does not extend the idle limit. Someone with the cookies can simulate activity.
- Adding or renaming a key requires fresh verification. Deleting one requires a different verified key. The server locks the account and checks the approving key again. This prevents deletion of the last working key.
- Deleting the key used for the current session clears the browser cookies and returns the user to sign-in. The new sign-in page receives a fresh session ID so delayed cleanup cannot erase it.

## Why does cleanup run after access ends?

PostgreSQL decides whether a key still grants access. Redis holds the session data. Either service can fail while the other is working.

1. A deletion removes one key. A reset increases the account version, called the *generation*, and replaces its random identifier. It removes the previous keys, password record and any unfinished enrollment.
2. PostgreSQL saves the change, the audit event and a cleanup job together. If the transaction fails, all three roll back. Once it succeeds, the next protected request using a revoked key fails. A request already in progress can finish.
3. The service tries to remove affected sessions immediately. If that fails, a worker retries every minute. A job covers one key or one previous generation. A missing key match leaves other keys alone.

The worker locks each job while it runs. Redis keeps the removal count for one hour so a retry after an interrupted database update can report the count. A Redis restart or a longer delay can make the final count too low. This does not restore access.

## Who can change records?

The [database permissions](../deploy/roles.sql) separate tasks so a service receives only the access its job requires. The database owner runs migrations. Webmail can consume invitations. A separate administrator command issues them. The worker can process cleanup jobs without reading the password or passkey tables.

The [audit service](../src/Audit.php) records each change and links cleanup results by operation ID. It keeps separate one-way references for the affected key and the approving key. If a transaction fails, the service tries to record the failure separately. If the audit store is down, check the service logs.

Runtime roles can append events. They cannot edit previous events. [PostgreSQL administrators](https://www.postgresql.org/docs/16/ddl-rowsecurity.html) can override those controls. Operator IDs are supplied by the caller. Compare them with independent access logs. Restrict access to IP addresses and operator IDs, and apply a [retention policy](https://cheatsheetseries.owasp.org/cheatsheets/Logging_Cheat_Sheet.html).

Before opening the site to users, complete the [independent review and deployment checks](REVIEW.md#before-production).
