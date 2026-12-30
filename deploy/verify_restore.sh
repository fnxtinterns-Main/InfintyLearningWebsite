#!/usr/bin/env bash
# ==============================================================================
# Infinity Learning — Isolated Backup Restore Verification (#28)
# Uses a chmod 600 --defaults-extra-file; restores into ${DB_NAME}_restore_test.
# ==============================================================================
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(dirname "$SCRIPT_DIR")"
ENV_FILE="${ENV_FILE:-$ROOT_DIR/shared/.env}"
if [ ! -f "$ENV_FILE" ] && [ -f "$ROOT_DIR/.env" ]; then
    ENV_FILE="$ROOT_DIR/.env"
fi
BACKUP_DIR="${BACKUP_DIR:-/var/backups/infintylearning}"
RESTORE_LOG="$ROOT_DIR/shared/logs/restore_verify.log"
mkdir -p "$(dirname "$RESTORE_LOG")"

if [ ! -f "$ENV_FILE" ]; then
    echo "ERROR: Env file not found" >&2
    exit 1
fi

set -a
# shellcheck disable=SC1090
source <(tr -d '\r' < "$ENV_FILE")
set +a

BACKUP_FILE="${1:-$(ls -1t "$BACKUP_DIR"/${DB_NAME}_*.sql.gz 2>/dev/null | head -n1 || true)}"
if [ -z "$BACKUP_FILE" ] || [ ! -f "$BACKUP_FILE" ]; then
    echo "ERROR: No backup archive found to verify." >&2
    exit 1
fi

TEST_DB="${DB_NAME}_restore_test"
if [ "$TEST_DB" = "$DB_NAME" ]; then
    echo "ERROR: Refusing to restore over production database." >&2
    exit 1
fi

MY_CNF="$(mktemp)"
chmod 600 "$MY_CNF"
notify_discord() {
    local ok="$1" msg="$2"
    php -r 'require_once $argv[1] . "/shared/config/constants.php"; require_once $argv[1] . "/shared/src/autoload.php"; \App\DiscordNotifier::sendBackupAlert($argv[2] === "1", $argv[3], "Restore Verification");' "$ROOT_DIR" "$ok" "$msg" >/dev/null 2>&1 || true
}
cleanup() {
    rc=$?
    mysql --defaults-extra-file="$MY_CNF" -e "DROP DATABASE IF EXISTS \`$TEST_DB\`;" >/dev/null 2>&1 || true
    rm -f "$MY_CNF"
    if [ "$rc" -ne 0 ]; then
        echo "[$(date -u '+%Y-%m-%dT%H:%M:%SZ')] FAILED: $(basename "${BACKUP_FILE:-unknown}")" >> "$RESTORE_LOG"
        notify_discord "0" "Restore verification failed for $(basename "${BACKUP_FILE:-unknown}")"
    fi
}
trap cleanup EXIT

cat > "$MY_CNF" <<EOF
[client]
host=${DB_HOST:-127.0.0.1}
port=${DB_PORT:-3306}
user=${DB_USER}
password=${DB_PASS}
EOF

echo "Testing restore of $BACKUP_FILE into isolated database $TEST_DB..."
mysql --defaults-extra-file="$MY_CNF" -e "DROP DATABASE IF EXISTS \`$TEST_DB\`; CREATE DATABASE \`$TEST_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

gzip -dc "$BACKUP_FILE" | mysql --defaults-extra-file="$MY_CNF" "$TEST_DB"

for tbl in users schools students aiverse_courses payment_transactions; do
    cnt=$(mysql --defaults-extra-file="$MY_CNF" -N -B "$TEST_DB" -e "SELECT COUNT(*) FROM \`$tbl\`;")
    echo "  [OK] $tbl: $cnt rows"
done

echo "[$(date -u '+%Y-%m-%dT%H:%M:%SZ')] PASSED: $BACKUP_FILE" >> "$RESTORE_LOG"
echo "Restore verification PASSED for $BACKUP_FILE"
notify_discord "1" "Isolated restore into ${TEST_DB} verified core tables from $(basename "$BACKUP_FILE")."
