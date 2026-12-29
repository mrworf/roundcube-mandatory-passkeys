#!/bin/sh
# Use an isolated database and a read-only tag from the independent upstream checkout.
set -eu
cd "$(dirname "$0")"
upstream=${ROUNDCUBE_DIR:-../../roundcubemail}
export COMPOSE_FILE=compose.yaml
git -C "$upstream" diff --exit-code 1.7.6 1.7.7 -- SQL/postgres.initial.sql SQL/postgres
trap 'docker compose down -v' EXIT
docker compose up -d --wait store cache
sql() {
    docker compose exec -T store psql -q -U postgres -v ON_ERROR_STOP=1
}
git -C "$upstream" show 1.7.6:SQL/postgres.initial.sql | sql
sql <<'SQL'
INSERT INTO users(username,mail_host,preferences)
VALUES ('profile@example.org','imap.example.org','a:1:{s:4:"skin";s:7:"elastic";}');
SQL
sql < ../schema.sql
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
