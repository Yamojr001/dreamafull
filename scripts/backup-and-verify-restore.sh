#!/usr/bin/env bash
# Dreama Phase 8 — Database Backup & Restore Verification Script
# Dumps MariaDB/MySQL (tables, views, triggers), restores into a temporary verification DB,
# verifies live rules, RBAC roles, de-identified views, and audit_logs immutability trigger,
# then cleans up the temporary database.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
API_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
ENV_FILE="${API_DIR}/.env"

read_env() {
  local key="$1"
  local fallback="${2:-}"
  if [[ -f "$ENV_FILE" ]]; then
    local val
    val="$(grep -E "^${key}=" "$ENV_FILE" | tail -n 1 | cut -d'=' -f2- | tr -d '"' | tr -d "'" || true)"
    if [[ -n "$val" ]]; then
      echo "$val"
      return
    fi
  fi
  echo "$fallback"
}

MYSQL_BIN="${MYSQL_BIN:-$(command -v mysql || echo /Applications/XAMPP/xamppfiles/bin/mysql)}"
MYSQLDUMP_BIN="${MYSQLDUMP_BIN:-$(command -v mysqldump || echo /Applications/XAMPP/xamppfiles/bin/mysqldump)}"

DB_HOST="${DB_HOST:-$(read_env DB_HOST 127.0.0.1)}"
DB_PORT="${DB_PORT:-$(read_env DB_PORT 3306)}"
DB_DATABASE="${DB_DATABASE:-$(read_env DB_DATABASE dreama)}"
DB_USERNAME="${DB_USERNAME:-$(read_env DB_USERNAME root)}"
DB_PASSWORD="${DB_PASSWORD:-$(read_env DB_PASSWORD '')}"

VERIFY_DB="${DB_DATABASE}_restore_verify"
BACKUP_DIR="${API_DIR}/storage/backups"
mkdir -p "$BACKUP_DIR"
STAMP="$(date -u +%Y%m%d_%H%M%S)"
BACKUP_FILE="${BACKUP_DIR}/${DB_DATABASE}_${STAMP}.sql.gz"

MYSQL_ARGS=(-h "$DB_HOST" -P "$DB_PORT" -u "$DB_USERNAME")
if [[ -n "$DB_PASSWORD" ]]; then
  MYSQL_ARGS+=("-p${DB_PASSWORD}")
fi

cleanup() {
  "$MYSQL_BIN" "${MYSQL_ARGS[@]}" -e "DROP DATABASE IF EXISTS \`${VERIFY_DB}\`;" >/dev/null 2>&1 || true
  if [[ "${1:-}" != "--keep-backup" ]]; then
    rm -f "$BACKUP_FILE"
  fi
}
trap 'cleanup "${1:-}"' EXIT

echo "[1/4] Dumping ${DB_DATABASE} (tables, views, triggers) -> ${BACKUP_FILE}"
"$MYSQLDUMP_BIN" "${MYSQL_ARGS[@]}" \
  --single-transaction \
  --triggers \
  "$DB_DATABASE" | gzip -c > "$BACKUP_FILE"

if [[ ! -s "$BACKUP_FILE" ]]; then
  echo "FAIL: Backup archive is empty." >&2
  exit 1
fi
echo "PASS: Backup archive created ($(wc -c < "$BACKUP_FILE" | tr -d ' ') bytes compressed)."

echo "[2/4] Restoring backup into temporary verification DB: ${VERIFY_DB}"
"$MYSQL_BIN" "${MYSQL_ARGS[@]}" -e "DROP DATABASE IF EXISTS \`${VERIFY_DB}\`; CREATE DATABASE \`${VERIFY_DB}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
gunzip -c "$BACKUP_FILE" | "$MYSQL_BIN" "${MYSQL_ARGS[@]}" "$VERIFY_DB"
echo "PASS: Backup restored cleanly with zero SQL errors."

echo "[3/4] Verifying restored tables, views, and seed integrity"
LIVE_RULE="$("$MYSQL_BIN" "${MYSQL_ARGS[@]}" -N -B "$VERIFY_DB" -e "SELECT version FROM rule_versions WHERE status='live' LIMIT 1;")"
ROLE_COUNT="$("$MYSQL_BIN" "${MYSQL_ARGS[@]}" -N -B "$VERIFY_DB" -e "SELECT COUNT(*) FROM roles;")"
VIEW_COLS="$("$MYSQL_BIN" "${MYSQL_ARGS[@]}" -N -B "$VERIFY_DB" -e "SHOW COLUMNS FROM v_analyst_screenings;")"

if [[ "$LIVE_RULE" != "drid-2.0.0" ]]; then
  echo "FAIL: Expected live rule drid-2.0.0 in restored DB, got '${LIVE_RULE}'." >&2
  exit 1
fi
if [[ "$ROLE_COUNT" -lt 4 ]]; then
  echo "FAIL: Expected >=4 RBAC roles in restored DB, got '${ROLE_COUNT}'." >&2
  exit 1
fi
if echo "$VIEW_COLS" | grep -qiE "^(email|phone|name|user_id)\b"; then
  echo "FAIL: De-identified view v_analyst_screenings leaked PII column!" >&2
  exit 1
fi
echo "PASS: Live rule (${LIVE_RULE}), ${ROLE_COUNT} RBAC roles, and de-identified view verified."

echo "[4/4] Verifying restored audit_logs append-only immutability trigger"
"$MYSQL_BIN" "${MYSQL_ARGS[@]}" "$VERIFY_DB" -e "INSERT INTO audit_logs (role, action, target, created_at) VALUES ('system', 'backup.verify', 'restore', NOW());"
if "$MYSQL_BIN" "${MYSQL_ARGS[@]}" "$VERIFY_DB" -e "DELETE FROM audit_logs WHERE action='backup.verify';" >/dev/null 2>&1; then
  echo "FAIL: audit_logs DELETE succeeded — trigger was NOT restored!" >&2
  exit 1
fi
echo "PASS: Restored audit_logs BEFORE DELETE trigger actively blocked deletion."

echo ""
echo "SUCCESS: MariaDB backup and restore verification passed end-to-end."
