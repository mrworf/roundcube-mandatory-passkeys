# Security design and review scope

This is an implementation for independent review. The repository contains new code and uses the MIT-licensed lbuchs/WebAuthn dependency. Project licensing is undecided. Stock Roundcube and development tools retain their own terms.

## Account and credential lifecycle

The account identity is a fixed backend URI plus the canonical login. The CLI issues an invitation under a PostgreSQL account lock. A reset increments the generation, replaces the random handle, removes current credentials, vault and enrollment, writes a cleanup job and commits the new digest and audit event together. The invitation contains 32 random bytes represented as 64 hex digits. A matching digest permits at most five password checks. An additional per-IP limit applies to the web endpoints.

The trusted server checks the password with a separate IMAP connection before consuming the digest. The server immediately exchanges the short-lived enrollment binding for a session-bound creation challenge. Creating a credential grants no mailbox access. The client must complete a fresh assertion using the newly created credential. A first key becomes active only after native IMAP login and a final account check. An additional key must independently unlock the vault and pass IMAP authentication before activation. Pending records never count as working keys.

The browser uses discoverable credentials with user verification. Registration and assertion validate the exact configured origin, challenge, RP and user verification. The application also checks the resolved account, user handle, key state, generation and action. The server issues two-minute single-use challenges. A verified assertion grants a 30-second one-use release scoped to the current temporary or authenticated session. Reset invalidates old authorizations through database lookups. A canceled enrollment after redemption requires an administrator.

## Secret boundaries

The server creates a 32-byte random data key. Sodium XChaCha20-Poly1305 encrypts the password under that key and protects the key under the independent mounted server key. Each layer authenticates its purpose and a versioned context including backend, mailbox, account ID, generation and random handle. Every encryption uses a new nonce.

The browser uses the authenticator PRF with a fixed application input and imports the 32-byte result as a nonextractable Web Crypto AES-GCM key. It wraps the server envelope with a random 12-byte IV and authenticates the context digest and credential ID. Only the combined outer wrap is stored in the credential table. During login the server releases that wrap after verifying a signature. Only the still-encrypted server envelope returns to the server. PRF results are explicitly excluded from the network payload.

The intermediate is reusable. Capturing one intermediate plus the server key and database can reveal that generation's password. Never persist request bodies, response bodies, authorization data or browser recordings. A hostile running server, modified JavaScript or compromised browser can capture credentials. The server cannot independently attest to correct client-side PRF handling. The encryption design assumes an honest client during registration and login. Session storage and historical backups are separate risks.

## Authorization and revocation

Only the startup hook can populate a request-local verified candidate. The authenticate handler requires native request validation and terminates the hook chain. Roundcube then uses its own IMAP login and session rotation. The final check runs under an account lock before indexing the rotated session. All protected requests validate native cookies and IP, account generation, active credential, Redis membership, activity and absolute lifetime. A real interaction refreshes the idle key at most every 30 seconds. A holder of valid cookies can simulate activity. IP binding cannot distinguish devices on the same NAT.

Reset and credential deletion invalidate subsequent requests. They cannot recall already dispatched operations. A shutdown check removes late Redis writes after revocation under normal shutdown. A process crash may leave material until Redis expiry. No browser session binding, direct IMAP or SMTP access policy, or client certificate rollout is included.

## Review before rollout

Independently review the cryptographic composition, browser trust model, server and proxy logging, replay protection, plugin ordering, direct origin isolation, race tests, deployment secrets, session lifecycle, recovery and backup restoration. Do not allow an untested build to receive traffic. The automated suite does not substitute for this review.
