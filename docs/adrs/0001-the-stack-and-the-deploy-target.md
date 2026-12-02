# 0001. The stack and the deploy target

Status: accepted
Date: 2026-12-01

## Context

Users hold a balance and pay for each generation through the Pixelforge API. Charging money needs row locks and unique indexes against a double charge. Some work must not block a request, and some runs on a timer.

## Decision

- Laravel 13 with the Vue starter kit: Inertia 3, Vue, TypeScript, Tailwind, Fortify auth (as shipped) and Wayfinder. PHP 8.4. Tests in Pest 5.
- Postgres in dev, CI and production: row locks (`SELECT ... FOR UPDATE`), unique indexes and transactional DDL.
- Production is one VPS with Docker Compose (`compose.prod.yaml`) for the review month; the VPS is deleted after grading. One image runs four services: the app (FrankenPHP, whose Caddy gets the https certificate), the queue worker (`queue:work database`), the scheduler (`schedule:work`) and Postgres 19. `deploy/cloud-init.yaml` provisions the box (Docker, firewall, swap, repo). A deploy is `git pull` and `docker compose up -d --build`; the app migrates before it serves. The CI job `prod-stack` builds and boots the same stack on each push. No backups, monitoring or deploy pipeline.
- The app trusts the proxy headers of any peer (`trustProxies(at: '*')` in `bootstrap/app.php`). It is not needed for https on the VPS, but `scripts/prod-check` checks https behind `X-Forwarded-Proto`, so it stays. Caveat: with no proxy in front, `request->ip()` is the leftmost `X-Forwarded-For` entry, which the client sets, so the IP part of the `login` and `passkeys` throttle keys can be dodged. The email part of the login key still limits each account.

Rejected options:

- A separate SPA with a JSON API: a second app and an API to keep in sync.
- Laravel 12: its only Vue kit (v1.0.x, Feb 2025) is unmaintained ([installer changelog](https://github.com/laravel/installer/blob/master/CHANGELOG.md), [13.x starter kits](https://laravel.com/docs/13.x/starter-kits.md), [Packagist](https://packagist.org/packages/laravel/vue-starter-kit)).
- SQLite: no row locks, and a different engine from production.
- MySQL: DDL is not transactional, so a failed migration leaves a partial schema.
- Laravel Cloud (suggested by the brief): the always-on database it needs (the worker polls the jobs table) costs about $19 a month on its own; a free external Postgres adds a second provider and a pooler.
- A VPS with Forge or bare systemd units: Forge is paid, and hand-made units are server work.

## Consequences

- No SQLite anywhere. The test suite fails on another driver.
- The money code relies on Postgres row locks and unique indexes.
- Work that must not block a request runs on the queue worker. Timed work runs in the scheduler.

## Related

- [0002](0002-money-is-an-integer-count-of-nanodollars.md): money in `bigint` columns, with a unique index against a double charge.
- [0003](0003-each-worktree-has-its-own-databases.md): one Postgres database per worktree in dev.
