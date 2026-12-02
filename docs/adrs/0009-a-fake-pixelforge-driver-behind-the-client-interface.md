# 0009. A fake Pixelforge driver behind the client interface

Status: accepted
Date: 2026-12-01

## Context

A run against the real API needs a Pixelforge account, an API key and a public tunnel for webhooks. A grader clicking through the app has none of these, and neither does CI for the e2e browser test.

## Decision

The `Pixelforge` client is one interface with two drivers, chosen by `PIXELFORGE_DRIVER`: `http` (`HttpPixelforge`, the real API) and `fake` (`FakePixelforge`, in the app).

- Callers cannot tell them apart. For an error, the fake throws the same `PixelforgeRequestFailed` as `HttpPixelforge` would.
- The fake follows the [Pixelforge docs](https://pixelforge.promptedit.dev/docs): async lifecycle, usage ranges, prompt keywords, concurrency limit and idempotency replay. The only fake-only keywords are `[reorder]` and `[lost]` ([0020](0020-the-fake-can-lose-webhooks.md)).
- The fake sends a webhook for each status change, signed with `PIXELFORGE_WEBHOOK_SECRET` in the documented format. It passes the request to the app's HTTP kernel at the real webhook route, so the real middleware and controller run.
- The binding refuses the `fake` driver in `production`.
- Client tests still use `Http::fake()` with `Http::preventStrayRequests()`. The fake driver does not replace them.

Rejected options:

- Real API only: a grader needs an account, a key and a tunnel.
- Recorded fixtures: the async lifecycle and webhooks do not run.
- A stand-alone mock server: a second process to run and sign webhooks from.

## Consequences

- An API change changes both drivers.
- A real end-to-end run on `http` stays a manual check.
