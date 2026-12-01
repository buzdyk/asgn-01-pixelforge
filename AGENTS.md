# Agents

## Devcontainer

Start it with `make shell` (or "Reopen in Container"); `make rebuild` after a change to
`.devcontainer/`. See the README. The app uses the `postgres` service through the `DB_*`
variables of the container environment and `DB_DATABASE` of `.env`; the tests use
`DB_TEST_DATABASE` of `.env` (`tests/bootstrap.php`). There is no SQLite.

## Checks

In a new worktree, run `composer run setup` first (it builds the frontend; the tests need
`public/build/manifest.json` and the type check needs the generated Wayfinder routes; it also
installs the Chromium of Playwright for the browser tests).

Before each push, run `composer ci:check` and fix each failure, also in files the PR did not
touch. A PR with red CI is not merged.

`composer ci:check` runs `scripts/ci-check`, the one list of checks: the CI workflow runs the
same command. It runs every check below even when one fails, then prints a summary that names
each failed check, and exits non-zero when any check failed.

Each check runs one tool, only checks, and exits non-zero on any finding.

- `composer test`: Pest on the `pgsql` connection (`scripts/test`: `config:clear` first). A run
  on another driver fails `tests/Feature/TestDatabaseTest.php`. The arguments after `--` go to
  `php artisan test`: `composer test -- tests/Feature/Webhooks/PixelforgeWebhookTest.php` runs
  one file, `composer test -- --filter=<name>` one test. The `Browser` suite (`tests/Browser/`)
  drives Chromium with the Pest browser plugin; the test runs the queue and moves the clock
  itself (ADR 0017).
- `composer lint`: `pint --test`.
- `composer analyse`: Larastan (`phpstan.neon`, level 7, no baseline) over `app/`, `config/`,
  `database/`, `routes/` and `tests/`.
- `pnpm lint`: `vp check` (Vite+ lint and format check of the frontend).
- `pnpm typecheck`: `vue-tsc --noEmit`.
- `pnpm test`: `vp test run`, the Vitest of Vite+ over `resources/js/**/*.test.ts`, one run with
  no watch (ADR 0019). The script sets `LARAVEL_BYPASS_ENV_CHECK=1`: laravel-vite-plugin refuses
  to start under `CI=true` otherwise. `pnpm test <file>` runs the test files whose path contains
  `<file>`.
- `composer audit`: the Composer advisories, and abandoned packages, of the installed packages.
  An accepted advisory goes in `config.audit.ignore` of `composer.json`, with its reason.
- `pnpm audit --prod`: the npm advisories of the production dependencies. An accepted advisory
  goes in `audit.ignore` of `pnpm-workspace.yaml`, with its reason.

The two audits need network access: each one fetches the advisories of its registry.

The fix scripts rewrite files:

- `composer format`: `pint`.
- `pnpm format`: `vp check --fix`.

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
