# 0016. A row whose poll keeps failing backs off and leaves the slot gate

Status: accepted
Date: 2026-12-01

## Context

When the poll of [0015](0015-the-poll-of-stuck-generations.md) always fails for a row (a 404, an unknown generation, an unmappable snapshot), the row keeps its `updated_at`, is selected first every minute, and logs a warning each time. Three such rows fill the local gate of [0014](0014-a-full-slot-limit-is-a-wait-with-its-own-budget.md) for good; ten take every GET of a run.

## Decision

- Per-row backoff. A failed poll (other than a 429 `rate_limit_exceeded`) sets `poll_failing_since` if unset, and `poll_next_at = now + clamp(now - poll_failing_since, stale_seconds, max_backoff_seconds)` (default 3600). The gap roughly doubles each time. Rows with `poll_next_at` in the future are not selected. A successful `apply` clears both columns.
- Order. Rows with no backoff come first, then oldest `updated_at`. Due backoff rows take what is left of the batch.
- The row's status and `updated_at` do not change, so a generation that exists at Pixelforge can still settle and be charged ([0008](0008-pixelforge-errors-retries-and-limits.md)).
- Out of the gate. A row with `poll_failing_since` at least `give_up_seconds` (600) ago does not count in the local gate, and its failed polls log an error instead of a warning.
- The Pixelforge 429 `concurrency_limit_exceeded` stays the authority: if a given-up row still holds a slot there, a create waits as in 0014.
- A 429 `rate_limit_exceeded` stops the run as in 0015 and leaves the poll columns alone.

Rejected options:

- Make the row terminal: a generation that exists at Pixelforge could end uncharged.
- A fixed gap: short keeps the noise and GETs, long delays a brief error.

## Consequences

- A briefly failing row is polled again after `stale_seconds`; a persistently failing one costs one GET per `max_backoff_seconds`.
- The local gate can let a create through while Pixelforge still counts a given-up row; that create gets a 429 and spends one request.
- Poll columns stay set on a row a webhook settles; nothing reads them on a terminal row.
- `give_up_seconds` or `max_backoff_seconds` below 1 is refused. Changing a default is a change of this ADR.
