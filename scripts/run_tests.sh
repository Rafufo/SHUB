#!/usr/bin/env bash
# CulturaETS test runner (framework-free): runs every tests/*_test.php with PHP.
# A test passes when its PHP process exits 0. Used as the "unit" command in COMMANDS.json.
set -uo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$SCRIPT_DIR/dev_env.sh"

TESTS_DIR="$PKG_ROOT/tests"
[ -d "$TESTS_DIR" ] || { echo "no tests dir"; exit 0; }

fail=0
total=0
for t in "$TESTS_DIR"/*_test.php; do
  [ -e "$t" ] || continue
  total=$((total+1))
  echo "== $(basename "$t") =="
  if ! "$PHP_BIN" "$t"; then
    fail=$((fail+1))
  fi
done

echo "tests: $total file(s), failures=$fail"
[ "$fail" -eq 0 ]
