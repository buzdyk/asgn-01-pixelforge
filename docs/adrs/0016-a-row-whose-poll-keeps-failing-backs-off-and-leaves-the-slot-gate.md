# 0016. A row whose poll keeps failing backs off and leaves the slot gate

Status: accepted
Date: 2026-12-01

## Context

The poll of [0015](0015-the-poll-of-stuck-generations.md) fetches each `queued` or `processing` row with no update for `stale_seconds`. When the GET or `GenerationSync::apply` always fails for a row (a 404, an unknown generation, a snapshot that does not map), the row keeps its `updated_at`. It is selected again each minute, ahead of newer stale rows, and logs a warning each time. Three such rows fill the local slot gate of [0014](0014-a-full-slot-limit-is-a-wait-with-its-own-budget.md) for good. Ten or more take every GET of a run, so other stale rows are never polled.

## Decision

- A backoff for each row. A failed poll of a row, other than a 429 `rate_limit_exceeded`, sets `poll_failing_since` (when it is not set yet) and `poll_next_at = now + clamp(now - poll_failing_since, stale_seconds, max_backoff_seconds)`. The gap thus starts at `stale_seconds` and about doubles from one poll to the next, up to `max_backoff_seconds` (3600). The select of a run leaves out a row whose `poll_next_at` is in the future, so a row in backoff never takes the place of another stale row in the batch. An `apply` that succeeds sets both columns back to null.
- The order of the select. Rows with no backoff (`poll_failing_since` null) come first, then the oldest `updated_at`. A row whose backoff is due only takes what is left of the batch.
- The status and `updated_at` of the row do not change. A generation that exists at Pixelforge stays open for a webhook or a later poll, and is charged when it ends ([0008](0008-pixelforge-errors-retries-and-limits.md)).
- Out of the gate. A row with `poll_failing_since` at least `give_up_seconds` (600) ago does not count in the local slot gate. For such a row, a failed poll of the row logs an error, not a warning.
- The 429 `concurrency_limit_exceeded` of Pixelforge stays the authority. When a given-up row still holds a slot at Pixelforge, a create gets the 429 and the submit waits for a slot as in ADR 0014.
- A 429 `rate_limit_exceeded` stops the run as in ADR 0015 and does not change the poll columns.

Rejected options:

- A terminal state for such a row: a generation that exists at Pixelforge could end with no charge.
- A count of failures with no backoff: the row still takes a GET of each run.
- A fixed gap: a short one keeps the noise and the GETs, a long one delays a row whose error is brief.

## Consequences

- A row whose error is brief is polled again after `stale_seconds`, and a row whose error stays costs one GET per `max_backoff_seconds`.
- The local gate can let a create through while Pixelforge still counts a given-up row. That create gets the 429 and spends one request of the rate limit.
- The poll columns of a row that a webhook settles stay set. Nothing reads them on a terminal row.
- A value below 1 of `give_up_seconds` or `max_backoff_seconds` is refused.
- A change of a default is a change of this ADR.

## Related

- [0008](0008-pixelforge-errors-retries-and-limits.md): no charge lost for work done.
- [0014](0014-a-full-slot-limit-is-a-wait-with-its-own-budget.md): the local gate.
- [0015](0015-the-poll-of-stuck-generations.md): the poll and its batch.
- ASGN-71.
