#!/usr/bin/env bash
# PHP lint for CulturaETS-authored code (not the upstream GAzie tree).
# Lints every *.php under the configured roots with `php -l`.
# Extend CULTURETS_LINT_PATHS as CulturaETS modules/src are added by later tasks.
set -uo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$SCRIPT_DIR/dev_env.sh"

# Space-separated list of files/dirs owned by CulturaETS.
DEFAULT_PATHS="$GAZIE_DIR/config/config/gconfig.myconf.php $GAZIE_DIR/modules/culturets $PKG_ROOT/src"
PATHS="${CULTURETS_LINT_PATHS:-$DEFAULT_PATHS}"

rc=0
count=0
for p in $PATHS; do
  [ -e "$p" ] || continue
  if [ -f "$p" ]; then files="$p"; else files="$(find "$p" -name '*.php' 2>/dev/null)"; fi
  for f in $files; do
    count=$((count+1))
    out="$("$PHP_BIN" -l "$f" 2>&1)"
    if ! echo "$out" | grep -q "No syntax errors"; then
      echo "LINT FAIL: $f"; echo "$out"; rc=1
    fi
  done
done

echo "php-lint: $count file(s) checked, exit=$rc"
exit $rc
