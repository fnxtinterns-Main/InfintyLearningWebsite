#!/usr/bin/env bash
# ==============================================================================
# Infinity Learning — Atomic Release Switch & Rollback Script (#22)
# Usage:
#   ./deploy/deploy_atomic.sh          # Deploy current git main with health check
#   ./deploy/deploy_atomic.sh rollback # Roll back to previous release if present
# ==============================================================================
set -euo pipefail

BASE_DIR="/var/www/infintylearning"
RELEASES_DIR="$BASE_DIR/releases"
CURRENT_LINK="$BASE_DIR/current"
HEALTH_URL="${HEALTH_URL:-https://infintylearning.net/health}"
LOG_FILE="$BASE_DIR/shared/logs/deploy.log"

mkdir -p "$RELEASES_DIR" "$(dirname "$LOG_FILE")"
log() { echo "[$(date -u '+%Y-%m-%dT%H:%M:%SZ')] $*" | tee -a "$LOG_FILE"; }

if [ "${1:-}" = "rollback" ]; then
    CURR="$(readlink -f "$CURRENT_LINK" 2>/dev/null || true)"
    PREV=""
    for cand in $(ls -1dt "$RELEASES_DIR"/* 2>/dev/null); do
        if [ "$(readlink -f "$cand")" != "$CURR" ]; then
            PREV="$cand"
            break
        fi
    done
    if [ -z "$PREV" ]; then
        log "ERROR: No previous release found to roll back to."
        exit 1
    fi
    ln -sfn "$PREV" "$CURRENT_LINK"
    sudo systemctl reload php-fpm nginx || true
    log "Rolled back current -> $PREV"
    exit 0
fi

STAMP="$(date -u '+%Y%m%d_%H%M%S')"
REL="$RELEASES_DIR/$STAMP"
mkdir -p "$REL"

for d in shared aiverse quizwiz bpsc chess futurenxt infinity public_html; do
    rsync -a --exclude='.env' --exclude='logs/' --exclude='vendor/' --exclude='storage/' --exclude='uploads/' "$d/" "$REL/$d/"
done

ln -sfn "$BASE_DIR/shared/vendor" "$REL/shared/vendor"
ln -sfn "$BASE_DIR/shared/storage" "$REL/shared/storage"
ln -sfn "$BASE_DIR/shared/logs" "$REL/shared/logs"
ln -sfn "$BASE_DIR/public_html/uploads" "$REL/public_html/uploads"

PREV_LINK="$(readlink -f "$CURRENT_LINK" 2>/dev/null || true)"
ln -sfn "$REL" "$CURRENT_LINK"

if ! curl -fsS --max-time 5 "$HEALTH_URL" >/dev/null; then
    log "ERROR: Health check failed at $HEALTH_URL — rolling back!"
    if [ -n "$PREV_LINK" ]; then
        ln -sfn "$PREV_LINK" "$CURRENT_LINK"
    fi
    php -r 'require_once $argv[1] . "/shared/config/constants.php"; require_once $argv[1] . "/shared/src/autoload.php"; \App\DiscordNotifier::sendDeploymentAlert(false, "Deployment rolled back", "Health check failed; reverted to previous release.", true);' "${PREV_LINK:-$BASE_DIR}" >/dev/null 2>&1 || true
    exit 1
fi

# Keep last 5 releases
ls -1dt "$RELEASES_DIR"/* 2>/dev/null | tail -n +6 | xargs -r rm -rf
log "Atomic deploy succeeded: $REL"
php -r 'require_once $argv[1] . "/shared/config/constants.php"; require_once $argv[1] . "/shared/src/autoload.php"; \App\DiscordNotifier::sendDeploymentAlert(true, "Deployment succeeded", "Release " . basename($argv[1]) . " passed health check.", false);' "$REL" >/dev/null 2>&1 || true
