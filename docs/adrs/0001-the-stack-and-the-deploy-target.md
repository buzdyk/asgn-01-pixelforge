# 0001. The stack and the deploy target

Status: accepted
Date: 2026-12-01

## Context

Pixelforge is an assessment app: users hold a balance and pay for each generation through the Pixelforge API. The app charges money, so it needs row locks and unique indexes to stop a double charge. Some work, such as a call to the provider, must not block a request, and some work runs on a timer. The brief names no framework version and suggests Laravel Cloud for the deploy.

## Decision

The app runs on Laravel 13 with the Laravel Vue starter kit: Inertia 3, Vue, TypeScript, Tailwind, Fortify auth and Wayfinder. It runs on PHP 8.4 and Postgres, and its tests use Pest 5. It deploys to Laravel Cloud, with a managed queue worker and a managed scheduler.

- Inertia with Vue. The server owns routing and auth, and Vue renders the pages.
- Auth. The starter kit auth (Fortify) as shipped.
- Laravel 13. The version that `laravel new --vue` installs.
- Postgres in dev, CI and production. One engine everywhere, with row locks (`SELECT ... FOR UPDATE`), unique indexes and transactional DDL.
- Pest for tests.
- Laravel Cloud. It runs the web app, the queue worker and the scheduler without server setup.

Behind Cloud, the app trusts the proxy headers of any peer: `$middleware->trustProxies(at: '*')` in `bootstrap/app.php`, so `url()`, redirects and asset URLs are https behind Cloud's load balancer. Cloud publishes no inbound proxy range to list instead; its listed IPs are outbound only ([network](https://laravel.com/cloud/docs/network.md)). The app is reachable only through Cloud's edge. Laravel 13 would trust `*` on Cloud anyway, through the undocumented `laravel_cloud()` ([laravel/framework#61607](https://github.com/laravel/framework/issues/61607)); the explicit call does not depend on it. The caveat: with `*`, `request->ip()` is the leftmost `X-Forwarded-For` entry, which a client sets, so the IP part of the `login` and `passkeys` throttle keys can be dodged. The email part of the login key still limits each account.

Rejected options:

- A separate SPA with a JSON API: it needs a second app and an API layer kept in sync with the server, while with Inertia the server owns routing and auth.
- Custom auth or a third-party auth provider: the assessment does not test auth.
- Laravel 12: the only Laravel 12 Vue kit (v1.0.x, Feb 2025) is unmaintained ([installer changelog](https://github.com/laravel/installer/blob/master/CHANGELOG.md), [13.x starter kits](https://laravel.com/docs/13.x/starter-kits.md), [Packagist](https://packagist.org/packages/laravel/vue-starter-kit)).
- SQLite: it has no row locks, and the engine would differ from production.
- MySQL: its DDL is not transactional, so a migration that fails halfway leaves a partial schema, where Postgres rolls it back.
- Plain PHPUnit: the starter kit ships Pest tests.
- A VPS (Forge or self-managed): it needs server work for the worker and the cron.
- Another PaaS: Laravel Cloud is what the assessment suggests, and it runs both processes without setup.

## Consequences

- No SQLite anywhere. The test suite fails on another driver.
- The money code relies on Postgres row locks and unique indexes.
- Work that must not block a request runs on the queue worker. Timed work runs in the scheduler.

## Related

- [0002](0002-money-is-an-integer-count-of-nanodollars.md): money in `bigint` columns, with a unique index against a double charge, on Postgres.
- [0003](0003-each-worktree-has-its-own-databases.md): one Postgres database per worktree in dev.
