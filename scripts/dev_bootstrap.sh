#!/usr/bin/env bash
# Reproducible dev bootstrap: start a dedicated MySQL, import the pinned GAzie 9.13
# schema, and serve the GAzie app. Idempotent: safe to re-run.
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$SCRIPT_DIR/dev_env.sh"

echo "[bootstrap] PKG_ROOT=$PKG_ROOT"

# 1) Initialize a dedicated MySQL datadir once (root, no password: dev only).
if [ ! -d "$MYSQL_DATADIR/mysql" ]; then
  echo "[bootstrap] initializing MySQL datadir at $MYSQL_DATADIR"
  rm -rf "$MYSQL_DATADIR"; mkdir -p "$MYSQL_DATADIR"
  "$MYSQLD_BIN" --initialize-insecure --datadir="$MYSQL_DATADIR" --console
fi

# 2) Start MySQL if not already listening on the dev port.
if ! "$MYSQL_BIN" -h 127.0.0.1 -P "$GAZIE_DB_PORT" -u root --skip-password -e "SELECT 1" >/dev/null 2>&1; then
  echo "[bootstrap] starting mysqld on port $GAZIE_DB_PORT"
  "$MYSQLD_BIN" --datadir="$MYSQL_DATADIR" --port="$GAZIE_DB_PORT" --mysqlx=0 --console \
    > "$DEV_DIR/mysqld.log" 2>&1 &
  for i in $(seq 1 60); do
    "$MYSQL_BIN" -h 127.0.0.1 -P "$GAZIE_DB_PORT" -u root --skip-password -e "SELECT 1" >/dev/null 2>&1 && break
    sleep 1
  done
fi

# 3) Import GAzie 9.13 schema once (the SQL creates the DB and its tables).
if ! "$MYSQL_BIN" -h 127.0.0.1 -P "$GAZIE_DB_PORT" -u root --skip-password \
      -e "SELECT 1 FROM $GAZIE_DB_NAME.gaz_001aliiva LIMIT 1" >/dev/null 2>&1; then
  echo "[bootstrap] importing GAzie 9.13 schema"
  "$MYSQL_BIN" -h 127.0.0.1 -P "$GAZIE_DB_PORT" -u root --skip-password \
    < "$GAZIE_DIR/setup/install/install_9.13.sql"
fi

# 4) Ensure GAzie data dirs are writable.
mkdir -p "$GAZIE_DIR/data/files/tmp"

# 5) Serve the GAzie app.
if ! curl -s -o /dev/null "http://127.0.0.1:$GAZIE_HTTP_PORT/"; then
  echo "[bootstrap] starting PHP server on port $GAZIE_HTTP_PORT"
  # GAzie's connectToDB() ignores the configured Port and uses PHP's default MySQL port,
  # so the dev DB port must be supplied to mysqli here (dev DB runs on $GAZIE_DB_PORT).
  "$PHP_BIN" -d display_errors=0 -d output_buffering=4096 -d error_reporting=22517 \
    -d mysqli.default_port="$GAZIE_DB_PORT" -d mysqli.default_host=127.0.0.1 \
    -S 127.0.0.1:"$GAZIE_HTTP_PORT" -t "$GAZIE_DIR" \
    > "$DEV_DIR/php.log" 2>&1 &
  sleep 2
fi

echo "[bootstrap] ready: app http://127.0.0.1:$GAZIE_HTTP_PORT  db 127.0.0.1:$GAZIE_DB_PORT/$GAZIE_DB_NAME"
