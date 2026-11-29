#!/usr/bin/env bash
# CulturaETS — backup procedure (DB + organization documents).
# Backs up the CulturaETS/GAzie database and the non-web document storage tree.
# Usage: scripts/backup.sh <out_dir>
# Env: DB_HOST DB_PORT DB_NAME DB_USER DB_PASS  (defaults: 127.0.0.1 3308 gazie root "")
#      CT_STORAGE_DIR (defaults: <package>/storage)
set -euo pipefail
OUT="${1:-backups/$(date +%Y%m%d_%H%M%S)}"
DB_HOST="${DB_HOST:-127.0.0.1}"; DB_PORT="${DB_PORT:-3308}"
DB_NAME="${DB_NAME:-gazie}"; DB_USER="${DB_USER:-root}"; DB_PASS="${DB_PASS:-}"
HERE="$(cd "$(dirname "$0")/.." && pwd)"
STORAGE="${CT_STORAGE_DIR:-$HERE/storage}"
mkdir -p "$OUT"
echo "[backup] DB -> $OUT/db.sql"
mysqldump -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" ${DB_PASS:+-p"$DB_PASS"} \
  --single-transaction --routines --triggers "$DB_NAME" > "$OUT/db.sql"
if [ -d "$STORAGE" ]; then
  echo "[backup] documents -> $OUT/storage.tar.gz"
  tar -czf "$OUT/storage.tar.gz" -C "$(dirname "$STORAGE")" "$(basename "$STORAGE")"
fi
echo "[backup] done: $OUT"
