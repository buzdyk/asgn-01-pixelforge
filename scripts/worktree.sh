#!/bin/sh
# Create .worktrees/$NAME on branch $BRANCH, off $BASE.
#   NAME, BRANCH, BASE    required
#   WORKTREE_SKIP_FETCH   when 1, do not fetch
# Idempotent: exits 0 when .worktrees/$NAME is already a worktree of $BRANCH.
# On failure or SIGTERM, removes the worktree and branch it created.
set -eu

: "${NAME:?NAME is required}" "${BRANCH:?BRANCH is required}" "${BASE:?BASE is required}"

root=$(git rev-parse --show-toplevel)
dir=$root/.worktrees/$NAME

if [ -d "$dir" ] && [ "$(git -C "$dir" rev-parse --abbrev-ref HEAD 2>/dev/null)" = "$BRANCH" ]; then
  echo "WORKTREE=$dir"
  exit 0
fi

made_dir=
made_branch=
cleanup() {
  [ -z "$made_dir" ] || git -C "$root" worktree remove --force "$dir" 2>/dev/null || rm -rf "$dir"
  git -C "$root" worktree prune
  [ -z "$made_branch" ] || git -C "$root" branch -D "$BRANCH" >/dev/null 2>&1 || true
}
trap 'rc=$?; [ "$rc" -eq 0 ] || cleanup' EXIT
trap 'exit 143' TERM INT

if [ "${WORKTREE_SKIP_FETCH:-}" != 1 ]; then
  git -C "$root" fetch --quiet origin "$BASE"
fi

if git -C "$root" rev-parse --verify --quiet "refs/remotes/origin/$BASE" >/dev/null; then
  start=origin/$BASE
else
  start=$BASE
fi

if [ -e "$dir" ]; then
  echo "worktree: $dir exists and is not a worktree of $BRANCH" >&2
  exit 1
fi

mkdir -p "$root/.worktrees"
made_dir=1
if git -C "$root" rev-parse --verify --quiet "refs/heads/$BRANCH" >/dev/null; then
  git -C "$root" worktree add --quiet "$dir" "$BRANCH"
else
  made_branch=1
  git -C "$root" worktree add --quiet -b "$BRANCH" "$dir" "$start"
fi

echo "WORKTREE=$dir"
