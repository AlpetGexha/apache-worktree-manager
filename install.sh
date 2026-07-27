#!/bin/bash
#
# One-time root setup for worktree-manager.
#
#     sudo ./install.sh
#
# Resolves the configuration, bakes those paths into the privileged helper,
# installs it, grants a narrow NOPASSWD sudoers rule, and makes sure Apache
# includes the managed config exactly once.
#
# Re-running is safe: every step checks its own state first.

set -uo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
TEMPLATE="$APP_DIR/bin/worktree-apply.template"

die() { echo "ERROR: $*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || die "run as root:  sudo $0"
[ -f "$TEMPLATE" ] || die "helper template missing at $TEMPLATE"
command -v php >/dev/null 2>&1 || die "php not found on PATH"

RUN_AS_USER="${SUDO_USER:-$(logname 2>/dev/null || true)}"
[ -n "$RUN_AS_USER" ] || die "could not determine which user to grant sudo to; set SUDO_USER"

# Resolve config as the invoking user so their config.php and environment win.
eval "$(sudo -u "$RUN_AS_USER" php "$APP_DIR/bin/dump-config.php")" \
    || die "could not resolve configuration"

[ -z "${WM_PROBLEMS:-}" ] || die "configuration problems: $WM_PROBLEMS"

: "${WM_APACHECTL:?apachectl not resolved}"
: "${WM_MANAGED_CONF:?managed_conf not resolved}"
: "${WM_STAGED_CONF:?staged_conf not resolved}"
: "${WM_BACKUP_DIR:?backup_dir not resolved}"
: "${WM_HELPER_PATH:?helper_path not resolved}"
: "${WM_PORT_START:?port_start not resolved}"
: "${WM_PORT_END:?port_end not resolved}"

echo "Configuration"
echo "  apachectl     $WM_APACHECTL"
echo "  managed conf  $WM_MANAGED_CONF"
echo "  main conf     ${WM_MAIN_CONF:-(none)}"
echo "  helper        $WM_HELPER_PATH"
echo "  ports         $WM_PORT_START-$WM_PORT_END"
echo "  sudo user     $RUN_AS_USER"
echo

echo "==> Baking paths into the helper"
TMP_HELPER="$(mktemp)"
trap 'rm -f "$TMP_HELPER"' EXIT

sed \
    -e "s|@@STAGED_CONF@@|$WM_STAGED_CONF|g" \
    -e "s|@@MANAGED_CONF@@|$WM_MANAGED_CONF|g" \
    -e "s|@@BACKUP_DIR@@|$WM_BACKUP_DIR|g" \
    -e "s|@@APACHECTL@@|$WM_APACHECTL|g" \
    "$TEMPLATE" > "$TMP_HELPER"

grep -q '@@' "$TMP_HELPER" && die "unsubstituted placeholder left in helper"
bash -n "$TMP_HELPER" || die "generated helper is not valid bash"

echo "==> Installing helper to $WM_HELPER_PATH"
install -o root -g root -m 0755 "$TMP_HELPER" "$WM_HELPER_PATH"

echo "==> Granting $RUN_AS_USER NOPASSWD on $WM_HELPER_PATH"
SUDOERS="/etc/sudoers.d/worktree-manager"
printf '%s ALL=(root) NOPASSWD: %s\n' "$RUN_AS_USER" "$WM_HELPER_PATH" > "$SUDOERS"
chmod 0440 "$SUDOERS"

if command -v visudo >/dev/null 2>&1 && ! visudo -c -f "$SUDOERS" >/dev/null 2>&1; then
    rm -f "$SUDOERS"
    die "generated sudoers file was invalid; removed it"
fi

mkdir -p "$WM_BACKUP_DIR"
mkdir -p "$(dirname "$WM_STAGED_CONF")"
chown "$RUN_AS_USER" "$(dirname "$WM_STAGED_CONF")" 2>/dev/null || true

CONF_DIR_NAME="$(basename "$(dirname "$WM_MANAGED_CONF")")"
AUTO_INCLUDED=0
case "$CONF_DIR_NAME" in
    conf-enabled|conf.d|sites-enabled) AUTO_INCLUDED=1 ;;
esac

if [ -n "${WM_MAIN_CONF:-}" ] && [ -f "$WM_MAIN_CONF" ]; then
    BACKUP="$WM_MAIN_CONF.worktree-manager.bak.$(date +%Y%m%d-%H%M%S)"
    cp -p "$WM_MAIN_CONF" "$BACKUP"
    echo "==> Backed up main config to $BACKUP"

    echo "==> Removing worktree Listen directives from the main config"
    # Only ports in the managed range are touched; Listen 80 and any SSL Listen
    # are left exactly as they are. They move into the managed file so a single
    # file owns them and the two can never disagree.
    REMOVED=0
    for ((p = WM_PORT_START; p <= WM_PORT_END; p++)); do
        if grep -qE "^[[:space:]]*Listen[[:space:]]+$p[[:space:]]*$" "$WM_MAIN_CONF"; then
            sed -i -E "/^[[:space:]]*Listen[[:space:]]+$p[[:space:]]*$/d" "$WM_MAIN_CONF"
            REMOVED=$((REMOVED + 1))
        fi
    done
    echo "    removed $REMOVED Listen line(s) in $WM_PORT_START-$WM_PORT_END"

    if [ "$AUTO_INCLUDED" -eq 1 ]; then
        echo "==> $CONF_DIR_NAME is auto-included; no Include directive needed"
    elif grep -qF "$(basename "$WM_MANAGED_CONF")" "$WM_MAIN_CONF"; then
        echo "==> Include already present"
    else
        printf '\n# Worktree preview vhosts, managed by worktree-manager\nInclude %s\n' \
            "$WM_MANAGED_CONF" >> "$WM_MAIN_CONF"
        echo "==> Added Include directive"
    fi

    [ -f "$WM_MANAGED_CONF" ] || printf '# Managed by worktree-manager. Empty until the first apply.\n' > "$WM_MANAGED_CONF"

    echo "==> Verifying Apache config"
    if ! "$WM_APACHECTL" -t; then
        cp -p "$BACKUP" "$WM_MAIN_CONF"
        die "Apache config test failed; restored $WM_MAIN_CONF from backup"
    fi
fi

echo
echo "Install complete. Start the app with:"
echo "  $APP_DIR/start.sh"
