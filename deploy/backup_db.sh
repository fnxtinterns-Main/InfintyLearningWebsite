#!/usr/bin/env bash
# ==============================================================================
# Infinity Learning — Automated Daily MySQL Backup Script (#27)
# Uses a chmod 600 --defaults-extra-file (never passes credentials in argv/env).
# Usage (cron daily at 02:30):
#   30 2 * * * /var/www/infintylearning/deploy/backup_db.sh
# ==============================================================================
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(dirname "$SCRIPT_DIR")"
ENV_FILE="${ENV_FILE:-$ROOT_DIR/shared/.env}"
if [ ! -f "$ENV_FILE" ] && [ -f "$ROOT_DIR/.env" ]; then
    ENV_FILE="$ROOT_DIR/.env"
fi
LOG_FILE="$ROOT_DIR/shared/logs/backup.log"
mkdir -p "$(dirname "$LOG_FILE")"

log() { echo "[$(date -u '+%Y-%m-%dT%H:%M:%SZ')] $*" | tee -a "$LOG_FILE"; }
notify_discord() {
    local ok="$1" msg="$2"
    php -r 'require_once $argv[1] . "/shared/config/constants.php"; require_once $argv[1] . "/shared/src/autoload.php"; \App\DiscordNotifier::sendBackupAlert($argv[2] === "1", $argv[3], "Daily Backup");' "$ROOT_DIR" "$ok" "$msg" >/dev/null 2>&1 || true
}

if [ ! -f "$ENV_FILE" ]; then
    log "ERROR: Env file not found"
    exit 1
fi

set -a
# shellcheck disable=SC1090
source <(tr -d '\r' < "$ENV_FILE")
set +a

BACKUP_DIR="${BACKUP_DIR:-/var/backups/infintylearning}"
RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"
mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

MY_CNF="$(mktemp)"
chmod 600 "$MY_CNF"
trap 'rm -f "$MY_CNF"' EXIT
cat > "$MY_CNF" <<EOF
[client]
host=${DB_HOST:-127.0.0.1}
port=${DB_PORT:-3306}
user=${DB_USER}
password=${DB_PASS}
EOF

STAMP="$(date -u '+%Y%m%d_%H%M%S')"
OUT_FILE="$BACKUP_DIR/${DB_NAME}_${STAMP}.sql.gz"

log "Starting backup for database '${DB_NAME}'"
if ! mysqldump --defaults-extra-file="$MY_CNF" --single-transaction --quick --routines --triggers "$DB_NAME" | gzip -9 > "$OUT_FILE"; then
    rm -f "$OUT_FILE"
    log "ERROR: mysqldump failed"
    notify_discord "0" "mysqldump failed for database ${DB_NAME}"
    exit 1
fi

chmod 600 "$OUT_FILE"
SIZE="$(wc -c < "$OUT_FILE")"
if [ "$SIZE" -lt 256 ] || ! gzip -t "$OUT_FILE" 2>/dev/null; then
    rm -f "$OUT_FILE"
    log "ERROR: Backup archive failed integrity check ($SIZE bytes)"
    notify_discord "0" "Backup archive failed integrity check (${SIZE} bytes)"
    exit 1
fi
log "Backup created: $OUT_FILE ($SIZE bytes)"

# Prune backups older than retention window (never deletes the newest backup)
NEWEST="$(ls -1t "$BACKUP_DIR"/${DB_NAME}_*.sql.gz 2>/dev/null | head -n1 || true)"
while IFS= read -r old; do
    [ -z "$old" ] && continue
    [ "$old" = "$NEWEST" ] && continue
    rm -f "$old"
done < <(find "$BACKUP_DIR" -type f -name "${DB_NAME}_*.sql.gz" -mtime +"$RETENTION_DAYS")

# Optional off-server sync when BACKUP_REMOTE_DEST is configured in .env
if [ -n "${BACKUP_REMOTE_DEST:-}" ]; then
    if command -v rsync >/dev/null 2>&1; then
        rsync -az "$OUT_FILE" "$BACKUP_REMOTE_DEST"
        log "Synced backup to configured remote destination"
    else
        log "WARNING: BACKUP_REMOTE_DEST set but rsync is not installed"
    fi
fi

log "Backup completed successfully"
notify_discord "1" "Archive $(basename "$OUT_FILE") (${SIZE} bytes) created and verified."
