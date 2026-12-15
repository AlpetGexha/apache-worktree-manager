#!/bin/bash
#
# Remove worktree-manager's privileged parts.
#
#     sudo ./uninstall.sh
#     sudo ./uninstall.sh --service-name myproject-worktree-manager
#
# Removes the systemd unit (if install-service.sh created one), the helper,
# the sudoers rule and the managed Apache config, then
# restarts Apache so the worktree ports stop being served. Your git worktrees,
# their files and this directory are left alone.

set -uo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

die() { echo "ERROR: $*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || die "run as root:  sudo $0"

RUN_AS_USER="${SUDO_USER:-$(logname 2>/dev/null || true)}"
eval "$(sudo -u "${RUN_AS_USER:-root}" php "$APP_DIR/bin/dump-config.php" 2>/dev/null)" || true

HELPER="${WM_HELPER_PATH:-/usr/local/bin/worktree-apply}"
SUDOERS="/etc/sudoers.d/worktree-manager"
SERVICE_NAME="worktree-manager"

case "${1:-}" in
    --service-name) SERVICE_NAME="${2:-}" ;;
    --service-name=*) SERVICE_NAME="${1#--service-name=}" ;;
    "") ;;
    *) die "unknown argument: $1" ;;
esac
[[ "$SERVICE_NAME" =~ ^[A-Za-z0-9_.-]+$ ]] || die "invalid unit name: $SERVICE_NAME"
UNIT="/etc/systemd/system/$SERVICE_NAME.service"

echo "This will remove:"
[ -f "$UNIT" ] && echo "  $UNIT (and stop the manager)"
echo "  $HELPER"
echo "  $SUDOERS"
[ -n "${WM_MANAGED_CONF:-}" ] && echo "  ${WM_MANAGED_CONF} (and stop serving those ports)"
echo
read -r -p "Continue? [y/N] " reply
[ "$reply" = "y" ] || [ "$reply" = "Y" ] || { echo "Cancelled."; exit 0; }

if [ -f "$UNIT" ]; then
    systemctl disable --now "$SERVICE_NAME" >/dev/null 2>&1
    rm -f "$UNIT" && systemctl daemon-reload && echo "Removed $UNIT"
fi
[ -f "$HELPER" ] && rm -f "$HELPER" && echo "Removed $HELPER"
[ -f "$SUDOERS" ] && rm -f "$SUDOERS" && echo "Removed $SUDOERS"

if [ -n "${WM_MANAGED_CONF:-}" ] && [ -f "$WM_MANAGED_CONF" ]; then
    printf '# worktree-manager uninstalled. No worktree vhosts.\n' > "$WM_MANAGED_CONF"
    echo "Emptied $WM_MANAGED_CONF"

    if [ -n "${WM_APACHECTL:-}" ] && [ -x "$WM_APACHECTL" ]; then
        if "$WM_APACHECTL" -t >/dev/null 2>&1; then
            "$WM_APACHECTL" -k restart >/dev/null 2>&1 && echo "Restarted Apache"
        else
            echo "WARNING: Apache config test failed; not restarting. Check it by hand."
        fi
    fi
fi

echo
echo "Done. The Include directive in your main config was left in place — it is"
echo "harmless, and removing it by hand is safer than editing it automatically."
echo "This directory, services.json and your worktrees were not touched."
