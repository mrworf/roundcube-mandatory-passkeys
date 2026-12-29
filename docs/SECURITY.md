# How the plugin protects webmail

The plugin requires a passkey to open Roundcube. Roundcube still needs the mailbox password to connect to the mail server. The plugin stores an encrypted copy and recovers the password during sign-in.

## What this design covers

The plugin controls access to webmail. It leaves direct IMAP and SMTP access policies to the mail server. It does not deploy client certificates or bind a session to a particular browser device.

The design assumes you can trust the running server, proxy, browser and JavaScript the server delivers. A compromised component can capture credentials. See the [review record](REVIEW.md) for the checks completed and the work still required.

## What happens when an operator issues an invitation?

The plugin identifies an account by the mail server address and the login after applying Roundcube’s domain and case rules. The [enrollment service](../src/Enrollment.php) locks the PostgreSQL account row while it updates access.

Each account has a version number called a *generation*. A reset makes the following changes in one database transaction.

1. Increase the generation and replace the random account identifier that the passkey provider uses.
2. Remove the old passkeys, encrypted password record and any outstanding invitation or enrollment.
3. Queue cleanup of the previous generation’s sessions.
4. Store a hash of the new invitation and record the reset in the audit log.

If the transaction fails, PostgreSQL rolls back the changes. After it succeeds, checks against the current generation reject old authorizations even if Redis cleanup is pending.

An invitation contains 32 random bytes encoded as 64 hexadecimal characters. A matching code allows up to five password checks. The web endpoints also limit requests by IP address.

## When does a passkey grant access?

1. The server checks the mailbox password over a separate IMAP connection. If the check succeeds, it consumes the invitation and ties enrollment to the browser session.
2. The server sends a one-use challenge to create a passkey. The browser asks the user to save it. At this point the passkey is still pending.
3. The user verifies the new passkey by signing a fresh challenge. WebAuthn calls this signed response an *assertion*.
4. For a first passkey, Roundcube signs in to IMAP and the plugin checks the account again before activating the key. A spare must also unlock the stored password and pass IMAP authentication before it becomes active.

If first enrollment stops after the server accepts the code, an operator must [issue a new invitation](OPERATIONS.md#issue-an-invitation-or-reset-access). Pending keys never count toward the minimum of one verified passkey.

### What the server checks

The browser uses discoverable passkeys, so users can select an account at sign-in. The server checks the exact web origin, the passkey domain (relying party ID), the challenge and the device’s confirmation that it verified the user. The [application](../src/Ceremonies.php) also checks the account, user identifier, key status, generation and requested action.

| Authorization | Lifetime | Scope |
|---|---|---|
| Creation or verification challenge | Two minutes | One use in the requesting session |
| Permission to unlock the password after a verified assertion | 30 seconds | One use for the approved action in the same session |

A user must verify a different active key to delete a passkey. The server checks that key again while it holds the account lock. This prevents deletion of the final verified key.

## How the plugin protects the mailbox password

The server and browser each apply a layer of encryption. The term *wrap* means encrypting a key so it can be stored or transferred.

1. **Server** — The [encryption code](../src/Envelope.php) generates a random 32-byte data key. It uses XChaCha20-Poly1305 to encrypt the password with that key and to wrap the data key with a separate server key. Each operation uses a fresh nonce and authenticates its purpose, the format version, server address, mailbox, account ID, generation and random account identifier.
2. **Browser** — The [client](../client.js) asks the authenticator’s pseudorandom function (PRF) for a result using a fixed application input. It imports the 32-byte result as a nonextractable AES-GCM key in Web Crypto. It wraps the server’s encrypted data key with a random 12-byte initialization vector. It authenticates the account context digest and credential ID. The credential table stores this doubly wrapped key.
3. **Sign-in** — After verifying the signature, the server sends the doubly wrapped key to the browser. The browser removes its layer and returns the data key still encrypted under the server key. The browser excludes the PRF result from the request. The server can now recover the password for IMAP.

**Keep request and response bodies out of logs, traces and browser recordings.** The intermediate value that the browser returns is reusable. Someone with that value, the server key and the database could recover the password for that generation.

The server cannot independently verify how the browser handled the PRF result. Protect session storage and historical backups separately.

## How sessions start and end

Only the startup hook can supply a verified login for the current request. The authentication handler checks Roundcube’s request validation and stops later authentication hooks. Roundcube signs in to IMAP and rotates the session ID. The plugin checks the account under lock before recording the new session in Redis.

For each protected request, the plugin checks the Roundcube cookies, client IP, account generation, active key, [Redis session record](../src/Sessions.php) and time limits.

- A session ends after 30 minutes without activity or eight hours after sign-in. The client reports interaction at most once every 30 seconds. Background polling does not extend the idle limit.
- Someone with valid cookies can simulate activity. Devices sharing a public IP address can appear identical to the IP check.
- A reset revokes all sessions for the account. Deleting one key revokes sessions that used it. These changes block subsequent requests. Operations already underway can still finish.
- During normal shutdown, the plugin removes late Redis writes for revoked sessions. If the process crashes, data may remain until Redis expires it.

Before deployment, complete the [independent review and site checks](REVIEW.md#before-production).
