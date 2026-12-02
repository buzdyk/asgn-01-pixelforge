# 0012. The retry policy of a failed Pixelforge call

Status: accepted
Date: 2026-12-01

## Context

[0008](0008-pixelforge-errors-retries-and-limits.md) says which errors are retryable and that the job retries with a `release()` delay. The [Pixelforge docs](https://pixelforge.promptedit.dev/docs) say to honor `Retry-After` (seconds), back off further each time, and stop after a few attempts. Each retry counts toward 60 requests per minute.

## Decision

`App\Pixelforge\RetryPolicy::delay(PixelforgeException $e, int $attempt): ?int` returns the seconds to wait, or `null` to give up. `$attempt` counts the tries so far, including the failed one.

- Give up when `$e->retryable()` is false or `$attempt` reaches `max_attempts`.
- Backoff: `backoff(n) = min(cap, base · 2^(n−1))`.
- Jitter: `jittered(n) = random_int(ceil(backoff(n) / 2), backoff(n))`, at least 1.
- `Retry-After` is a minimum: `max(min(retryAfter, maxRetryAfter), jittered(n))`. Only a header in seconds counts; an HTTP-date is ignored.
- `concurrency_limit_exceeded` does not use this policy ([0014](0014-a-full-slot-limit-is-a-wait-with-its-own-budget.md)).

Config in `services.pixelforge.retry.*`, each with an env override. A value below 1 is refused.

| Key                       | Env                                        | Default |
| ------------------------- | ------------------------------------------ | ------- |
| `max_attempts`            | `PIXELFORGE_RETRY_MAX_ATTEMPTS`            | 5       |
| `base_seconds`            | `PIXELFORGE_RETRY_BASE_SECONDS`            | 5       |
| `cap_seconds`             | `PIXELFORGE_RETRY_CAP_SECONDS`             | 120     |
| `max_retry_after_seconds` | `PIXELFORGE_RETRY_MAX_RETRY_AFTER_SECONDS` | 600     |

With no `Retry-After`, the four retries wait about 3–5, 5–10, 10–20 and 20–40 s (about 75 s in all). With `Retry-After`, at most 2400 s in all.

Rejected options:

- Wait exactly `Retry-After`: a 2 s header retries every 2 s and spends the request budget.
- No jitter, or full jitter from 0: jobs retry in step, or a retry comes at once.

## Consequences

- Every job that calls Pixelforge uses the bound `RetryPolicy` for its `release()` delay. On `null`, the give-up rule of 0008 applies.
- Changing a default is a change of this ADR.
