#!/usr/bin/env bash
# Create a ready-to-serve git worktree and register it in the Worktree Manager.
# Usage: new-worktree.sh <name> [--port N] [--base REF] [--branch NAME] [--npm]
#
# Repo, port range, manager port and writable dirs come from the manager's own
# config (config.php / WM_*). Project specifics go in the gitignored
# skills/worktree/local.env, next to SKILL.md:
#
#     WT_BASE=origin/develop                    # default base for new branches
#     WT_COPY=".env storage/installed"          # files copied from the main checkout
set -euo pipefail

SKILL_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/.." && pwd)"
APP_DIR="$(cd "$SKILL_DIR/../.." && pwd)"

WT_BASE="origin/HEAD"
WT_COPY=".env"
# shellcheck source=/dev/null
[ -f "$SKILL_DIR/local.env" ] && . "$SKILL_DIR/local.env"

eval "$(php "$APP_DIR/bin/dump-config.php")"
REPO="$WM_REPO_ROOT"
MANAGER="http://127.0.0.1:$WM_PORT"
# The token reaches curl on stdin, so other users cannot read it from ps.
wm_curl() { curl -H @- "$@" <<<"X-WM-Token: ${WM_AUTH_TOKEN:-}"; }

name=""; port=""; base="$WT_BASE"; branch=""; npm=0
while [ $# -gt 0 ]; do
  case "$1" in
    --port) port="${2:?--port needs a value}"; shift 2 ;;
    --base) base="${2:?--base needs a value}"; shift 2 ;;
    --branch) branch="${2:?--branch needs a value}"; shift 2 ;;
    --npm) npm=1; shift ;;
    *) name="$1"; shift ;;
  esac
done
[ -n "$name" ] || { echo "usage: new-worktree.sh <name> [--port N] [--base REF] [--branch NAME] [--npm]" >&2; exit 2; }
# The name becomes a folder under worktree_dir, so it must not climb out of it.
[[ "$name" =~ ^[A-Za-z0-9._-]+$ && "$name" != *..* ]] \
  || { echo "ERROR: name may only contain letters, digits, dot, dash and underscore: $name" >&2; exit 2; }
branch="${branch:-$name}"
wt="$REPO/${WM_WORKTREE_DIR%/}/$name"

cd "$REPO"
# A worktree left by an earlier run that stopped at composer or register is
# finished rather than refused, so a retry on another port works.
resuming=0
if [ -e "$wt" ]; then
  git worktree list --porcelain | grep -xF "worktree $wt" >/dev/null \
    || { echo "ERROR: $wt already exists" >&2; exit 1; }
  resuming=1
  echo "note: $wt already exists, finishing its setup"
fi
wm_curl -sf -m5 "$MANAGER/api/state" >/dev/null \
  || { echo "ERROR: Worktree Manager is not answering on $MANAGER" >&2; exit 1; }

# 1. worktree: existing branch is checked out as-is, otherwise a new one is cut from $base
if [ "$resuming" = 1 ]; then
  :
elif git show-ref --verify --quiet "refs/heads/$branch"; then
  git worktree add "$wt" "$branch"
else
  case "$base" in origin/HEAD) ;; origin/*) git fetch origin "${base#origin/}" 2>&1 | tail -1 || true ;; esac
  git worktree add -b "$branch" "$wt" "$base"
  # -b off a remote ref sets upstream to it; a bare `git push` must not hit the base branch
  git -C "$wt" branch --unset-upstream 2>/dev/null || true
fi

# 2. runtime files git does not carry
php -r 'require $argv[1]; foreach (wm_config($argv[2])["writable_dirs"] as $d) echo $d, "\n";' \
  "$APP_DIR/lib.php" "$APP_DIR" | while IFS= read -r dir; do
    [ -n "$dir" ] || continue
    mkdir -p "$wt/$dir" && chmod -R "$WM_WRITABLE_MODE" "$wt/$dir"
  done
for file in $WT_COPY; do
  if [ "$resuming" = 1 ] && [ -e "$wt/$file" ]; then
    continue
  elif [ -e "$REPO/$file" ]; then
    mkdir -p "$(dirname "$wt/$file")" && cp "$REPO/$file" "$wt/$file"
  else
    echo "note: $file not in the main checkout, not copied"
  fi
done

# 3. dependencies
[ -f "$wt/composer.json" ] && composer install --no-interaction --working-dir="$wt" 2>&1 | tail -3
if [ "$npm" = 1 ]; then npm --prefix "$wt" install && npm --prefix "$wt" run build; fi

# 4. register (also rewrites APP_URL) + apply
[ -n "$port" ] || port=$(wm_curl -s -m10 "$MANAGER/api/state" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["next_port"];')
[ -n "$port" ] || { echo "REGISTER FAILED: every port in the manager's range is taken. Free one, or rerun with --port N." >&2; exit 1; }
payload=$(php -r 'echo json_encode(["name" => $argv[1], "path" => $argv[2], "port" => (int) $argv[3]]);' "$name" "$wt" "$port")
reg=$(wm_curl -s -m30 -w '\n%{http_code}' -X POST "$MANAGER/api/services" -H 'Content-Type: application/json' -d "$payload")
code=${reg##*$'\n'}
[ "$code" = 200 ] || { echo "REGISTER FAILED ($code): ${reg%$'\n'*}" >&2; exit 1; }
url=$(printf '%s' "${reg%$'\n'*}" | php -r '
  $d = json_decode(stream_get_contents(STDIN), true);
  foreach ($d["view"]["services"] as $s) { if ($s["path"] === $argv[1]) { echo $s["url"]; } }' "$wt")

applied=$(wm_curl -s -m90 -X POST "$MANAGER/api/apply" -H 'Content-Type: application/json' | php -r '
  $d = json_decode(stream_get_contents(STDIN), true);
  echo ($d["ok"] ?? false) ? "ok" : "FAILED: ".substr((string) ($d["output"] ?? "no response"), 0, 400);')

echo "----"
echo "path:    $wt"
echo "branch:  $branch (from $base)"
echo "url:     $url"
echo "apply:   $applied"
