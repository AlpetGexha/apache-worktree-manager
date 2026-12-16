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

# Who gets the NOPASSWD rule. Defaults to whoever invoked sudo, but the app may
# well run as a different account — a shared dev box, a systemd unit, or simply
# a second login. Pass --user to name them explicitly; several are allowed.
#
#     sudo ./install.sh --user alice
#     sudo ./install.sh --user alice,deploy
GRANT_USERS="${WM_SUDO_USER:-}"

while [ $# -gt 0 ]; do
    case "$1" in
        --user) GRANT_USERS="${2:-}"; shift 2 ;;
        --user=*) GRANT_USERS="${1#--user=}"; shift ;;
        -h|--help)
            echo "usage: sudo $0 [--user USER[,USER...]]"
            exit 0 ;;
        *) die "unknown argument: $1" ;;
    esac
done

RUN_AS_USER="${SUDO_USER:-$(logname 2>/dev/null || true)}"
[ -n "$GRANT_USERS" ] || GRANT_USERS="$RUN_AS_USER"
[ -n "$GRANT_USERS" ] || die "could not determine which user to grant sudo to; pass --user"

for u in ${GRANT_USERS//,/ }; do
    id "$u" >/dev/null 2>&1 || die "no such user: $u"
done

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
: "${WM_REPO_ROOT:?repo_root not resolved}"
: "${WM_WORKTREE_DIR:?worktree_dir not resolved}"

WORKTREE_ROOT="${WM_WORKTREE_DIR#/}"
WORKTREE_ROOT="${WM_REPO_ROOT%/}/${WORKTREE_ROOT%/}"

# Accounts whose folders reclaim may hand over: the web_users setting plus the
# User Apache runs as. Only accounts that exist, and never root or an account
# granted sudo here, since reclaim gives their folders away.
APACHE_USER="$("$WM_APACHECTL" -t -D DUMP_RUN_CFG 2>/dev/null | sed -n 's/^User: name="\([^"]*\)".*/\1/p')"
WEB_USERS=""
for u in ${WM_WEB_USERS//,/ } $APACHE_USER; do
    case " $WEB_USERS " in *" $u "*) continue ;; esac
    uid="$(id -u -- "$u" 2>/dev/null)" || continue
    [ "$uid" != 0 ] || { echo "    skipping web user $u: it is root" >&2; continue; }
    case ",$GRANT_USERS,$RUN_AS_USER," in *",$u,"*) die "web user $u is also the app's user; remove it from web_users" ;; esac
    WEB_USERS="${WEB_USERS:+$WEB_USERS }$u"
done

# These values are written into a script root runs, inside double quotes, and
# through sed. Refuse anything that could break out instead of escaping it.
for value in "$WM_STAGED_CONF" "$WM_MANAGED_CONF" "$WM_BACKUP_DIR" "$WM_APACHECTL" \
    "$WM_REPO_ROOT" "$WORKTREE_ROOT" "$WM_HELPER_PATH" "$WEB_USERS"; do
    case "$value" in
        *[!A-Za-z0-9._/+@:,\ -]*) die "refusing to write this value into a root script: $value" ;;
    esac
done

echo "Configuration"
echo "  apachectl     $WM_APACHECTL"
echo "  managed conf  $WM_MANAGED_CONF"
echo "  main conf     ${WM_MAIN_CONF:-(none)}"
echo "  helper        $WM_HELPER_PATH"
echo "  ports         $WM_PORT_START-$WM_PORT_END"
echo "  sudo users    $GRANT_USERS"
echo "  web users     ${WEB_USERS:-(none, so Remove cannot reclaim folders)}"
echo

echo "==> Baking paths into the helper"
TMP_HELPER="$(mktemp)"
trap 'rm -f "$TMP_HELPER"' EXIT

sed \
    -e "s|@@STAGED_CONF@@|$WM_STAGED_CONF|g" \
    -e "s|@@MANAGED_CONF@@|$WM_MANAGED_CONF|g" \
    -e "s|@@BACKUP_DIR@@|$WM_BACKUP_DIR|g" \
    -e "s|@@APACHECTL@@|$WM_APACHECTL|g" \
    -e "s|@@REPO_ROOT@@|${WM_REPO_ROOT%/}|g" \
    -e "s|@@WORKTREE_ROOT@@|$WORKTREE_ROOT|g" \
    -e "s|@@WEB_USERS@@|$WEB_USERS|g" \
    "$TEMPLATE" > "$TMP_HELPER"

grep -q '@@' "$TMP_HELPER" && die "unsubstituted placeholder left in helper"
bash -n "$TMP_HELPER" || die "generated helper is not valid bash"

echo "==> Installing helper to $WM_HELPER_PATH"
install -o root -g root -m 0755 "$TMP_HELPER" "$WM_HELPER_PATH"

echo "==> Granting NOPASSWD on $WM_HELPER_PATH to: $GRANT_USERS"
SUDOERS="/etc/sudoers.d/worktree-manager"
: > "$SUDOERS"
# Exactly two command lines: Apply (no arguments) and reclaim with one path.
for u in ${GRANT_USERS//,/ }; do
    printf '%s ALL=(root) NOPASSWD: %s ""\n' "$u" "$WM_HELPER_PATH" >> "$SUDOERS"
    printf '%s ALL=(root) NOPASSWD: %s reclaim *\n' "$u" "$WM_HELPER_PATH" >> "$SUDOERS"
done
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
