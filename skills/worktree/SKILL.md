---
name: worktree
description: Create a new ready-to-run git worktree and publish it on its own port through the Worktree Manager. Use when the user types /worktree, or asks to "make/create/set up a new worktree", "new worktree for X", "give this worktree a port", or "register a worktree in the manager" — even if they don't mention composer, .env or ports.
---

# /worktree

One command to go from a name to a working site: git worktree, writable dirs, `.env`, `composer install`, a port in the Worktree Manager, and Apache applied.

## Usage

`/worktree <name> [port] [from <branch|ref>] [npm]`

- `<name>` — folder under the manager's `worktree_dir` (default `.worktrees/`) and the branch name.
- `port` — optional; if omitted the manager picks the next free port in its range.
- `from <ref>` — optional base; if omitted, `WT_BASE` from `local.env` (default `origin/HEAD`).
- `npm` — only when the task touches JS/CSS; it adds `npm install` + `npm run build`.

If the branch `<name>` already exists locally it is checked out instead of created.

## Run it

Run the bundled script — it does everything deterministically, so don't redo the steps by hand:

```bash
~/.claude/skills/worktree/scripts/new-worktree.sh <name> [--port N] [--base REF] [--npm]
```

It takes a few minutes (composer). Run it in the foreground with a long timeout (600000 ms).

What it does, in order: worktree from the base (upstream unset so a bare `git push` can't hit the base branch) → the manager's `writable_dirs` → files in `WT_COPY` copied from the main checkout (default `.env`) → `composer install` → register in the manager, which rewrites `APP_URL` → Apply.

## Report

Finish with the script's summary: path, branch, URL, apply status. Lead with the URL.

- **apply: FAILED … sudo** — the manager's sudoers rule doesn't cover the account running the manager. Give the user: `! sudo <manager dir>/install.sh --user <that user>`, then Apply in the manager UI. Don't try to work around sudo. The worktree is still fully set up and registered.
- **REGISTER FAILED** — usually a port clash; show the error and ask for another port, then rerun with `--port N`. The rerun reuses the worktree already created.
- **Worktree Manager is not answering** — the manager is down. With the systemd unit: `! sudo systemctl restart worktree-manager`; otherwise `<manager dir>/start.sh -d`.
- A copied `.env` shares the main checkout's database; mention it only if the task involves migrations.

Apply restarts Apache, which briefly interrupts the other worktrees' ports — that is expected and was asked for by invoking this skill.
