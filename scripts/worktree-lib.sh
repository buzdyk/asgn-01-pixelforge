# Source it after `set -eu`.
LC_ALL=C
export LC_ALL

here=$(cd "$(dirname "$0")" && pwd)

# The dev database of the worktree named $1: pixelforge_<n>, where <n> is the name lowercased with
# each byte outside [a-z0-9_] replaced by _. Its test database adds _test. A Postgres name has at
# most 63 bytes, so a <n> over 47 bytes is cut to 38 and gets _ and 8 hex digits of a hash of $1.
worktree_db() {
  n=$(printf '%s' "$1" | tr 'A-Z' 'a-z' | sed 's/[^a-z0-9_]/_/g')
  if [ "${#n}" -gt 47 ]; then
    n=$(printf '%s' "$n" | cut -c1-38)_$(printf '%08x' "$(printf '%s' "$1" | cksum | cut -d' ' -f1)")
  fi
  echo "pixelforge_$n"
}

# Exits 1 when the NAME $1 is not a plain relative path: one that starts or ends with /, or holds
# an empty, . or .. part. $2 is the script name for the message. The sweep names a worktree by the
# path that git stores, so only a plain NAME gives the same databases.
worktree_check_name() {
  case "/$1/" in
    *//* | */./* | */../*)
      echo "$2: NAME=$1 is not a plain relative path" >&2
      exit 1
      ;;
  esac
}

# Prints the primary checkout of the repo of the current directory, from any worktree of it: the
# parent of the common git dir. Exits 1 when that git dir is not the .git of the checkout (a repo
# made with --separate-git-dir), as its parent is then not the checkout, and when git finds no
# repo. $1 is the script name.
worktree_root() {
  common=$(git rev-parse --path-format=absolute --git-common-dir) || exit 1
  common=$(cd "$common" && pwd -P)
  root=$(cd "$common/.." && pwd -P)
  if [ "$(cd "$root/.git" 2>/dev/null && pwd -P)" != "$common" ]; then
    echo "$1: the git dir $common is not the .git of a checkout" >&2
    exit 1
  fi
  echo "$root"
}

# Prints the name of each worktree of the repo $1 that git lists under $1/.worktrees/, one a line:
# its path under .worktrees/, which may hold a /. Skips a worktree whose directory is gone.
# Returns 1 when git fails, so that a caller never takes a failed list for no worktrees.
worktree_names() {
  list=$(git -C "$1" worktree list --porcelain) || return 1
  while IFS= read -r line; do
    case $line in
      "worktree $1/.worktrees/"*)
        if [ -d "${line#worktree }" ]; then
          printf '%s\n' "${line#"worktree $1/.worktrees/"}"
        fi
        ;;
    esac
  done <<EOF
$list
EOF
}

worktree_pg() {
  php "$here/worktree-db.php" "$@"
}
