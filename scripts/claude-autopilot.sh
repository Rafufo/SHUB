#!/usr/bin/env bash
# Optional wrapper for Claude Code CLI.
# It cannot change Anthropic quota/reset policy. It simply persists a session
# and retries when CLI output looks like a quota/rate-limit interruption.
set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

RETRY_SECONDS="${CLAUDE_RETRY_SECONDS:-900}"
SESSION_FILE="$ROOT/STATE/CLAUDE_SESSION_ID"
OUT_FILE="$ROOT/STATE/CLAUDE_LAST_OUTPUT.json"
ERR_FILE="$ROOT/STATE/AUTOPILOT_ERROR.log"
START_PROMPT="$(cat "$ROOT/PROMPTS/START.md")"
RESUME_PROMPT="$(cat "$ROOT/PROMPTS/RESUME.md")"

pending() {
  [ "$(python3 scripts/taskctl.py next 2>/dev/null)" != "ALL_DONE" ]
}

quota_like() {
  grep -Eiq 'rate.?limit|usage.?limit|quota|credit|too many requests|limit reached|capacity' "$1"
}

while pending; do
  if [ -f "$SESSION_FILE" ] && [ -s "$SESSION_FILE" ]; then
    SID="$(cat "$SESSION_FILE")"
    TMP="$(mktemp)"
    claude -p "$RESUME_PROMPT" --resume "$SID" --output-format json --permission-mode auto >"$TMP" 2>&1
    CODE=$?
  else
    TMP="$(mktemp)"
    claude -p "$START_PROMPT" --output-format json --permission-mode auto >"$TMP" 2>&1
    CODE=$?
  fi

  cp "$TMP" "$OUT_FILE"

  # Capture session_id whenever valid JSON is returned.
  if command -v jq >/dev/null 2>&1 && jq -e '.session_id' "$TMP" >/dev/null 2>&1; then
    jq -r '.session_id' "$TMP" > "$SESSION_FILE"
  fi

  if [ "$CODE" -eq 0 ]; then
    rm -f "$TMP"
    # The Stop hook normally keeps work moving inside one invocation.
    # If the invocation returned while work remains, immediately resume.
    continue
  fi

  if quota_like "$TMP"; then
    {
      echo "$(date -Is) quota/rate-limit-like interruption; retry in ${RETRY_SECONDS}s"
      tail -n 20 "$TMP"
    } >> "$ERR_FILE"
    rm -f "$TMP"
    sleep "$RETRY_SECONDS"
    continue
  fi

  {
    echo "$(date -Is) non-quota Claude CLI failure; autopilot stopped"
    cat "$TMP"
  } >> "$ERR_FILE"
  rm -f "$TMP"
  exit "$CODE"
done

echo "CulturaETS task queue complete."
