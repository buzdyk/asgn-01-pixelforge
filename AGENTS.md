# Agents

## Tests and type check

In a new worktree, run `composer run setup` first.

- PHP tests: `php artisan test`.
- Type check of the frontend: `pnpm run types:check`.

## Worktrees

`make worktree NAME=<name> BRANCH=<branch> BASE=<base>` creates `.worktrees/<name>` on `<branch>`, off `<base>`.
Set `WORKTREE_SKIP_FETCH=1` to skip the fetch.
