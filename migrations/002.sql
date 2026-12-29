-- SPDX-License-Identifier: GPL-3.0-or-later
-- Apply once to an existing v1 installation, with the old worker stopped.
BEGIN;
ALTER TABLE mp_cleanup DROP CONSTRAINT mp_cleanup_pkey,
    ADD COLUMN operation_id uuid NOT NULL DEFAULT gen_random_uuid() PRIMARY KEY,
    ADD COLUMN credential_ref char(64);
CREATE INDEX mp_cleanup_by_age ON mp_cleanup(requested_at);
ALTER TABLE mp_audit ALTER COLUMN account_id DROP NOT NULL,
    ALTER COLUMN generation DROP NOT NULL,
    ADD COLUMN operation_id uuid NOT NULL DEFAULT gen_random_uuid(),
    ADD COLUMN outcome text NOT NULL DEFAULT 'success' CHECK (outcome IN ('success','failure','pending')),
    ADD COLUMN reason text,
    ADD COLUMN client_ip inet,
    ADD COLUMN credential_ref char(64),
    ADD COLUMN authorizer_ref char(64),
    ADD COLUMN removed_sessions integer;
CREATE INDEX mp_audit_operation ON mp_audit(operation_id);
COMMIT;
