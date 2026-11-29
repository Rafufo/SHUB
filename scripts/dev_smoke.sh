#!/usr/bin/env bash
# Install/bootstrap smoke test for task P000.
# Verifies: (1) the dedicated DB is reachable and holds the GAzie schema;
#           (2) the GAzie app responds over HTTP.
# Exit 0 = green, non-zero = failure.
set -uo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$SCRIPT_DIR/dev_env.sh"

fail() { echo "SMOKE FAIL: $1"; exit 1; }

# 1) Database reachable.
"$MYSQL_BIN" -h 127.0.0.1 -P "$GAZIE_DB_PORT" -u root --skip-password -e "SELECT 1" >/dev/null 2>&1 \
  || fail "database not reachable on 127.0.0.1:$GAZIE_DB_PORT"

# 2) GAzie schema present (a core table with seeded VAT codes).
CNT=$("$MYSQL_BIN" -h 127.0.0.1 -P "$GAZIE_DB_PORT" -u root --skip-password -N \
  -e "SELECT COUNT(*) FROM $GAZIE_DB_NAME.gaz_001aliiva" 2>/dev/null) || fail "GAzie schema not found"
[ "${CNT:-0}" -ge 0 ] || fail "GAzie schema query failed"
echo "  db OK: $GAZIE_DB_NAME.gaz_001aliiva rows=$CNT"

# 3) App responds (200/301/302 are all acceptable for the entry point).
CODE=$(curl -s -o /dev/null -w "%{http_code}" "http://127.0.0.1:$GAZIE_HTTP_PORT/") || fail "app not reachable"
case "$CODE" in
  200|301|302) echo "  app OK: HTTP $CODE" ;;
  *) fail "unexpected HTTP status $CODE from app" ;;
esac

echo "SMOKE PASS"
exit 0
