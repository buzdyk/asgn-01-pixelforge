# 0001. The stack and the deploy target

Status: accepted
Date: 2026-12-01

## Context

Pixelforge is an assessment app: users hold a balance and pay for each generation through the Pixelforge API. The app charges money, so it needs row locks and unique indexes to stop a double charge. Some work, such as a call to the provider, must not block a request, and some work runs on a timer. The brief names no framework version and suggests Laravel Cloud for the deploy.

## Decision

The app runs on Laravel 13 with the Laravel Vue starter kit: Inertia 3, Vue, TypeScript, Tailwind, Fortify auth and Wayfinder. It runs on PHP 8.4 and Postgres, and its tests use Pest 5. It deploys to one VPS with Docker Compose (`compose.prod.yaml`) for the review month, and the VPS is deleted after grading.

- Inertia with Vue. The server owns routing and auth, and Vue renders the pages.
- Auth. The starter kit auth (Fortify) as shipped.
- Laravel 13. The version that `laravel new --vue` installs.
- Postgres in dev, CI and production. One engine everywhere, with row locks (`SELECT ... FOR UPDATE`), unique indexes and transactional DDL.
- Pest for tests.
- One VPS with Docker Compose. One image runs four services: the app (FrankenPHP, whose built-in Caddy gets the https certificate), the queue worker (`queue:work database`), the scheduler (`schedule:work`) and Postgres 19. A cloud-init file (`deploy/cloud-init.yaml`) provisions the box: Docker, a firewall, swap and the repo. A deploy is `git pull` and `docker compose up -d --build`, and the app runs the migrations before it serves. The CI job `prod-stack` builds and boots the same stack on each push, so a production problem shows in CI first. The box lives about a month, so there are no backups, no monitoring and no deploy pipeline.

The app trusts the proxy headers of any peer: `$middleware->trustProxies(at: '*')` in `bootstrap/app.php`. It came with the Laravel Cloud plan, where a load balancer sits in front. On the VPS nothing sits in front: Caddy serves https in the app container itself, and FrankenPHP reports the https scheme directly, so the trust is not needed for https URLs. `scripts/prod-check` still checks https behind `X-Forwarded-Proto`, so the call stays for the review month. The caveat, now without a proxy to overwrite the header: `request->ip()` is the leftmost `X-Forwarded-For` entry, which a client sets, so the IP part of the `login` and `passkeys` throttle keys can be dodged. The email part of the login key still limits each account.

Rejected options:

- A separate SPA with a JSON API: it needs a second app and an API layer kept in sync with the server, while with Inertia the server owns routing and auth.
- Custom auth or a third-party auth provider: the assessment does not test auth.
- Laravel 12: the only Laravel 12 Vue kit (v1.0.x, Feb 2025) is unmaintained ([installer changelog](https://github.com/laravel/installer/blob/master/CHANGELOG.md), [13.x starter kits](https://laravel.com/docs/13.x/starter-kits.md), [Packagist](https://packagist.org/packages/laravel/vue-starter-kit)).
- SQLite: it has no row locks, and the engine would differ from production.
- MySQL: its DDL is not transactional, so a migration that fails halfway leaves a partial schema, where Postgres rolls it back.
- Plain PHPUnit: the starter kit ships Pest tests.
- Laravel Cloud, which the assessment suggests: it runs the worker and the scheduler without setup, but the app needs a database that never sleeps (the worker polls the jobs table every few seconds), and the Cloud Postgres cluster alone quoted about $19 a month, for an app that lives a month. A free external Postgres would add a second provider and a connection pooler.
- A VPS with Forge or bare systemd units: Forge is a paid service, and hand-made units are server work. Compose puts the worker and the scheduler in the same file as the app.

## Consequences

- No SQLite anywhere. The test suite fails on another driver.
- The money code relies on Postgres row locks and unique indexes.
- Work that must not block a request runs on the queue worker. Timed work runs in the scheduler.

## Related

- [0002](0002-money-is-an-integer-count-of-nanodollars.md): money in `bigint` columns, with a unique index against a double charge, on Postgres.
- [0003](0003-each-worktree-has-its-own-databases.md): one Postgres database per worktree in dev.
