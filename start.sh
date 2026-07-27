#!/bin/bash
#
# Launch the worktree manager on 0.0.0.0:9999.

set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PORT="${1:-9999}"

if ! command -v php >/dev/null 2>&1; then
    echo "ERROR: php not found on PATH."
    exit 1
fi

if [ ! -x /usr/local/bin/worktree-apply ]; then
    echo "NOTE: privileged helper not installed yet — Apply will not work."
    echo "      Run once:  sudo $APP_DIR/install.sh"
    echo
fi

HOST_IP="$(ip -4 -o addr show scope global 2>/dev/null | grep -v tailscale | awk 'NR==1{print $4}' | cut -d/ -f1)"
echo "Worktree Manager running:"
echo "  http://localhost:$PORT"
[ -n "$HOST_IP" ] && echo "  http://$HOST_IP:$PORT"
echo
echo "Ctrl-C to stop."
echo

exec php -S "0.0.0.0:$PORT" -t "$APP_DIR" "$APP_DIR/server.php"
