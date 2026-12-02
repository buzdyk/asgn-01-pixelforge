# 0014. A full slot limit is a wait with its own budget

Status: accepted
Date: 2026-12-01

> [0016](0016-a-row-whose-poll-keeps-failing-backs-off-and-leaves-the-slot-gate.md): a row whose poll has failed for `give_up_seconds` does not count in the local gate.

## Context

The account allows 3 generations queued or processing at once and 60 requests per minute ([0008](0008-pixelforge-errors-retries-and-limits.md)). If a full slot limit used the error budget, a fourth quick submit could end `rejected`. A create sent while all slots are full gets a 429 and spends a request.

## Decision

- A slot wait. A 429 `concurrency_limit_exceeded`, or a closed local gate, is a wait, not an error. The row stays `pending`. `generations.waiting_since` records the start of its first wait, and History shows "Waiting for a free slot" while it is set on a `pending` row.
- The local gate. Before a create, the job counts our `queued` and `processing` rows, plus `pending` rows waiting ahead of it (earlier `waiting_since`, id breaks ties, still within the time limit; no `waiting_since` is behind every wait). At `services.pixelforge.slot_wait.limit` (3) or more, it sends nothing and waits. So a freed slot goes to the oldest wait. The 429 stays the authority.
- Delay: `max(min(retryAfter ?? 5, max_retry_after_seconds), random_int(5, 10))` seconds, with the clamp of [0012](0012-the-retry-policy-of-a-failed-pixelforge-call.md).
- Separate budget. A slot wait dispatches a fresh delayed job carrying the error attempts so far. The retry policy sees only error attempts, and queue `tries` stays the error budget, so neither ends a slot wait. On the sync queue (which ignores delays), the job is released instead, which ends it.
- Time limit: `services.pixelforge.slot_wait.max_seconds`, 600 s after `waiting_since`. A slot wait after that rejects the row as "busy" with code `concurrency_limit_exceeded` and releases the full hold ([0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md)). If a create had an unknown outcome, the row stays `pending` for a resend with the same key.

Rejected options:

- Slot waits in the error budget: a fourth quick submit fails.
- Only the 429, no local gate: waiting jobs spend the request budget.
- A Redis counter or lock: a new service for a count the database has.
- No time limit: a stuck slot leaves the row waiting forever.

## Consequences

- Any job that calls Pixelforge and can meet a full slot limit uses this wait, not the retry policy.
- The gate trusts our status columns. A row left `queued` or `processing` by a lost webhook holds a local slot until the poll moves it ([0015](0015-the-poll-of-stuck-generations.md)).
- A waiting row whose job died keeps its place until its time limit, delaying later rows by up to `max_seconds`.
- Each waiting row runs both counts every 5 to 10 s, served by the `status` prefix of the `(status, updated_at)` index.
- A resend of a `pending` row starts a fresh job with no error attempts; `waiting_since` stays.
- Changing a default is a change of this ADR.
