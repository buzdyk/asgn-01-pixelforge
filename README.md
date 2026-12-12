# PromptEdit

Generate images, see the cost before you submit, and pay only for what succeeds.

Built for the [PromptEdit take-home assessment](https://pixelforge.promptedit.dev/assessment) (copy in [`docs/assignment.md`](docs/assignment.md)).

[![tests](https://github.com/buzdyk/asgn-01-pixelforge/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/buzdyk/asgn-01-pixelforge/actions/workflows/tests.yml?query=branch%3Amain)

Laravel 13, Inertia 3, Vue 3 + TypeScript, Tailwind, shadcn-vue, Fortify. Design decisions are
in [`docs/adrs/`](docs/adrs/).

## Setup

1. Fill in `.devcontainer/.env`: `GH_TOKEN`, `LINEAR_API_KEY`, `GIT_USER_NAME`,
   `GIT_USER_EMAIL`, optionally `PIXELFORGE_API_KEY`.
2. "Reopen in Container" in VS Code, or `make shell` (`make rebuild` after `.devcontainer/`
   changes). Ports 8000 and 5173 must be free on the host.
3. `php artisan migrate`, then `composer run dev` (server, queue worker, scheduler, logs, Vite).
4. Open <http://localhost:8000>.

Postgres only: `pixelforge` for dev, `pixelforge_testing` for tests. `make worktree` gives each
worktree its own pair (ADR [0003](docs/adrs/0003-each-worktree-has-its-own-databases.md)). On an
old volume without the test database:

```bash
php artisan tinker --execute "DB::statement('CREATE DATABASE pixelforge_testing')"
```

## Usage notes

- New users start at $0.00; "Buy credits" adds a free test pack. A generation holds the top of
  its estimate until it ends.
- `php artisan app:create-user <email>` creates a user and prints its password once.
- No mailer: email verification and password reset are disabled.
- Submits are queued (`SubmitGeneration`) with the row id as `Idempotency-Key`. Transient errors
  are retried (ADR [0012](docs/adrs/0012-the-retry-policy-of-a-failed-pixelforge-call.md),
  [0008](docs/adrs/0008-pixelforge-errors-retries-and-limits.md)).

## Fake Pixelforge (default)

`PIXELFORGE_DRIVER=fake` simulates the API in-app, with signed webhooks, retries and limits (ADR
0009). Prompt keywords: `[blocked]`, `[overloaded]`, `[fail]`, `[succeed]`, `[slow]`,
`[duplicate]`, `[reorder]`, `[lost]`.

| Setting                           | Default | Effect                                      |
| --------------------------------- | ------- | ------------------------------------------- |
| `PIXELFORGE_FAKE_RANDOM_FAILURES` | `false` | ~5% random 503s, failures, duplicate events |
| `PIXELFORGE_FAKE_WEBHOOKS`        | `true`  | `false`: settle via poll only               |
| `PIXELFORGE_FAKE_RATE_PER_MINUTE` | `60`    | 429 `rate_limit_exceeded` above it          |
| `PIXELFORGE_FAKE_DAILY_LIMIT`     | `500`   | 429 `daily_limit_exceeded` above it         |
| `PIXELFORGE_FAKE_REJECT_KEY`      | `false` | `true`: every call 401 `invalid_api_key`    |

## Real Pixelforge

Put the key in `.devcontainer/.env` (never in `.env`), `make rebuild`, then set in `.env`:

```dotenv
PIXELFORGE_DRIVER=http
PIXELFORGE_POLL_EVERY_SECONDS=10
PIXELFORGE_POLL_STALE_SECONDS=5
```

Run `php artisan config:clear` and `composer run dev`. There are no webhooks locally, so the
scheduler's poll settles generations (ADR [0015](docs/adrs/0015-the-poll-of-stuck-generations.md)).
Each generation costs real money.

## Deploy

One VPS running `compose.prod.yaml` (ADR [0001](docs/adrs/0001-the-stack-and-the-deploy-target.md)).

1. Create an Ubuntu instance (2 GB+ RAM) with `deploy/cloud-init.yaml` as user data.
2. Point a hostname at it and fill in `/srv/app/.env`.
3. `cd /srv/app && make prod-up`.
4. `make prod-user EMAIL=…` for logins, `make prod-admin EMAIL=…` for admin.

Other targets: `prod-deploy` (pull + rebuild), `prod-ps`, `prod-down`, `prod-logs [S=…]`,
`prod-restart`, `prod-shell`, `prod-tinker`, `prod-artisan A="…"`. Webhook URL:
`APP_URL/webhooks/pixelforge`.

## Tests

```bash
php artisan test
composer prod:check   # production build smoke test
```
