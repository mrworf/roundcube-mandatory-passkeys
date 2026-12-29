-- SPDX-License-Identifier: GPL-3.0-or-later
DO $$
DECLARE
    r text;
BEGIN
    FOREACH r IN ARRAY ARRAY['mp_web','mp_admin','mp_cleanup_worker'] LOOP
        IF has_table_privilege(r,'mp_audit','UPDATE,DELETE,TRUNCATE')
            OR has_schema_privilege(r,'public','CREATE')
            OR NOT has_table_privilege(r,'mp_audit','INSERT')
            OR EXISTS (SELECT FROM pg_roles WHERE rolname=r AND
                (rolsuper OR rolcreaterole OR rolcreatedb OR rolbypassrls OR rolreplication)) THEN
            RAISE EXCEPTION 'Unexpected privileges for %',r;
        END IF;
    END LOOP;
    IF has_table_privilege('mp_web','mp_enrollment','INSERT')
        OR has_table_privilege('mp_web','mp_account','INSERT,DELETE')
        OR has_column_privilege('mp_web','mp_account','generation','UPDATE')
        OR has_column_privilege('mp_admin','mp_vault','ciphertext','SELECT')
        OR has_table_privilege('mp_admin','users','SELECT')
        OR has_table_privilege('mp_cleanup_worker','mp_cleanup','INSERT')
        OR has_any_column_privilege('mp_cleanup_worker','mp_vault','SELECT')
        OR has_any_column_privilege('mp_cleanup_worker','mp_credential','SELECT')
        OR has_any_column_privilege('mp_cleanup_worker','mp_enrollment','SELECT')
        OR has_table_privilege('mp_cleanup_worker','users','SELECT') THEN
        RAISE EXCEPTION 'Runtime permissions cross role boundaries';
    END IF;
END $$;
