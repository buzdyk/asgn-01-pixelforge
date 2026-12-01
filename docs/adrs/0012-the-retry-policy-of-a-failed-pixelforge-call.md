# 0012. The retry policy of a failed Pixelforge call

Status: accepted
Date: 2026-12-01

Note: [0014](0014-a-full-slot-limit-is-a-wait-with-its-own-budget.md) takes `concurrency_limit_exceeded` out of this policy: a full slot limit is a wait with its own budget and time limit.

## Context

ADR [0008](0008-pixelforge-errors-retries-and-limits.md) says which errors are retryable, that a retry happens in the job with a `release()` delay, and that it honors `Retry-After` and has a cap. It leaves the numbers open. The [Pixelforge docs](https://pixelforge.promptedit.dev/docs) only say to honor `Retry-After` (in seconds), to back off further each time, and to stop after a few attempts. Each retry counts toward the 60 requests per minute of the account. A `Retry-After` of a few seconds, waited exactly each time, would retry fast and spend that budget.

## Decision

`App\Pixelforge\RetryPolicy::delay(PixelforgeException $e, int $attempt): ?int` answers each retry: the seconds to wait, or `null` to give up. `$attempt` is the tries made so far, the failed one included (the `attempts()` of the job).

- Give up when `$e->retryable()` is false, or when `$attempt` reaches the maximum of attempts.
- Backoff: `backoff(n) = min(cap, base · 2^(n−1))`.
- Jitter: `jittered(n) = random_int(ceil(backoff(n) / 2), backoff(n))`. The lower bound is at least 1, so the wait is never 0.
- `Retry-After` is a minimum: `max(min(retryAfter, maxRetryAfter), jittered(n))`. The wait is never shorter than the header, and it still grows from attempt to attempt. A header above the clamp counts as the clamp. Only a header in seconds counts (an HTTP-date is ignored, ASGN-13).

The numbers, in `services.pixelforge.retry.*` with an env override for each:

| Key                       | Env                                        | Default |
| ------------------------- | ------------------------------------------ | ------- |
| `max_attempts`            | `PIXELFORGE_RETRY_MAX_ATTEMPTS`            | 5       |
| `base_seconds`            | `PIXELFORGE_RETRY_BASE_SECONDS`            | 5       |
| `cap_seconds`             | `PIXELFORGE_RETRY_CAP_SECONDS`             | 120     |
| `max_retry_after_seconds` | `PIXELFORGE_RETRY_MAX_RETRY_AFTER_SECONDS` | 600     |

With the defaults and no `Retry-After`, the four retries wait about 3–5, 5–10, 10–20 and 20–40 s, about 75 s in all, far below 60 requests per minute. A `Retry-After` can stretch each wait to 600 s, so the four waits are at most 2400 s. A config value below 1 is refused.

Rejected options:

- Wait exactly `Retry-After`: a header of 2 s retries every 2 s and spends the request budget.
- Ignore `Retry-After`: the docs ask to honor it.
- No jitter, or a jitter from 0 ("full jitter"): parallel jobs retry in step, or a retry comes at once.
- Retry inside the HTTP client: a worker sleeps (ADR 0008).

## Consequences

- The submit job (ASGN-21) and each later job that calls Pixelforge use the bound `RetryPolicy` for its `release()` delay, not a fixed delay of its own. On `null`, the give-up rule of ADR 0008 applies.
- The slot wait of `concurrency_limit_exceeded` does not go through this policy ([0014](0014-a-full-slot-limit-is-a-wait-with-its-own-budget.md)).
- A change of a default is a change of this ADR.

## Related

- [0008](0008-pixelforge-errors-retries-and-limits.md): the retryable errors, the retry in the job, and the give-up rule.
- ASGN-13, ASGN-15, ASGN-21, ASGN-22: the exception types, this policy, the submit job and the slot state.
