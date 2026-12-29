-- SPDX-License-Identifier: GPL-3.0-or-later
BEGIN;
CREATE EXTENSION IF NOT EXISTS pgcrypto;
CREATE TABLE mp_account (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    backend text NOT NULL,
    mailbox text NOT NULL,
    generation bigint NOT NULL DEFAULT 1 CHECK (generation > 0),
    handle text NOT NULL DEFAULT encode(gen_random_bytes(32),'hex'),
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
    ciphertext text NOT NULL,
    FOREIGN KEY (account_id, generation) REFERENCES mp_account(id, generation)
);

CREATE TABLE mp_credential (
    credential_id text PRIMARY KEY,
    account_id bigint NOT NULL,
    generation bigint NOT NULL,
    public_key text NOT NULL,
    wrapped_key text NOT NULL,
    name text NOT NULL,
    verified boolean NOT NULL DEFAULT false,
    counter bigint NOT NULL DEFAULT 0,
    created_at timestamptz NOT NULL DEFAULT now(),
    last_used_at timestamptz,
    last_used_ip inet,
    last_action text,
    pending_until timestamptz,
    FOREIGN KEY (account_id, generation) REFERENCES mp_account(id, generation)
);
CREATE INDEX mp_credentials_by_owner ON mp_credential(account_id);

-- A null credential reference covers the entire generation.
CREATE TABLE mp_cleanup (
    account_id bigint REFERENCES mp_account(id),
    generation bigint NOT NULL,
    requested_at timestamptz NOT NULL DEFAULT now(),
    operation_id uuid NOT NULL DEFAULT gen_random_uuid() PRIMARY KEY,
    credential_ref char(64)
);
CREATE INDEX mp_cleanup_by_age ON mp_cleanup(requested_at);

CREATE TABLE mp_audit (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    actor text NOT NULL,
    account_id bigint REFERENCES mp_account(id),
    generation bigint,
    event text NOT NULL,
    operation_id uuid NOT NULL DEFAULT gen_random_uuid(),
    outcome text NOT NULL DEFAULT 'success' CHECK (outcome IN ('success','failure','pending')),
    reason text,
    client_ip inet,
    credential_ref char(64),
    authorizer_ref char(64),
    removed_sessions integer,
    removed_keys integer NOT NULL DEFAULT 0,
    removed_vaults integer NOT NULL DEFAULT 0,
    removed_enrollments integer NOT NULL DEFAULT 0
);
CREATE INDEX mp_audit_operation ON mp_audit(operation_id);
CREATE INDEX mp_pending ON mp_credential(pending_until) WHERE NOT verified;
COMMIT;
