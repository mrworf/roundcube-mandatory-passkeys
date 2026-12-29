BEGIN;
CREATE TABLE mp_account (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    backend text NOT NULL,
    mailbox text NOT NULL,
    generation bigint NOT NULL DEFAULT 1 CHECK (generation > 0),
    state text NOT NULL DEFAULT 'invited'
        CHECK (state IN ('invited','registering','verifying','active','locked')),
    UNIQUE (backend, mailbox),
    UNIQUE (id, generation)
);

-- Exactly one invitation or browser-bound enrollment per account.
CREATE TABLE mp_enrollment (
    account_id bigint PRIMARY KEY,
    generation bigint NOT NULL,
    phase text NOT NULL CHECK (phase IN ('invitation','browser')),
    digest char(64) UNIQUE NOT NULL,
    expires_at timestamptz NOT NULL,
    attempts integer NOT NULL DEFAULT 0,
    FOREIGN KEY (account_id, generation) REFERENCES mp_account(id, generation)
);

CREATE TABLE mp_vault (
    account_id bigint PRIMARY KEY,
    generation bigint NOT NULL,
    ciphertext bytea NOT NULL,
    FOREIGN KEY (account_id, generation) REFERENCES mp_account(id, generation)
);

CREATE TABLE mp_credential (
    credential_id bytea PRIMARY KEY,
    account_id bigint NOT NULL,
    generation bigint NOT NULL,
    public_key bytea NOT NULL,
    wrapped_key bytea NOT NULL,
    name text NOT NULL,
    verified boolean NOT NULL DEFAULT false,
    counter bigint NOT NULL DEFAULT 0,
    created_at timestamptz NOT NULL DEFAULT now(),
    last_used_at timestamptz,
    last_used_ip inet,
    FOREIGN KEY (account_id, generation) REFERENCES mp_account(id, generation)
);
CREATE INDEX mp_credentials_by_owner ON mp_credential(account_id);

-- Only opaque generation references may cross into the cleanup queue.
CREATE TABLE mp_cleanup (
    account_id bigint REFERENCES mp_account(id),
    generation bigint NOT NULL,
    requested_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (account_id, generation)
);

CREATE TABLE mp_audit (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    actor text NOT NULL,
    account_id bigint NOT NULL REFERENCES mp_account(id),
    generation bigint NOT NULL,
    event text NOT NULL,
    removed_keys integer NOT NULL DEFAULT 0,
    removed_vaults integer NOT NULL DEFAULT 0,
    removed_enrollments integer NOT NULL DEFAULT 0
);
COMMIT;
