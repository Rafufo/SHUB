#!/usr/bin/env bash
# Public route smoke (S001): landing is public, separate from admin, has the CTAs, no placeholders.
set -uo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$SCRIPT_DIR/dev_env.sh"
fail() { echo "PUBLIC SMOKE FAIL: $1"; exit 1; }

URL="http://127.0.0.1:$GAZIE_HTTP_PORT/modules/culturets/public/landing.php"

# 1) Lint.
bash "$SCRIPT_DIR/lint_php.sh" >/dev/null || fail "php lint"

# 2) Public: 200 (NOT a login redirect).
CODE=$(curl -s -o /dev/null -w "%{http_code}" "$URL")
[ "$CODE" = "200" ] || fail "landing expected 200 (public), got $CODE"

BODY=$(curl -s "$URL")

# 3) CTAs present: register, login, pricing.
echo "$BODY" | grep -q "Registrati" || fail "missing CTA Registrati"
echo "$BODY" | grep -q "Accedi" || fail "missing CTA Accedi"
echo "$BODY" | grep -qi "prezzi" || fail "missing pricing"
# Login CTA must point at the real auth entry, not a dead anchor.
echo "$BODY" | grep -q "root/admin.php" || fail "login CTA not wired to app login"

# 4) No placeholder content.
echo "$BODY" | grep -qi "lorem" && fail "placeholder (lorem) content found"

# 5) No PHP fatal leaked into the HTML.
echo "$BODY" | grep -qiE "Fatal error|Parse error|Uncaught" && fail "PHP error in landing output"

echo "  landing -> HTTP $CODE, CTAs OK, no placeholders"
echo "PUBLIC SMOKE PASS"
