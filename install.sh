#!/bin/bash
#
# One-time root setup for worktree-manager. Run with:
#   sudo /opt/lampp/htdocs/enginepro/.claude/worktree-manager/install.sh
#
# Installs the privileged helper, grants it a narrow NOPASSWD sudoers rule, and
# removes the worktree Listen directives from httpd.conf so the generated config
# is the only place they live.

set -uo pipefail

APP_DIR="/opt/lampp/htdocs/enginepro/.claude/worktree-manager"
HELPER_SRC="$APP_DIR/bin/worktree-apply"
HELPER_DST="/usr/local/bin/worktree-apply"
SUDOERS="/etc/sudoers.d/worktree-manager"
HTTPD_CONF="/opt/lampp/etc/httpd.conf"

if [ "$(id -u)" -ne 0 ]; then
    echo "This script must be run as root:  sudo $0"
    exit 1
fi

RUN_AS_USER="${SUDO_USER:-$(logname 2>/dev/null)}"
if [ -z "$RUN_AS_USER" ]; then
    echo "ERROR: could not determine the non-root user to grant sudo to."
    exit 1
fi

echo "==> Installing helper to $HELPER_DST"
install -o root -g root -m 0755 "$HELPER_SRC" "$HELPER_DST"

echo "==> Granting $RUN_AS_USER NOPASSWD on $HELPER_DST"
printf '%s ALL=(root) NOPASSWD: %s\n' "$RUN_AS_USER" "$HELPER_DST" > "$SUDOERS"
chmod 0440 "$SUDOERS"

if ! visudo -c -f "$SUDOERS" >/dev/null 2>&1; then
    echo "ERROR: generated sudoers file is invalid; removing it."
    rm -f "$SUDOERS"
    exit 1
fi

echo "==> Removing worktree Listen directives from httpd.conf"
# Only ports in the managed range are touched; Listen 80 and any SSL Listen are
# left exactly as they are.
BACKUP="$HTTPD_CONF.worktree-manager.bak.$(date +%Y%m%d-%H%M%S)"
cp -p "$HTTPD_CONF" "$BACKUP"
echo "    backup: $BACKUP"

REMOVED=$(grep -cE '^[[:space:]]*Listen[[:space:]]+8(0[89][0-9]|1[0-9][0-9])[[:space:]]*$' "$HTTPD_CONF")
sed -i -E '/^[[:space:]]*Listen[[:space:]]+8(0[89][0-9]|1[0-9][0-9])[[:space:]]*$/d' "$HTTPD_CONF"
echo "    removed $REMOVED Listen line(s) in the 8081-8199 range"

echo "==> Ensuring the generated config is included"
if ! grep -q 'httpd-worktrees.conf' "$HTTPD_CONF"; then
    printf '\n# Worktree preview vhosts, managed by worktree-manager\nInclude etc/extra/httpd-worktrees.conf\n' >> "$HTTPD_CONF"
    echo "    added Include directive"
else
    echo "    Include already present"
fi

echo "==> Verifying Apache config"
if ! /opt/lampp/bin/apachectl -t; then
    echo "ERROR: Apache config test failed. Restoring httpd.conf from $BACKUP"
    cp -p "$BACKUP" "$HTTPD_CONF"
    exit 1
fi

chown -R "$RUN_AS_USER" "$APP_DIR/generated" 2>/dev/null

echo
echo "Install complete."
echo "Start the app with:  $APP_DIR/start.sh"
