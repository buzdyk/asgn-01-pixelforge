# 0015. The poll of stuck generations

Status: accepted
Date: 2026-12-01

> [0016](0016-a-row-whose-poll-keeps-failing-backs-off-and-leaves-the-slot-gate.md): a row whose poll keeps failing backs off and leaves the local gate after `give_up_seconds`.

## Context

Webhooks are not guaranteed ([Pixelforge docs](https://pixelforge.promptedit.dev/docs)). A lost webhook leaves a row `queued` or `processing`, holding a slot of the local gate ([0014](0014-a-full-slot-limit-is-a-wait-with-its-own-budget.md)). A dead submit job leaves a row `pending` with no job. The account allows 60 requests per minute, and Pixelforge keeps idempotency keys forever.

## Decision

`pixelforge:poll` runs every `every_seconds`, on one server, without overlap; the overlap lock expires after 5 minutes. Settings are in `services.pixelforge.poll.*`. `every_seconds` is 60, or one of 1, 2, 5, 10, 15, 20, 30 for a local run with no webhooks; other values are refused.

- Stale row. A `queued` or `processing` row not updated for `stale_seconds` (60) is fetched with `GET /v1/generations/{id}` and passed to `GenerationSync::apply`. A no-change snapshot writes nothing, so the row is polled again next run.
- Dead row. A `pending` row not updated for `dead_pending_seconds` (660) has no live job. The command touches it and dispatches `SubmitGeneration` again with the same id and key. A resend replays and never creates a second generation, so resends are uncapped.
- Batch cap. At most `batch` (10) GETs and `batch` resends per run, oldest `updated_at` first. A 429 `rate_limit_exceeded` stops the run's GETs; other per-row errors are logged and the run goes on.
- `SubmitGeneration` touches the row before each `release()` and each slot wait. The longest gap of a live job is one delay (at most the largest of `retry.max_retry_after_seconds` (600), `retry.cap_seconds` (120) and the 10 s slot-wait jitter; see [0012](0012-the-retry-policy-of-a-failed-pixelforge-call.md)) plus queue pickup and one create call (up to 20 s of timeouts). `dead_pending_seconds` must exceed that; the default leaves a 60 s margin. Values below 1 are refused.

Rejected options:

- The list call `GET /v1/generations?status=...`: a lost-webhook row is usually finished, so a status filter misses it, and the newest-first list needs paging.
- A dead threshold under 600 s: a job in a long `Retry-After` looks dead and the row gets two job chains.

## Consequences

- A lost webhook frees its local slot within about `stale_seconds` plus `every_seconds`.
- A poll and a webhook for one row both lock it in `apply`: one charge, no status moving back ([0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md)).
- With defaults, the poll uses at most 10 of the 60 requests per minute.
- A new `release()` in a job that submits a row must touch the row first.
- Changing a default is a change of this ADR.
