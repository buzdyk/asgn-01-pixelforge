#!/bin/sh
# Drop the databases of .worktrees/$NAME, then remove the worktree. Keeps its branch.
#   NAME   required; a plain relative path (no leading or trailing /, no empty, . or .. part)
# When Postgres is unreachable, removes the worktree, warns and exits 0. On any other error of
# Postgres, it exits 1 and keeps the worktree. A worktree with uncommitted changes stops the script
# before it drops anything.
set -eu

: "${NAME:?NAME is required}"

. "$(dirname "$0")/worktree-lib.sh"
worktree_check_name "$NAME" worktree-remove

# The primary checkout, from any worktree of the repo.
root=$(cd "$(git rev-parse --path-format=absolute --git-common-dir)/.." && pwd -P)
dir=$root/.worktrees/$NAME

if [ -d "$dir" ] && [ -n "$(git -C "$dir" status --porcelain)" ]; then
  echo "worktree-remove: $dir has uncommitted changes; commit or discard them first" >&2
  exit 1
fi

db=$(worktree_db "$NAME")
for name in "$db" "${db}_test"; do
  status=0
  worktree_pg drop "$name" || status=$?
  if [ "$status" -eq 3 ]; then
    echo "worktree-remove: warning: databases $db and ${db}_test were not dropped; make worktree drops them later" >&2
    break
  fi
  if [ "$status" -ne 0 ]; then
    echo "worktree-remove: could not drop database $name; the worktree stays" >&2
    exit 1
  fi
done

if [ -d "$dir" ]; then
  git -C "$root" worktree remove "$dir"
fi
git -C "$root" worktree prune
