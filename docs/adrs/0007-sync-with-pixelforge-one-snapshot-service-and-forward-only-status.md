# 0007. Sync with Pixelforge: one snapshot service and forward-only status

Status: accepted
Date: 2026-12-01

## Context

The create response, webhooks and polls all report a generation's state. Webhooks are at least once and can come out of order, before the create response, or not at all ([Pixelforge docs](https://pixelforge.promptedit.dev/docs)). A status change can start a charge, so disagreeing writers could charge twice or move a status back.

## Decision

- One sync service is the only code that writes `status` or inserts a charge. `apply(snapshot)` takes provider data from any source. `reject(generation, reason)` moves `pending → rejected`. Both lock the row in one transaction and use one transition check.
- Forward only: `pending → queued → processing → succeeded | failed`, steps may be skipped. `rejected` comes only from `pending`. `succeeded`, `failed` and `rejected` are terminal. The same status or an older snapshot changes nothing.
- Save first. The row is saved as `pending` before the call. Its UUID is the `Idempotency-Key` and `metadata.local_id`, so a retry replays the same generation and an early webhook finds its row. A row becomes `rejected` only when Pixelforge surely created nothing; after a timeout it stays `pending`.
- Webhooks are HMAC-verified over the timestamp and raw body before anything reads the body, then deduplicated by event ID with a unique index in the same transaction as the apply.
- A scheduled poll reconciles non-terminal rows through the same service and resends dead `pending` rows with the same key ([0015](0015-the-poll-of-stuck-generations.md)).

Rejected options:

- Webhooks only: a lost event leaves a generation stuck.
- Polling only: slow, and it uses the 60 req/min limit.

## Consequences

- A status write or charge outside the sync service is a defect.
- A new source of provider data calls `apply`.
- The unique charge per generation stops a double charge; the event dedupe is a second net.
- A local rejection and a late snapshot both lock the row, so the first wins and the transition check refuses the other.

## Related

- [0005](0005-what-the-user-pays.md): the charge model.
- [0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md): the ledger.
- [0001](0001-the-stack-and-the-deploy-target.md): Postgres row locks and unique indexes, the queue worker and the scheduler.
