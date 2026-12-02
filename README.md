# PromptEdit

Generate images, see the cost before you submit, and pay only for what succeeds.

Built for the [PromptEdit take-home assessment](https://pixelforge.promptedit.dev/assessment).

[![tests](https://github.com/buzdyk/asgn-01-pixelforge/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/buzdyk/asgn-01-pixelforge/actions/workflows/tests.yml?query=branch%3Amain)

A Laravel 13 app built from the official Vue starter kit: Inertia 3, Vue 3 with TypeScript,
Tailwind, shadcn-vue and Fortify auth.

## Architecture decisions

The decisions of the app are ADRs in [`docs/adrs/`](docs/adrs/), one numbered file each; the file
name says the topic. Each ADR gives the context, the decision, the alternatives that lost with the
reason, and the consequences. Read them first.

## Start the devcontainer

The devcontainer is a docker-compose setup in `.devcontainer/`: an `app` service with PHP 8.4,
Composer, Node LTS, pnpm, Playwright with Chromium, Claude Code, tmux, `gh` and `linear`, and a
`postgres` service (Postgres 19, the major of production) with its data in a named volume.

1. Fill in `.devcontainer/.env` (created from `.devcontainer/.env.example` on the first start):
   `GH_TOKEN`, `LINEAR_API_KEY`, `GIT_USER_NAME` and `GIT_USER_EMAIL`, and `PIXELFORGE_API_KEY`
   for a run against the real Pixelforge (see [The real Pixelforge](#the-real-pixelforge)).
2. Start it: "Reopen in Container" in VS Code, or `make shell` in a terminal. After a change to
   `.devcontainer/`, run `make rebuild`.

On create, the container installs the Composer and pnpm dependencies, copies `.env.example` to
`.env` if `.env` is missing, and generates `APP_KEY` if it is empty. A rebuild keeps `.env`,
`APP_KEY` and the Postgres data.

The app uses Postgres only, no SQLite. The container sets `DB_CONNECTION=pgsql` and the other
`DB_*` variables of the `postgres` service in its environment, and they win over `.env`. The
database names come from `.env`: the dev database is `DB_DATABASE` (`pixelforge`), and the tests use
`DB_TEST_DATABASE` (`pixelforge_testing`) on the same service (`tests/bootstrap.php`), so
`php artisan test` leaves the dev database as it was. Each worktree that `make worktree` creates gets
its own `pixelforge_<name>` and `pixelforge_<name>_test`; `make worktree-remove NAME=<name>` drops
them (ADR [0003](docs/adrs/0003-each-worktree-has-its-own-databases.md)). The postgres image creates
`pixelforge_testing` on its first start with an empty volume
(`.devcontainer/postgres-init/`). A volume that already had data when the script was added lacks it; create it once:

```bash
php artisan tinker --execute "DB::statement('CREATE DATABASE pixelforge_testing')"
```

## Run the app in the devcontainer

The first time, run the migrations:

```bash
php artisan migrate
```

Then start the app:

```bash
composer run dev
```

This runs the PHP server, the queue worker, the scheduler (`schedule:work`), the log viewer and
Vite; `php artisan dev:list` lists them. To check the queue worker, queue a job from another
terminal; the queue process runs it and the log viewer shows `queue ok` (a closure from
`tinker --execute` cannot be queued, so this queues a `tinker` command instead):

```bash
php artisan tinker --execute "Artisan::queue('tinker', ['--execute' => 'logger(\"queue ok\")']);"
```

Open <http://localhost:8000> in a browser on the host. From there you can register, log in and
log out. A new user starts with a balance of $0.00: "Buy credits" in the header adds a pack of
$5, $10 or $25, a free test purchase with no real payment. Generate and "Try again" hold the
highest price of their estimate until the generation ends, and are off while the balance does not
cover it. An anonymized (deleted) account keeps its ledger and its positive balance, with no
refund, since the credits are fake (ASGN-59). You can also start the servers one by one:
`php artisan serve` and `pnpm dev`.

To make a login without the register page, for example the demo user of production after the first
deploy, run `php artisan app:create-user demo@example.com --name="Demo"`: it creates the user with a
random 24-character password and prints the password once.

The devcontainer publishes port 8000 (the PHP server) and port 5173 (Vite, with HMR) to the host.
It sets `SERVER_HOST` and `VITE_HOST` to `0.0.0.0`, so both servers listen on all interfaces
inside the container only.

Ports 8000 and 5173 must be free on the host, or `make shell` fails with "port is already
allocated": stop the other devcontainer, app or dev server that uses them first.

## The fake Pixelforge

With `PIXELFORGE_DRIVER=fake` (the default), Pixelforge runs in the app (ADR 0009). The queue
worker moves each generation to `processing` 1 to 3 s after the create, and to `succeeded` 5 to
30 s after that. Each change sends a signed webhook through the real webhook route. The
`image_url` of a succeeded generation is a signed URL of the app that serves a placeholder PNG of
its size, and answers 403 from `image_url_expires_at`, 24 h after the end. A keyword
anywhere in the prompt, in any case, triggers a behaviour:

| Keyword        | Behaviour                                                                                 |
| -------------- | ----------------------------------------------------------------------------------------- |
| `[blocked]`    | The create answers 400 `content_policy_violation`.                                        |
| `[overloaded]` | The create answers 503 `overloaded`.                                                      |
| `[fail]`       | The generation ends `failed` with `generation_failed`.                                    |
| `[succeed]`    | The generation never fails, and no event is duplicated, at random.                        |
| `[slow]`       | The generation ends 60 to 90 s after it starts processing.                                |
| `[duplicate]`  | Each webhook event is delivered twice.                                                    |
| `[reorder]`    | Fake only: after `generation.succeeded`, the `generation.processing` event is sent again. |
| `[lost]`       | Fake only: no webhook event of the generation is delivered; the poll settles it.          |

With `PIXELFORGE_FAKE_RANDOM_FAILURES=true`, about 1 create in 20 answers 503 `overloaded`,
about 1 generation in 20 ends `failed` with `internal_error`, and about 1 webhook event in 20 is
delivered twice.

When the webhook route answers non-2xx, or the call throws, the fake retries the event as the
docs say: 10 s, 30 s, 2 min, 10 min and 15 min after the failed attempt before it, 6 attempts in
all, each with a fresh signature. After the 6th it logs a warning. Each retry is a queued job, so
the queue worker must run. The 10 s delivery timeout of the docs is not modeled: the fake calls
the route in the same process, so a slow answer still counts.

With `PIXELFORGE_FAKE_WEBHOOKS=false`, the fake sends no webhook at all, as the real API does
when it cannot reach the app (no tunnel). Each generation still runs its lifecycle, and
`pixelforge:poll` settles it in the app (ADR 0015).

The fake also answers the request errors of the docs:

| Setting                           | Default | Behaviour                                                                                                           |
| --------------------------------- | ------- | ------------------------------------------------------------------------------------------------------------------- |
| `PIXELFORGE_FAKE_RATE_PER_MINUTE` | `60`    | Calls past it in one UTC minute answer 429 `rate_limit_exceeded` with `Retry-After`. `GET /pricing` is not counted. |
| `PIXELFORGE_FAKE_DAILY_LIMIT`     | `500`   | Creates past it in one UTC day answer 429 `daily_limit_exceeded`. Replays and rejected creates do not count.        |
| `PIXELFORGE_FAKE_REJECT_KEY`      | `false` | `true`: each call answers 401 `invalid_api_key`, as for a revoked key, and logs the error line of the http driver.  |

The minute counter is in the cache store (`CACHE_STORE`), so the web process, the queue worker
and the scheduler share it. A create with an empty prompt or one over 4,000 characters, more than
4 reference images or one that is not an http(s) URL, or metadata over 20 keys or with a value
over 500 characters answers 422 `validation_failed`. A usage range over 92 days answers 422
`date_range_too_long`, and a list cursor that is not a `next_cursor` 422 `validation_failed`.

## The real Pixelforge

With `PIXELFORGE_DRIVER=http`, the app calls the real API with the local key. Pixelforge only
delivers webhooks to public URLs, so the local key has no webhook URL, and there is no tunnel:
local runs settle through the poll only (`php artisan pixelforge:poll`, ADR
[0015](docs/adrs/0015-the-poll-of-stuck-generations.md)).

| Setting                         | Where                | Value                                                                     |
| ------------------------------- | -------------------- | ------------------------------------------------------------------------- |
| `PIXELFORGE_API_KEY`            | `.devcontainer/.env` | The local key. Keep the line in `.env` empty. Never commit a key.         |
| `PIXELFORGE_DRIVER`             | `.env`               | `http` (the default stays `fake`).                                        |
| `PIXELFORGE_WEBHOOK_SECRET`     | `.env`               | Not read by the http driver. Keep the `whsec_` value of `composer setup`. |
| `PIXELFORGE_POLL_EVERY_SECONDS` | `.env`               | `10`                                                                      |
| `PIXELFORGE_POLL_STALE_SECONDS` | `.env`               | `5`                                                                       |
| Webhook URL of the local key    | Pixelforge dashboard | None.                                                                     |

1. Put the local key in `.devcontainer/.env` and run `make rebuild`. The container env wins over
   `.env`, so the app reads the key from there; check it with `test -n "$PIXELFORGE_API_KEY"`.
2. In `.env`, set the driver and the two poll lines (they are commented out in `.env.example`):

    ```dotenv
    PIXELFORGE_DRIVER=http
    PIXELFORGE_POLL_EVERY_SECONDS=10
    PIXELFORGE_POLL_STALE_SECONDS=5
    ```

3. Run `php artisan config:clear`, then `composer run dev`: its scheduler runs the poll. Without
   the scheduler, a generation stays `queued` or `processing`.

A generation settles up to 10 s after it ends at Pixelforge (the next poll), plus up to 2 s for
the page refresh of ADR [0010](docs/adrs/0010-live-status-by-inertia-polling.md). The log shows
no webhook request. The account allows 3 generations queued or processing at once; a 4th submit
waits for a free slot (ADR 0014). Each generation costs real money. The fake prompt keywords
(`[fail]`, `[slow]` and the rest) do nothing on the real API: they are only part of the prompt.

To switch back to the fake, set `PIXELFORGE_DRIVER=fake` and run `php artisan config:clear`.
Drop or comment out the two poll lines to get webhook-speed fake runs with the 60 s defaults.

## Email verification and password reset are off

Production has no mailer, so the app sends no mail. Two Fortify features that need mail are
turned off:

- Email verification: a new user goes straight to the app, with no verify prompt.
- Password reset: the login page has no "Forgot password?" link, and the reset routes are gone.

A user who is logged in can still change their password in the security settings. The
`email_verified_at` column and the `password_reset_tokens` table stay in the schema.

## Deploy notes

- The reviewers' admin login is a second user, apart from the demo user: make it with
  `php artisan app:create-user <email>` (see above), then run `php artisan app:admin <email>`.
  `--revoke` removes admin. No form sets it.
- `composer prod:check` builds and boots the app as production will, without Docker (`--no-dev`, `optimize`,
  `APP_ENV=production`, the http driver) in a throwaway worktree on an empty database; CI runs it.

## Take a page screenshot

Playwright and its headless Chromium are installed globally in the devcontainer. With the app
running, save a screenshot of a page:

```bash
playwright screenshot --browser chromium --full-page http://localhost:8000/login login.png
```

For more steps (log in, click, wait), write a script and point `NODE_PATH` at the global
modules:

```js
// shot.cjs
const { chromium } = require('playwright');

(async () => {
    const [url, path] = process.argv.slice(2);
    const browser = await chromium.launch();
    const page = await browser.newPage({
        viewport: { width: 1280, height: 800 },
    });
    await page.goto(url, { waitUntil: 'networkidle' });
    await page.screenshot({ path, fullPage: true });
    await browser.close();
})();
```

The script is CommonJS: `NODE_PATH` works for `require`, and the ES module loader ignores it.

```bash
NODE_PATH="$(npm root -g)" node shot.cjs http://localhost:8000/login login.png
```

## Submitting a generation

`POST /generations` saves a `pending` generation with a server-side estimate and redirects to the
history. A queued job (`App\Jobs\SubmitGeneration`) then sends it to Pixelforge, with the id of
the row as the `Idempotency-Key`, so a retry or a resend never creates a second generation. Run a
queue worker (`composer run dev` starts one), or the generation stays `pending`.

- A rate limit, a slot limit, an overload, a timeout or an unknown 5xx is retried with the
  backoff of ADR [0012](docs/adrs/0012-the-retry-policy-of-a-failed-pixelforge-call.md), 5
  attempts by default.
- The daily limit (`daily_limit_exceeded`) is a rejection, not a delay: the job does not wait
  for midnight UTC. The user submits again after 00:00 UTC.
- When the attempts run out, the job gives up by what the last answer proves (ADR
  [0008](docs/adrs/0008-pixelforge-errors-retries-and-limits.md)). After a rate limit, a slot limit
  or an overload, Pixelforge created nothing, and the generation is `rejected` as "busy". After a
  timeout or an unknown 5xx, Pixelforge may have created it: it stays `pending`, for a resend
  with the same key.

## Deploy

Production is one VPS for the review month, deleted after grading (ADR
[0001](docs/adrs/0001-the-stack-and-the-deploy-target.md)). `compose.prod.yaml` runs the app
(FrankenPHP, with https from its built-in Caddy), the queue worker, the scheduler and Postgres 19
from one image. The CI job `prod-stack` (`scripts/prod-stack-check`) builds and boots the same stack
on each push.

1. Create an Ubuntu instance with at least 2 GB of RAM and your SSH key, and paste
   `deploy/cloud-init.yaml` into its user data (cloud-init) field. It installs Docker, turns on the
   firewall (22, 80, 443), adds swap, and clones the repo into `/srv/app` with a `.env` to fill in.
2. Point a hostname at the instance, or use the provider's hostname for it.
3. SSH in and fill in `/srv/app/.env` (its comments say how to make each value). Leave the
   Pixelforge key and secret empty until the production key exists.
4. Start it: `cd /srv/app && make prod-up`. The app runs the migrations before it serves.
5. Make the demo login: `make prod-user EMAIL=<email>`.

On the box (`sudo apt install -y make` if cloud-init did not run):

| Target                                               | Does                                                  |
| ---------------------------------------------------- | ----------------------------------------------------- |
| `make prod-deploy`                                   | `git pull`, then rebuild and restart                  |
| `make prod-up`                                       | rebuild and restart, e.g. after a `.env` change       |
| `make prod-ps` / `make prod-down`                    | the services and their state / stop them (data stays) |
| `make prod-logs [S=worker]`                          | follow the logs of all services, or one               |
| `make prod-restart [S=worker]`                       | restart without a rebuild                             |
| `make prod-shell` / `make prod-tinker`               | a shell / tinker in the app container                 |
| `make prod-artisan A="migrate:status"`               | any artisan command                                   |
| `make prod-user EMAIL=…` / `make prod-admin EMAIL=…` | make a login / make a user an admin                   | The Pixelforge webhook URL is |
| `APP_URL` + `/webhooks/pixelforge`.                  |

## Tests

```bash
php artisan test
```
