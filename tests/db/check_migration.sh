#!/usr/bin/env bash
# Checks sql/migrations/001_atelier.sql: an Assignment 2 database (schema + seed data from the
# branch assignment-2), migrated twice, must end with exactly the schema of sql/schema.sql,
# and keep its data.
# Needs a scratch database whose name ends in _migration_check (it is wiped):
#   createdb backroom_migration_check
#   MIGRATION_CHECK_URL=postgresql://localhost:5432/backroom_migration_check bash tests/db/check_migration.sh
set -euo pipefail
url="${MIGRATION_CHECK_URL:?set MIGRATION_CHECK_URL}"
case "${url%%\?*}" in *_migration_check) ;; *) echo "Refused: the database name must end in _migration_check."; exit 1;; esac
cd "$(dirname "$0")/../.."
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
wipe() { psql "$url" -q -v ON_ERROR_STOP=1 -c 'DROP SCHEMA public CASCADE; CREATE SCHEMA public;' 2>/dev/null; }
dump() { pg_dump --schema-only --no-owner --no-privileges "$url" | grep -v '^--' | grep -v '^\\\(restrict\|unrestrict\)' | sed '/^$/d' > "$1"; }

git show assignment-2:sql/schema.sql > "$tmp/a2_schema.sql"
git show assignment-2:sql/seed.sql > "$tmp/a2_seed.sql"

wipe
psql "$url" -q -v ON_ERROR_STOP=1 -f "$tmp/a2_schema.sql" -f "$tmp/a2_seed.sql" > /dev/null
before="$(psql "$url" -tA -c 'SELECT count(*) FROM items')"
psql "$url" -q -v ON_ERROR_STOP=1 -f sql/migrations/001_atelier.sql > /dev/null
psql "$url" -q -v ON_ERROR_STOP=1 -f sql/migrations/001_atelier.sql > /dev/null      # a second time
after="$(psql "$url" -tA -c 'SELECT count(*) FROM items')"
dump "$tmp/migrated.sql"

wipe
psql "$url" -q -v ON_ERROR_STOP=1 -f sql/schema.sql > /dev/null
dump "$tmp/fresh.sql"
wipe

[ "$before" = "$after" ] || { echo "FAIL: items before $before, after $after"; exit 1; }
if diff -u "$tmp/fresh.sql" "$tmp/migrated.sql"; then
    echo "PASS: the migrated Assignment 2 database ($after items kept) has exactly the schema of sql/schema.sql."
else
    echo "FAIL: the schemas differ (above: - fresh, + migrated)."; exit 1
fi
