# 0007. Sync with Pixelforge: one snapshot service and forward-only status

Status: accepted
Date: 2026-12-01

## Context

Each local `generations` row follows a generation at Pixelforge. Three sources report the state of a generation: the create response, a webhook and a poll. Webhook delivery is at least once. An event can come out of order, can come before the create response, and can be lost ([Pixelforge docs](https://pixelforge.promptedit.dev/docs)). A status change can also start a charge, so two writers that disagree can charge twice or move a status back.

## Decision

One sync service owns the status of a generation and its charge. Each source gives its data to this service.

- One sync service. It is the only code that writes `status` or inserts a charge. `apply(snapshot)` takes provider data from any source. `reject(generation, reason)` makes the local `pending → rejected`. Both lock the row in one transaction and go through the one transition check of the forward-only rule.
- Forward only. The order is `pending → queued → processing → succeeded | failed`, and a status can skip a step. `rejected` comes only from `pending`. `succeeded`, `failed` and `rejected` are terminal and never change. The same status, or an older snapshot after a newer one, changes nothing.
- Save first. The app saves the row as `pending` before the call to Pixelforge. The UUID of the row is the `Idempotency-Key` and `metadata.local_id`. Thus a retry replays the same generation, and an early webhook finds its row. A row becomes `rejected` only when Pixelforge surely created nothing. After a timeout the row stays `pending`.
- Webhook. The app verifies the HMAC signature over the timestamp and the raw body before any code reads the body. Then it deduplicates the event by its event ID with a unique index, in the same transaction as the apply.
- Poll. A scheduled command reconciles a non-terminal generation after a time limit, through the same service. It sends a dead `pending` row again with the same key.

Rejected options:

- The webhook as the only source: a lost event leaves a generation stuck.
- Polling only: it is slow, and it uses the 60 req/min limit.
- Each source writes the row itself: the sources disagree, and a late event moves the status back.

## Consequences

- A status write or a charge outside the sync service is a defect.
- A new source of provider data calls `apply`.
- The unique charge per generation (ADR 0005) stops a double charge. The event dedupe is a second net.
- A local rejection and a late snapshot both lock the row, so the first one wins and the transition check refuses the other.

## Related

- ADR 0005: the charge model and the unique charge per generation.
- [0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md): the ledger.
- [0001](0001-the-stack-and-the-deploy-target.md): Postgres row locks and unique indexes, the queue worker and the scheduler.
