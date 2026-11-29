#!/usr/bin/env bash
# CulturaETS dev environment (local, reproducible, no Docker required).
# Tool paths are overridable via env vars; defaults match the reference dev machine.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
export PKG_ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
export GAZIE_DIR="$PKG_ROOT/vendor/gazie"
export DEV_DIR="$PKG_ROOT/.dev"
export MYSQL_DATADIR="$DEV_DIR/mysqldata"

# Ports (dedicated, to avoid clashing with any system service).
export GAZIE_DB_PORT="${GAZIE_DB_PORT:-3306}"
export GAZIE_HTTP_PORT="${GAZIE_HTTP_PORT:-8092}"
export GAZIE_DB_NAME="${GAZIE_DB_NAME:-gazie}"

# Tools (override on other machines / CI).
php_default=php
if [ -x "$HOME/php-8.4/php.exe" ]; then
  php_default="$HOME/php-8.4/php.exe"
fi
export PHP_BIN="${GAZIE_PHP:-$php_default}"
export MYSQLD_BIN="${GAZIE_MYSQLD:-/c/Program Files/MySQL/MySQL Server 8.4/bin/mysqld.exe}"
export MYSQL_BIN="${GAZIE_MYSQL:-/c/Program Files/MySQL/MySQL Server 8.4/bin/mysql.exe}"

mkdir -p "$DEV_DIR"

mysql_cli() { "$MYSQL_BIN" -h 127.0.0.1 -P "$GAZIE_DB_PORT" -u root --skip-password "$@"; }
export -f mysql_cli
