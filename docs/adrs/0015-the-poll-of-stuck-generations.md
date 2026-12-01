# 0015. The poll of stuck generations

Status: accepted
Date: 2026-12-01

> [0016](0016-a-row-whose-poll-keeps-failing-backs-off-and-leaves-the-slot-gate.md) changes the slot consequence: a row whose poll keeps failing backs off and leaves the local gate after `give_up_seconds`.

## Context

Webhook delivery is not guaranteed ([Pixelforge docs](https://pixelforge.promptedit.dev/docs)). ADR [0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md) adds a scheduled poll for this case and leaves its limits open. A lost webhook leaves a row `queued` or `processing`, and that row holds a slot of the local gate of ADR [0014](0014-a-full-slot-limit-is-a-wait-with-its-own-budget.md). A submit job that dies leaves a row `pending` with no job. The account allows 60 requests per minute ([0008](0008-pixelforge-errors-retries-and-limits.md)), and Pixelforge keeps idempotency keys with no end.

## Decision

The command `pixelforge:poll` runs every `every_seconds` (each minute by default), on one server, with no overlap. Its overlap lock expires after 5 minutes, so a run that is killed does not stop the poll for a day. Its limits are in `services.pixelforge.poll.*`.

`every_seconds` is 60 by default, or one of 1, 2, 5, 10, 15, 20 and 30 for a local run with no webhooks. Any other value is refused when the schedule is defined.

- A stale row. A `queued` or `processing` row with no update for `stale_seconds` (60) is fetched with `GET /v1/generations/{id}`, one call for each row. The result goes to `GenerationSync::apply`, as a webhook does. A snapshot with no change writes nothing, so the next run polls the row again.
- A dead row. A `pending` row with no update for `dead_pending_seconds` (660) has no live job. The command touches the row and sends `SubmitGeneration` again with the same id, so with the same key. A resend replays the same generation and never creates a second one, so resends have no cap.
- The batch cap. A run sends at most `batch` (10) GETs and at most `batch` resends, the oldest `updated_at` first. A 429 `rate_limit_exceeded` stops the GETs of the run. Another error of one row is logged, and the run goes on.
- Every release touches the row. `SubmitGeneration` touches the row before each `release()` and each slot wait. The longest gap with no update of a row that has a live job is thus one delay, plus the queue pickup and one create call. The delay is at most the largest of `retry.max_retry_after_seconds` (600), `retry.cap_seconds` (120) and the 10 s top of a slot-wait jitter, since the jitter of an error retry reaches `retry.cap_seconds` and the jitter of a slot wait reaches 10 s. `dead_pending_seconds` must be more than that delay; the 60 s margin of the default 660 covers the pickup and the create call (its connect and request timeouts add up to 20 s). A value below 1 is refused.

Rejected options:

- The list call `GET /v1/generations?status=...`: a row of a lost webhook is mostly finished at Pixelforge, so a status filter does not show it, and the newest-first list needs pages to find it.
- A dead threshold under 600 s: a job in a long `Retry-After` release looks dead, and the row gets two job chains.
- A touch only on slot waits: four error retries can wait 2400 s with no update.

## Consequences

- A lost webhook frees its local slot within about `stale_seconds` plus `every_seconds`.
- A poll and a webhook for one row both lock the row in `apply`. The row is charged once, and its status never moves back (ADR 0007).
- With the defaults, the poll uses at most 10 of the 60 requests per minute.
- A new `release()` in a job that submits a row must touch the row first.
- A change of a default is a change of this ADR.

## Related

- [0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md): the sync service and the poll.
- [0012](0012-the-retry-policy-of-a-failed-pixelforge-call.md): the `Retry-After` clamp of 600 s.
- [0014](0014-a-full-slot-limit-is-a-wait-with-its-own-budget.md): the local gate and the slot wait.
