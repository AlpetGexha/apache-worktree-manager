#!/bin/bash
#
# Launch the worktree manager.
#
#     ./start.sh              # bind and port from the resolved config
#     ./start.sh 8500         # override the port
#     ./start.sh 8500 127.0.0.1
#     ./start.sh -d           # detach in the background
#     ./start.sh -d 8500 127.0.0.1
#
# Configure permanently in config.php (bind, port) or via WM_BIND / WM_PORT.
# A detached run logs to ~/.local/state/worktree-manager.log, readable only by
# you, since request lines can carry ?token=. Set WM_LOG_FILE to change it.

set -uo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

DETACH=0
POSITIONAL=()
for argument in "$@"; do
    case "$argument" in
        -d|--detach)
            DETACH=1
            ;;
        *)
            POSITIONAL+=("$argument")
            ;;
    esac
done

if [ "$DETACH" -eq 1 ] && [ "${WM_DETACHED_CHILD:-0}" != "1" ]; then
    LOG_FILE="${WM_LOG_FILE:-${XDG_STATE_HOME:-$HOME/.local/state}/worktree-manager.log}"
    mkdir -p "$(dirname "$LOG_FILE")"
    if [ -L "$LOG_FILE" ] || { [ -e "$LOG_FILE" ] && { [ ! -f "$LOG_FILE" ] || [ ! -O "$LOG_FILE" ]; }; }; then
        echo "ERROR: $LOG_FILE is not a regular file you own; refusing to log there." >&2
        exit 1
    fi
    (umask 077 && : >>"$LOG_FILE") && chmod 600 "$LOG_FILE"
    WM_DETACHED_CHILD=1 nohup "$APP_DIR/start.sh" "${POSITIONAL[@]}" \
        >"$LOG_FILE" 2>&1 < /dev/null &
    DETACHED_PID=$!
    disown "$DETACHED_PID" 2>/dev/null || true

    echo "Worktree Manager detached."
    echo "  PID: $DETACHED_PID"
    echo "  Log: $LOG_FILE"
    exit 0
fi

command -v php >/dev/null 2>&1 || { echo "ERROR: php not found on PATH." >&2; exit 1; }

eval "$(php "$APP_DIR/bin/dump-config.php")" || { echo "ERROR: could not resolve configuration." >&2; exit 1; }

PORT="${POSITIONAL[0]:-${WM_PORT:-9999}}"
BIND="${POSITIONAL[1]:-${WM_BIND:-0.0.0.0}}"

if [ -n "${WM_PROBLEMS:-}" ]; then
    echo "Configuration problems:"
    echo "  ${WM_PROBLEMS//; /$'\n  '}"
    echo
    echo "Run 'php $APP_DIR/bin/doctor.php' for detail. Starting anyway so you can"
    echo "look around, but Apply will refuse until these are fixed."
    echo
fi

if [ ! -x "${WM_HELPER_PATH:-/usr/local/bin/worktree-apply}" ]; then
    echo "NOTE: the privileged helper is not installed, so Apply will not work."
    echo "      Run once:  sudo $APP_DIR/install.sh"
    echo
fi

if [ "$BIND" = "0.0.0.0" ] && [ -z "${WM_AUTH_TOKEN:-}" ]; then
    echo "WARNING: listening on all interfaces with no auth_token set."
    echo "         Anyone who can reach this host on port $PORT can change your"
    echo "         Apache config and restart it. Removing worktrees works only"
    echo "         from this machine until auth_token is set. Set bind to"
    echo "         127.0.0.1, or set auth_token in config.php, if this network"
    echo "         is not trusted."
    echo
fi

echo "Worktree Manager"
echo "  http://localhost:$PORT"
if [ "$BIND" = "0.0.0.0" ]; then
    HOST_IP="$(ip -4 -o addr show scope global 2>/dev/null | grep -v tailscale | awk 'NR==1{print $4}' | cut -d/ -f1)"
    [ -n "$HOST_IP" ] && echo "  http://$HOST_IP:$PORT"
fi
echo
echo "Ctrl-C to stop."
echo

# Several workers, so slow requests (removing a worktree) do not queue the rest.
export PHP_CLI_SERVER_WORKERS="${WM_WORKERS:-4}"
exec php -S "$BIND:$PORT" -t "$APP_DIR" "$APP_DIR/server.php"
