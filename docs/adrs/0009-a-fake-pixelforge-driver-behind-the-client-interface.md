# 0009. A fake Pixelforge driver behind the client interface

Status: accepted
Date: 2026-12-01

[0020](0020-the-fake-can-lose-webhooks.md) adds a second fake-only keyword, `[lost]`, and a switch that sends no webhook.

## Context

The app sends each generation to Pixelforge and gets the status changes as signed webhooks. A run against the real API needs a Pixelforge account, an API key and a public tunnel for the webhooks. A grader who clicks through the app does not have these. The e2e browser test (ASGN-43) runs in CI, which cannot have them either.

## Decision

The `Pixelforge` client is one interface with two drivers. `PIXELFORGE_DRIVER` selects the driver:

- `http`: `HttpPixelforge`, the real API.
- `fake`: `FakePixelforge`, which runs in the app (ASGN-63, ASGN-64).

Callers cannot tell the two drivers apart. For an error, the fake throws the same `PixelforgeRequestFailed` that `HttpPixelforge` throws for the same answer.

The fake follows the Pixelforge docs (https://pixelforge.promptedit.dev/docs): the async lifecycle, the usage ranges, the prompt keywords, the concurrency limit and the idempotency replay. `[reorder]` is the one keyword that exists only in the fake.

The fake sends a webhook for each status change. It signs the webhook with `PIXELFORGE_WEBHOOK_SECRET` in the documented format. It does not send the webhook over the network with `Http::`. It passes the request to the HTTP kernel of the app at the real webhook route. Thus the real signature middleware and the real controller run for each event.

The fake never runs in production. The binding refuses the `fake` driver when the environment is `production`.

The tests of the client use `Http::fake()` with `Http::preventStrayRequests()` at the level of the client, as the stack rules of the team require. The fake driver is for a run of the app and for the e2e test. It does not replace the tests of the client.

Rejected options:

- The real API only: a grader needs an account, a key and a tunnel for the webhooks.
- Recorded fixtures only: the async lifecycle and the webhooks do not run.
- A stand-alone mock server: it is a second process to run and to sign webhooks from. The fake in the app needs nothing more than the queue worker.

## Consequences

- The fake must follow the docs. A change in the API changes both drivers.
- Each run on the fake sends its webhooks through the real route, middleware and controller.
- A real end-to-end run on `http` stays a manual check (ASGN-8).
