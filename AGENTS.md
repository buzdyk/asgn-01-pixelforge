# Agents

## Devcontainer

Start it with `make shell` (or "Reopen in Container"); `make rebuild` after a change to
`.devcontainer/`. See the README. The app uses the `postgres` service through the `DB_*`
variables of the container environment and `DB_DATABASE` of `.env`; the tests use
`DB_TEST_DATABASE` of `.env` (`tests/bootstrap.php`). There is no SQLite.

## Tests and type check

In a new worktree, run `composer run setup` first.

- PHP tests: `php artisan test`.
- Type check of the frontend: `pnpm run types:check`.

## Screenshots for a PR

In the devcontainer, with the app running (`composer run dev`):

```bash
playwright screenshot --browser chromium --full-page http://localhost:8000/login login.png
```

For a script, write it as CommonJS (`.cjs`) and run it with `NODE_PATH="$(npm root -g)"` so
`require('playwright')` resolves; the ES module loader ignores `NODE_PATH`. See the README.
Keep screenshots out of git.

## Worktrees

`make worktree NAME=<name> BRANCH=<branch> BASE=<base>` creates `.worktrees/<name>` on `<branch>`, off `<base>`. `<name>` is a plain relative path: no leading or trailing `/`, no empty, `.` or `..` part.
Set `WORKTREE_SKIP_FETCH=1` to skip the fetch.
Each worktree has its own `pixelforge_<name>` and `pixelforge_<name>_test` databases; `make worktree-remove NAME=<name>` drops them and removes the worktree.
