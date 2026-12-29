-- SPDX-License-Identifier: GPL-3.0-or-later
-- Run as the cluster administrator in a dedicated Roundcube database.
-- Existing roles must be dedicated to this installation.
BEGIN;
DO $$
DECLARE
    r text;
BEGIN
    FOREACH r IN ARRAY ARRAY['mp_web','mp_admin','mp_cleanup_worker'] LOOP
        IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname=r) THEN
            EXECUTE format('CREATE ROLE %I LOGIN',r);
        END IF;
        IF EXISTS (SELECT FROM pg_roles p WHERE p.rolname=r AND (
            p.rolsuper OR p.rolcreatedb OR p.rolcreaterole OR p.rolreplication OR p.rolbypassrls
            OR EXISTS (SELECT FROM pg_auth_members WHERE member=p.oid)
            OR EXISTS (SELECT FROM pg_database WHERE datdba=p.oid)
            OR EXISTS (SELECT FROM pg_namespace WHERE nspowner=p.oid)
            OR EXISTS (SELECT FROM pg_class WHERE relowner=p.oid)
        )) THEN
            RAISE EXCEPTION 'Refusing privileged or owning runtime role %',r;
        END IF;
        EXECUTE format('GRANT CONNECT ON DATABASE %I TO %I',current_database(),r);
    END LOOP;
END $$;
REVOKE CREATE ON SCHEMA public FROM PUBLIC,mp_web,mp_admin,mp_cleanup_worker;
GRANT USAGE ON SCHEMA public TO mp_web,mp_admin,mp_cleanup_worker;
REVOKE ALL ON ALL TABLES IN SCHEMA public FROM mp_web,mp_admin,mp_cleanup_worker;
REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM mp_web,mp_admin,mp_cleanup_worker;
-- Explicit Roundcube 1.7.7 tables. Run schema upgrades as the owner before starting web.
GRANT SELECT,INSERT,UPDATE,DELETE ON users,identities,responses,collected_addresses,
    contacts,contactgroups,contactgroupmembers,cache,cache_shared,cache_index,cache_thread,
    cache_messages,dictionary,searches,filestore,uploads TO mp_web;
GRANT SELECT ON system TO mp_web;
GRANT USAGE ON SEQUENCE users_seq,identities_seq,responses_seq,collected_addresses_seq,
    contacts_seq,contactgroups_seq,searches_seq,filestore_seq TO mp_web;
REVOKE ALL ON mp_account,mp_credential,mp_vault,mp_enrollment,mp_cleanup,mp_audit FROM PUBLIC;
GRANT SELECT,UPDATE(state) ON mp_account TO mp_web;
-- Web can count attempts or consume an invitation. It cannot issue, extend or
-- replace an invitation by writing a new digest into a still-invited record.
CREATE OR REPLACE FUNCTION mp_guard_redemption() RETURNS trigger LANGUAGE plpgsql
    SET search_path = pg_catalog AS $$
BEGIN
    IF current_user = 'mp_web' AND NOT (
        OLD.phase='invitation' AND (
            (NEW.phase='invitation' AND NEW.attempts=OLD.attempts+1
                AND NEW.digest=OLD.digest AND NEW.expires_at=OLD.expires_at)
            OR (NEW.phase='browser' AND NEW.attempts=OLD.attempts)
        )
    ) THEN
        RAISE EXCEPTION 'Invalid invitation transition';
    END IF;
    RETURN NEW;
END $$;
CREATE OR REPLACE TRIGGER mp_guard_redemption BEFORE UPDATE ON mp_enrollment
    FOR EACH ROW EXECUTE FUNCTION mp_guard_redemption();
GRANT SELECT,DELETE,UPDATE(attempts,phase,digest,expires_at) ON mp_enrollment TO mp_web;
GRANT SELECT,INSERT ON mp_vault TO mp_web;
GRANT SELECT,INSERT,DELETE,UPDATE(verified,pending_until,counter,name,last_used_at,last_used_ip,last_action)
    ON mp_credential TO mp_web;
GRANT SELECT,INSERT,UPDATE(handle,generation,state) ON mp_account TO mp_admin;
GRANT INSERT ON mp_enrollment TO mp_admin;
GRANT SELECT(account_id),DELETE ON mp_vault,mp_credential TO mp_admin;
GRANT SELECT(account_id,expires_at),DELETE ON mp_enrollment TO mp_admin;
GRANT INSERT,SELECT(id) ON mp_audit TO mp_web,mp_admin,mp_cleanup_worker;
GRANT INSERT ON mp_cleanup TO mp_web,mp_admin;
-- UPDATE on one column permits SELECT FOR UPDATE. Job visibility is limited by service.
GRANT SELECT,DELETE,UPDATE(requested_at) ON mp_cleanup TO mp_web,mp_admin,mp_cleanup_worker;
ALTER TABLE mp_cleanup ENABLE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS web_key_jobs ON mp_cleanup;
DROP POLICY IF EXISTS admin_reset_jobs ON mp_cleanup;
DROP POLICY IF EXISTS worker_jobs ON mp_cleanup;
CREATE POLICY web_key_jobs ON mp_cleanup TO mp_web USING (credential_ref IS NOT NULL);
CREATE POLICY admin_reset_jobs ON mp_cleanup TO mp_admin USING (credential_ref IS NULL);
CREATE POLICY worker_jobs ON mp_cleanup TO mp_cleanup_worker USING (true);
COMMIT;
