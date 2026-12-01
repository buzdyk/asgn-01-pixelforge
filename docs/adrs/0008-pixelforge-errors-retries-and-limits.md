# 0008. Pixelforge errors, retries and limits

Status: accepted
Date: 2026-12-01

## Context

A call to Pixelforge can fail in many ways. Each error answer has a documented `code` ([Pixelforge docs](https://pixelforge.promptedit.dev/docs)). One HTTP status can carry codes with different meanings: a 429 is a rate limit, a slot limit or a daily limit. The account has limits for all keys together: 60 requests per minute, 3 generations queued or processing at once, and 500 generations per UTC day. A connection error or a timeout on create does not tell if Pixelforge created the generation. A generation that is `rejected` and then succeeds at Pixelforge goes uncharged ([0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md)).

## Decision

- Typed by code. Each documented error `code` maps to one exception type (ASGN-13). The code picks the type of a documented code, never the HTTP status or the message. Each type says if a retry can help. A connection error or a timeout is a typed, retryable exception. On create, it means "unknown outcome".
- Retry only what can succeed. These errors are retryable: `rate_limit_exceeded`, `concurrency_limit_exceeded`, `overloaded`, a connection error or a timeout, and an unknown code with a 5xx status. All other errors are final. This includes `daily_limit_exceeded`, which is also a 429, and a 400 `content_policy_violation`.
- Retry in the job. A retry honors `Retry-After`. Without that header, it uses backoff with jitter. The number of attempts has a cap (ASGN-15). The job releases itself with the delay, so a worker never sleeps. Each retry counts toward the 60 req/min limit of the account.
- Rejected only when nothing was created. A generation becomes `rejected` only after an answer that proves that Pixelforge created nothing for this request: any 4xx, or a 503 `overloaded`. A 409 `idempotency_key_reused` is also logged at error level: our own key was reused with other params, which is a defect. After a connection error, a timeout or an unknown 5xx on create, the row stays `pending`. The app sends it again with the same idempotency key (ASGN-21, ASGN-24). Once any create attempt of a row may have created the generation (an unknown outcome, or a 2xx that the app cannot map or apply to the row), no later answer rejects the row. The `submit_outcome_unknown_at` column of the row records it, and each later give-up path (the resend of ASGN-24, the slot wait of ASGN-22) reads it. Thus a rejected generation cannot succeed later uncharged.
- A create sent with no recorded answer is an unknown outcome. A worker can die after the create is sent and before the job records the answer. The retry sends the same Idempotency-Key, but its answer proves nothing. The [Pixelforge docs](https://pixelforge.promptedit.dev/docs) say that a replay skips the concurrency and daily limits. They do not say that the replay is checked before the other checks. A 401 `invalid_api_key` comes first: only an authenticated answer carries the `X-RateLimit` headers. Every retry counts toward the 60 req/min limit, so a 429 `rate_limit_exceeded` probably comes first too. The docs do not say where a 503 `overloaded` falls. So the job sets `create_sent_at` on the row before each create, and clears it after any answer or typed exception. After a 2xx, it clears the column only once the answer is applied to the row. A job that starts on a `pending` row with `create_sent_at` set sets `submit_outcome_unknown_at` before it sends again. The rule above then keeps the row `pending` whatever the next answer is, and the poll of dead rows sends it again ([0015](0015-the-poll-of-stuck-generations.md)). A slot wait of the local gate sends no create, so it does not set the column.
- The slot limit is a state, not an error. On `concurrency_limit_exceeded`, the generation stays `pending` and shows "Waiting for a free slot". Its retries do not use the error budget. The wait has its own time limit. After that limit, the app rejects the generation as "busy" (ASGN-22 sets the value).
- Submit in a queued job. The controller saves the generation and dispatches the job. The web request never sends the create; it may only refresh the price list for the estimate (ASGN-21).
- Readable messages. Each case has a plain message and a "not charged" note (ASGN-29). A provider limit reads as "busy, try again", never as a fault of the user. A configuration error (`invalid_api_key`) shows a generic message. The app logs it for us, with no key in the log.

Rejected options:

- Match on the message text: Pixelforge can change the text at any time.
- Retry in the HTTP client: a worker sleeps, and the job does not see the retries.
- Treat the slot limit as an error: a fourth quick submit fails.
- Send the create in the web request: a slow or failed call blocks the user and can lose the submit.

## Consequences

- A check of the HTTP status or of the message text to pick the type of a documented code is a defect.
- A retry loop or a sleep in the HTTP client is a defect.
- A `rejected` status after an answer that does not prove "nothing created" is a defect. When the attempts run out after such an answer, the row stays `pending`.
- A `rejected` status for a row with `submit_outcome_unknown_at` set is a defect, whatever the last answer was.
- A create sent with no `create_sent_at` set before it is a defect. So is a `create_sent_at` that is cleared before the answer is recorded.
- A new error code needs a type and a retry answer before the app depends on it.
- A rejection goes through `reject` of the sync service, and the forward-only rule applies ([0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md)).
- A rejection releases the full hold and posts no charge ([0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md)).

## Related

- [0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md): the snapshot service, `reject`, and the forward-only status.
- [0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md): the hold and its release.
- [0015](0015-the-poll-of-stuck-generations.md): the poll that sends a dead `pending` row again.
- ASGN-13, ASGN-15, ASGN-21, ASGN-22, ASGN-29, ASGN-66: the exception types, the retry policy, the submit job, the slot state, the messages and the crash during a create.
