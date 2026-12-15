#!/bin/bash
#
# Run the manager under systemd, so it starts on boot and restarts if it dies.
#
#     sudo ./install-service.sh                  # runs as the user who called sudo
#     sudo ./install-service.sh --user alice
#     sudo ./install-service.sh --name myproject-worktree-manager
#
# Bind and port come from config.php / WM_* as usual, since the unit runs
# start.sh with no arguments. Re-running rewrites the unit and restarts it.
# The service user also needs the sudoers rule:  sudo ./install.sh --user USER

set -uo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
TEMPLATE="$APP_DIR/bin/worktree-manager.service.template"

die() { echo "ERROR: $*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || die "run as root:  sudo $0"
[ -f "$TEMPLATE" ] || die "unit template missing at $TEMPLATE"
command -v systemctl >/dev/null 2>&1 || die "systemctl not found; this needs systemd"

SERVICE_USER="${SUDO_USER:-$(logname 2>/dev/null || true)}"
SERVICE_NAME="worktree-manager"

while [ $# -gt 0 ]; do
    case "$1" in
        --user) SERVICE_USER="${2:-}"; shift 2 ;;
        --user=*) SERVICE_USER="${1#--user=}"; shift ;;
        --name) SERVICE_NAME="${2:-}"; shift 2 ;;
        --name=*) SERVICE_NAME="${1#--name=}"; shift ;;
        -h|--help)
            echo "usage: sudo $0 [--user USER] [--name UNIT_NAME]"
            exit 0 ;;
        *) die "unknown argument: $1" ;;
    esac
done

[ -n "$SERVICE_USER" ] || die "could not determine the service user; pass --user"
[ "$SERVICE_USER" != "root" ] || die "refusing to run the manager as root; pass --user"
id "$SERVICE_USER" >/dev/null 2>&1 || die "no such user: $SERVICE_USER"
[[ "$SERVICE_NAME" =~ ^[A-Za-z0-9_.-]+$ ]] || die "invalid unit name: $SERVICE_NAME"

# The user's PATH, so php, git and composer resolve as they do in their shell.
USER_HOME="$(getent passwd "$SERVICE_USER" | cut -d: -f6)"
SERVICE_PATH="$USER_HOME/.local/bin:/usr/local/bin:/usr/bin:/bin"
PHP_DIR="$(dirname "$(sudo -u "$SERVICE_USER" bash -lc 'command -v php' 2>/dev/null || command -v php)")"
case ":$SERVICE_PATH:" in *":$PHP_DIR:"*) ;; *) SERVICE_PATH="$PHP_DIR:$SERVICE_PATH" ;; esac

UNIT="/etc/systemd/system/$SERVICE_NAME.service"

sed -e "s#@APP_DIR@#$APP_DIR#g" \
    -e "s#@USER@#$SERVICE_USER#g" \
    -e "s#@PATH@#$SERVICE_PATH#g" \
    "$TEMPLATE" > "$UNIT" || die "could not write $UNIT"
chmod 644 "$UNIT"
echo "Wrote $UNIT"

systemctl daemon-reload
systemctl enable "$SERVICE_NAME" >/dev/null 2>&1 && echo "Enabled on boot"
systemctl restart "$SERVICE_NAME" || die "service failed to start; see: journalctl -u $SERVICE_NAME"

sleep 1
systemctl --no-pager --lines=0 status "$SERVICE_NAME" | head -3
echo
echo "Logs:    journalctl -u $SERVICE_NAME -f"
echo "Remove:  sudo $APP_DIR/uninstall.sh --service-name $SERVICE_NAME"
