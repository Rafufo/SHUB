#!/usr/bin/env bash
set -u
INPUT="$(cat)"
# Do not create a Stop-hook recursion loop.
if command -v jq >/dev/null 2>&1; then
  ACTIVE="$(printf '%s' "$INPUT" | jq -r '.stop_hook_active // false' 2>/dev/null || echo false)"
  if [ "$ACTIVE" = "true" ]; then
    exit 0
  fi
fi

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
NEXT="$(python3 "$ROOT/scripts/taskctl.py" next 2>/dev/null || true)"
if [ "$NEXT" = "ALL_DONE" ]; then
  exit 0
fi

ID="$(printf '%s' "$NEXT" | python3 -c 'import sys,json; 
try: print(json.load(sys.stdin).get("id","next task"))
except Exception: print("next task")' 2>/dev/null || echo "next task")"

echo "CulturaETS task queue is not complete. Continue autonomously with ${ID}: run taskctl next, implement, test, mark done, and proceed. Do not stop voluntarily." >&2
exit 2
