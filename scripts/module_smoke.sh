#!/usr/bin/env bash
# Module smoke (P003): the CulturaETS module loads, is admin-guarded, and does not break GAzie.
set -uo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$SCRIPT_DIR/dev_env.sh"
fail() { echo "MODULE SMOKE FAIL: $1"; exit 1; }

# 1) Lint CulturaETS code (includes the new module).
bash "$SCRIPT_DIR/lint_php.sh" >/dev/null || fail "php lint"

# 2) Health page is admin-guarded: anonymous request must redirect to login (302), not 200/500.
CODE=$(curl -s -o /dev/null -w "%{http_code}" "http://127.0.0.1:$GAZIE_HTTP_PORT/modules/culturets/health.php")
[ "$CODE" = "302" ] || fail "health.php anon expected 302 (login redirect), got $CODE"
LOC=$(curl -s -D - -o /dev/null "http://127.0.0.1:$GAZIE_HTTP_PORT/modules/culturets/health.php" | grep -i '^location' | tr -d '\r')
echo "  health anon -> HTTP $CODE ($LOC)"

# 3) GAzie itself still boots (module did not break the app).
GCODE=$(curl -s -o /dev/null -w "%{http_code}" "http://127.0.0.1:$GAZIE_HTTP_PORT/")
[ "$GCODE" = "302" ] || fail "GAzie index expected 302, got $GCODE (app broken?)"
echo "  gazie index -> HTTP $GCODE"

echo "MODULE SMOKE PASS"
