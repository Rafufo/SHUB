#!/usr/bin/env bash
# CulturaETS — restore procedure (DB + organization documents).
# Usage: scripts/restore.sh <backup_dir>
# Env: same as backup.sh. WARNING: overwrites the target database and storage tree.
set -euo pipefail
IN="${1:?usage: restore.sh <backup_dir>}"
DB_HOST="${DB_HOST:-127.0.0.1}"; DB_PORT="${DB_PORT:-3308}"
DB_NAME="${DB_NAME:-gazie}"; DB_USER="${DB_USER:-root}"; DB_PASS="${DB_PASS:-}"
HERE="$(cd "$(dirname "$0")/.." && pwd)"
STORAGE="${CT_STORAGE_DIR:-$HERE/storage}"
echo "[restore] DB <- $IN/db.sql"
mysql -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" ${DB_PASS:+-p"$DB_PASS"} "$DB_NAME" < "$IN/db.sql"
if [ -f "$IN/storage.tar.gz" ]; then
  echo "[restore] documents <- $IN/storage.tar.gz"
  tar -xzf "$IN/storage.tar.gz" -C "$(dirname "$STORAGE")"
fi
echo "[restore] done"
