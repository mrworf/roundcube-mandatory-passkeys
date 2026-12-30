#!/bin/sh
# SPDX-License-Identifier: GPL-3.0-or-later
# Use an isolated database and a read-only tag from the independent upstream checkout.
set -eu
cd "$(dirname "$0")"
upstream=${ROUNDCUBE_DIR:-../../roundcubemail}
export COMPOSE_FILE=compose.yaml
git -C "$upstream" diff --exit-code 1.7.6 1.7.7 -- SQL/postgres.initial.sql SQL/postgres
mkdir -p unit
python3 -ISB stage.py unit
trap 'docker compose down -v' EXIT
docker compose up -d --wait store cache
database=mp_v1
docker compose exec -T store createdb -U postgres "$database"
sql() {
    docker compose exec -T store psql -q -U postgres -d "$database" -v ON_ERROR_STOP=1
}
git -C "$upstream" show 1.7.6:SQL/postgres.initial.sql | sql
sql <<'SQL'
INSERT INTO users(username,mail_host,preferences)
VALUES ('profile@example.org','imap.example.org','a:1:{s:4:"skin";s:7:"elastic";}');
SQL
sql < fixtures/schema-v1.sql
sql <<'SQL'
INSERT INTO mp_account(backend,mailbox,state)
    VALUES ('ssl://imap.example.org:993','existing@example.org','active');
INSERT INTO mp_credential(credential_id,account_id,generation,public_key,wrapped_key,name,verified)
    VALUES ('fixture-id',1,1,'fixture-public','existing-wrap','Original',true);
INSERT INTO mp_vault VALUES (1,1,'existing-cipher');
INSERT INTO mp_audit(actor,account_id,generation,event) VALUES ('fixture',1,1,'login');
INSERT INTO mp_cleanup(account_id,generation) VALUES (1,0);
SQL
# Rehearse against a restored copy, leaving the synthetic v1 database untouched.
database=postgres
docker compose exec -T store pg_dump -U postgres -d mp_v1 | sql
sql < ../migrations/002.sql
sql < ../deploy/roles.sql
sql < permissions.sql
echo 'PASS runtime role boundaries and append-only audit grants'
sql <<'SQL'
DO $$
BEGIN
    IF NOT EXISTS (SELECT FROM mp_account JOIN mp_credential k ON k.account_id=mp_account.id
          JOIN mp_vault v ON v.account_id=k.account_id WHERE state='active' AND verified AND name='Original'
          AND public_key='fixture-public' AND wrapped_key='existing-wrap' AND ciphertext='existing-cipher')
        OR NOT EXISTS (SELECT FROM mp_cleanup WHERE generation=0 AND operation_id IS NOT NULL AND credential_ref IS NULL)
        OR NOT EXISTS (SELECT FROM mp_audit WHERE event='login' AND actor='fixture') THEN
        RAISE EXCEPTION 'Lost pre-migration records';
    END IF;
END $$;
SQL
echo 'PASS v1 upgrade preserves existing credentials, vault, audit history and queued resets'
docker compose run --rm -T --no-deps suite bin/passkeys.php enroll profile@example.org >/dev/null
docker compose run --rm -T --no-deps suite bin/passkeys.php enroll profile@example.org >/dev/null
sql <<'SQL'
DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM users WHERE user_id=1 AND username='profile@example.org'
      AND preferences='a:1:{s:4:"skin";s:7:"elastic";}')
      OR NOT EXISTS (SELECT 1 FROM mp_account WHERE generation=2) THEN
      RAISE EXCEPTION 'profile migration failed';
  END IF;
END $$;
SQL
echo 'PASS unchanged upstream 1.7.6 → 1.7.7 PostgreSQL schema and preserved user preferences'
