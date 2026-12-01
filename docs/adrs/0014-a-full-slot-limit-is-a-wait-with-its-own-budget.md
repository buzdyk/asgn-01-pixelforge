# 0014. A full slot limit is a wait with its own budget

Status: accepted
Date: 2026-12-01

> [0016](0016-a-row-whose-poll-keeps-failing-backs-off-and-leaves-the-slot-gate.md) changes the local gate: a row whose poll has failed for `give_up_seconds` does not count in it.

## Context

The Pixelforge account allows 3 generations queued or processing at once, for all keys together, and 60 requests per minute ([0008](0008-pixelforge-errors-retries-and-limits.md)). ADR 0008 makes a full slot limit a state of the row, with its own time limit, and leaves the value open. ADR [0012](0012-the-retry-policy-of-a-failed-pixelforge-call.md) sends `concurrency_limit_exceeded` through the error budget of the retry policy until this decision. With that budget, a fourth quick submit can end `rejected` as "busy". A job that sends a create while all slots are full gets a 429 and spends a request of the shared rate limit.

## Decision

- A slot wait. The submit job treats two cases as a wait for a free slot, not as an error: a 429 `concurrency_limit_exceeded`, and the local gate below. The row stays `pending`. `generations.waiting_since` records the start of the first wait of the row, and the History page shows "Waiting for a free slot" while the row is `pending` with that column set.
- The local gate. Before a create, the job counts our own rows with status `queued` or `processing`. It adds the `pending` rows that wait ahead of its own: their `waiting_since` is earlier (the id breaks a tie) and still within the time limit below; a row with no `waiting_since` is behind every wait. At `services.pixelforge.slot_wait.limit` (3) or more, the job sends no request and waits. So a freed slot goes to the oldest wait, not to a new submit that checks the gate before the waiting jobs recheck it. The 429 stays the authority: our rows can lag Pixelforge, and a create that passes the gate can still get the 429.
- The delay of a slot wait: `max(min(retryAfter ?? 5, max_retry_after_seconds), random_int(5, 10))` seconds. `Retry-After` is a minimum, with the clamp of ADR 0012. The jitter keeps waiting jobs out of step.
- A separate budget. A slot wait starts a fresh job with a delay, and the new job carries the error attempts so far. The retry policy gets the error attempts only, and the queue `tries` of a job stays the error budget, so neither one ends a slot wait. The sync queue ignores a delay and would run the fresh job inside the current one, so there the job is released instead, which ends it.
- The time limit: `services.pixelforge.slot_wait.max_seconds`, 600 seconds after `waiting_since`. When a slot wait comes after that time, the row is rejected with the "busy" message and the code `concurrency_limit_exceeded`, and the full hold is released ([0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md)). When a create of the row had an unknown outcome, the row stays `pending` for a resend with the same key (ADR 0008, ASGN-24).

Rejected options:

- Slot waits in the error budget: a fourth quick submit uses up the budget and fails.
- No local gate, only the 429: waiting jobs spend the 60 requests per minute of the account.
- A shared counter or a lock in Redis: a new service for a count that the database already has.
- A wait with no time limit: a stuck slot leaves the row in "waiting" with no end.
- A counter of error attempts on the row: a column for a number that lives only while the job lives.

## Consequences

- A job that calls Pixelforge and can meet a full slot limit uses this wait, not the retry policy, for that case.
- The local gate trusts our status columns. A row that stays `queued` or `processing` after its end at Pixelforge (a lost webhook) holds a local slot until the reconcile of ASGN-24 moves it.
- A waiting row whose job died holds its place ahead of later rows until its time limit ends, so it can delay them by up to `max_seconds`.
- Each waiting row reads the count of in-flight rows and of the waits ahead each 5 to 10 seconds. The `status` prefix of the `(status, updated_at)` index of `generations` serves both counts.
- A resend of a `pending` row (ASGN-24) starts a fresh job with no error attempts, and the wait start of the row stays.
- A change of a default is a change of this ADR.

## Related

- [0008](0008-pixelforge-errors-retries-and-limits.md): the slot limit as a state, and the give-up rule.
- [0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md): the hold and its release.
- [0012](0012-the-retry-policy-of-a-failed-pixelforge-call.md): the error budget and the `Retry-After` clamp.
- ASGN-22, ASGN-24: the slot wait, and the resend of `pending` rows.
