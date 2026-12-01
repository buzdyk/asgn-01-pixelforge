#!/bin/sh
# Create .worktrees/$NAME on branch $BRANCH, off $BASE, with its own dev and test databases.
#   NAME, BRANCH, BASE    required
#   WORKTREE_SKIP_FETCH   when 1, do not fetch
# Idempotent: exits 0 when .worktrees/$NAME is already a worktree of $BRANCH.
# On failure or SIGTERM, removes the worktree, branch and databases it created.
#
# The databases are pixelforge_<n> and pixelforge_<n>_test (see worktree_db in worktree-lib.sh),
# written to the worktree's .env as DB_DATABASE and DB_TEST_DATABASE. Postgres is reached through
# PHP PDO with DB_HOST, DB_PORT, DB_USERNAME and DB_PASSWORD; when it is unreachable, the script
# warns and goes on, and on any other error of Postgres it fails. It also drops each pixelforge_* database that no worktree in .worktrees/ claims
# (the sweep). A NAME may hold a /; one that is not a plain relative path (a leading or trailing /,
# an empty, . or .. part), or that nests in or around another worktree, is refused.
set -eu

: "${NAME:?NAME is required}" "${BRANCH:?BRANCH is required}" "${BASE:?BASE is required}"

. "$(dirname "$0")/worktree-lib.sh"
worktree_check_name "$NAME" worktree

# The primary checkout, from any worktree of the repo.
root=$(cd "$(git rev-parse --path-format=absolute --git-common-dir)/.." && pwd -P)
dir=$root/.worktrees/$NAME

if [ -d "$dir" ] && [ "$(git -C "$dir" rev-parse --abbrev-ref HEAD 2>/dev/null)" = "$BRANCH" ]; then
  echo "WORKTREE=$dir"
  exit 0
fi

db=$(worktree_db "$NAME")
db_test=${db}_test
if [ "$db" = pixelforge_testing ]; then
  echo "worktree: NAME=$NAME would use pixelforge_testing, the test database of the primary checkout" >&2
  exit 1
fi
names=$(worktree_names "$root")
while IFS= read -r other; do
  [ -n "$other" ] && [ "$other" != "$NAME" ] || continue
  case "$NAME/" in
    "$other/"*)
      echo "worktree: NAME=$NAME nests with .worktrees/$other" >&2
      exit 1
      ;;
  esac
  case "$other/" in
    "$NAME/"*)
      echo "worktree: NAME=$NAME nests with .worktrees/$other" >&2
      exit 1
      ;;
  esac
  other_db=$(worktree_db "$other")
  case " $other_db ${other_db}_test " in
    *" $db "* | *" $db_test "*)
      echo "worktree: the databases of NAME=$NAME clash with those of .worktrees/$other" >&2
      exit 1
      ;;
  esac
done <<EOF
$names
EOF

made_dir=
made_branch=
made_dbs=
cleanup() {
  for made in $made_dbs; do
    worktree_pg drop "$made" || echo "worktree: could not drop database $made" >&2
  done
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

# Sets $2=$3 in the env file $1: replaces the line of the key, or appends one.
set_env() {
  awk -v k="$2" -v v="$3" '
    index($0, k "=") == 1 { if (!done) print k "=" v; done = 1; next }
    { print }
    END { if (!done) print k "=" v }
  ' "$1" >"$1.tmp"
  mv "$1.tmp" "$1"
}

[ -e "$dir/.env" ] || cp "$dir/.env.example" "$dir/.env"
set_env "$dir/.env" DB_DATABASE "$db"
set_env "$dir/.env" DB_TEST_DATABASE "$db_test"

reachable=1
for name in "$db" "$db_test"; do
  status=0
  state=$(worktree_pg create "$name") || status=$?
  if [ "$status" -eq 3 ]; then
    reachable=
    echo "worktree: warning: databases $db and $db_test were not created; create them when Postgres is up" >&2
    break
  fi
  if [ "$status" -ne 0 ]; then
    echo "worktree: could not create database $name" >&2
    exit 1
  fi
  [ "$state" != created ] || made_dbs="$made_dbs $name"
done

# The sweep. It lists the databases before it lists the worktrees, and each worktree exists before
# its databases, so a worktree that another run makes at the same time keeps its databases.
if [ -n "$reachable" ] && databases=$(worktree_pg list); then
  keep=" pixelforge pixelforge_testing "
  names=$(worktree_names "$root")
  while IFS= read -r other; do
    [ -n "$other" ] || continue
    other_db=$(worktree_db "$other")
    keep="$keep$other_db ${other_db}_test "
  done <<EOF
$names
EOF
  for database in $databases; do
    case "$keep" in
      *" $database "*) ;;
      *) worktree_pg drop "$database" && echo "worktree: dropped $database, its worktree is gone" >&2 ;;
    esac
  done
fi

echo "WORKTREE=$dir"
