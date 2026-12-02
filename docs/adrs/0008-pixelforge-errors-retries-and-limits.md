# 0008. Pixelforge errors, retries and limits

Status: accepted
Date: 2026-12-01

## Context

Each Pixelforge error has a documented `code` ([Pixelforge docs](https://pixelforge.promptedit.dev/docs)). One HTTP status can carry different codes: a 429 is a rate, slot or daily limit. The account allows 60 requests per minute, 3 generations queued or processing, and 500 generations per UTC day, across all keys. A connection error or timeout on create does not say whether the generation was created. A row that is `rejected` but then succeeds at Pixelforge would go uncharged ([0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md)).

## Decision

- Typed by code. Each documented `code` maps to one exception type, never by HTTP status or message. Each type says whether a retry can help. A connection error or timeout is a typed, retryable exception; on create it means "unknown outcome".
- Retryable: `rate_limit_exceeded`, `overloaded`, a connection error or timeout, and an unknown code with a 5xx. Everything else is final, including `daily_limit_exceeded` and `content_policy_violation`. `concurrency_limit_exceeded` is a slot wait, not an error ([0014](0014-a-full-slot-limit-is-a-wait-with-its-own-budget.md)).
- Retries happen in the job: it releases itself with a delay that honors `Retry-After`, with backoff, jitter and a cap ([0012](0012-the-retry-policy-of-a-failed-pixelforge-call.md)). A worker never sleeps.
- Rejected only when nothing was created: after any 4xx, or a 503 `overloaded`. A 409 `idempotency_key_reused` is also logged as an error (our key reused with other params is a defect). After a connection error, timeout or unknown 5xx on create, the row stays `pending` and is resent with the same key.
- Once any create may have created the generation (an unknown outcome, or a 2xx the app cannot map or apply), `submit_outcome_unknown_at` is set and no later answer rejects the row. Each give-up path reads it.
- A create sent with no recorded answer is an unknown outcome: the docs do not say a replay is checked before a 401, a 429 `rate_limit_exceeded` or a 503. The job sets `create_sent_at` before each create and clears it after any answer or typed exception (after a 2xx, only once the answer is applied). A job that starts on a `pending` row with `create_sent_at` set sets `submit_outcome_unknown_at` before the local slot gate. A slot wait of the local gate sends no create and does not set it.
- The controller saves the generation and dispatches the submit job. The web request never sends the create.
- Each case has a plain message and a "not charged" note ([0018](0018-a-failure-message-is-chosen-by-error-code-when-the-row-is-read.md)). A provider limit reads as "busy, try again". `invalid_api_key` shows a generic message and is logged without the key.

Rejected options:

- Match on message text: Pixelforge can change it.
- Retry in the HTTP client: a worker sleeps, and the job does not see the retries.
- Send the create in the web request: a slow call blocks the user and can lose the submit.

## Consequences

- Picking a documented code's type by HTTP status or message is a defect.
- A retry loop or sleep in the HTTP client is a defect.
- `rejected` after an answer that does not prove "nothing created" is a defect. When attempts run out after such an answer, the row stays `pending`.
- `rejected` on a row with `submit_outcome_unknown_at` set is a defect.
- A create without `create_sent_at` set first, or clearing it before the answer is recorded, is a defect.
- A new error code needs a type and a retry answer before the app depends on it.
- A rejection goes through `reject` of the sync service, releases the full hold and posts no charge ([0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md)).

## Related

- [0015](0015-the-poll-of-stuck-generations.md): the poll that resends a dead `pending` row.
