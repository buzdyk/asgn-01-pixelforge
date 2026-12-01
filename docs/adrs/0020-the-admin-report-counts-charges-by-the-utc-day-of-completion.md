# 0020. The admin report counts charges by the UTC day of completion

Status: accepted
Date: 2026-12-01

## Context

The admin report shows what the users were charged, what Pixelforge charged us, and the profit, per day and per user (ASGN-38). ASGN-40 compares its days with `GET /v1/usage` of Pixelforge, which groups the usage of each succeeded generation by the UTC day on which the generation completed. A generation can be created on one day and complete on the next. A failed or a rejected generation has no charge row and Pixelforge does not bill it ([0005](0005-what-the-user-pays.md)).

## Decision

- The report reads only the `charges` table: one row per succeeded generation. A generation with no charge row counts nowhere.
- A charge belongs to the UTC date of `charges.completed_at`, the `completed_at` that Pixelforge reported. Not the `created_at` of the generation, and not the time the app recorded the charge.
- A range is two UTC dates, `from` and `to`, both inclusive. The query is half-open on instants: `completed_at >= from 00:00:00` and `completed_at < (to + 1 day) 00:00:00`.
- The sums run in SQL on the `bigint` nanodollars, and each sum is cast back to `bigint`, so it reaches `Money` as an integer ([0002](0002-money-is-an-integer-count-of-nanodollars.md)). Profit is the user charge minus the provider cost.
- The report shows exact amounts (`Money::formatFull()`, [0004](0004-money-display-format.md)).

Rejected options:

- The `created_at` of the generation: a generation that completes after midnight lands on another day than in the Pixelforge usage.
- A day in the time zone of the admin: the days then differ from the days of Pixelforge.
- An exclusive `to`: a range of one day would need two different dates.
- Rounded amounts: the rows then do not add up to the totals to the nanodollar.

## Consequences

- A day of the report and a day of `GET /v1/usage` hold the same generations. ASGN-40 follows this rule.
- A charge for a generation that completed late on a day can show up on a past day of the report when its webhook arrives after midnight. A report of a past day is final only after the late webhooks and the poll have settled ([0015](0015-the-poll-of-stuck-generations.md)).
- The indexes on `charges.completed_at` and on `(user_id, completed_at)` serve each query of the report.

## Related

- [0005](0005-what-the-user-pays.md): one charge per succeeded generation, the provider cost for the admin only.
- [0013](0013-a-deleted-account-is-anonymized-not-removed.md): an anonymized user keeps its charges and shows in the report with its placeholder.
