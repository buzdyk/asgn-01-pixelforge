# 0021. The admin report counts charges by the UTC day of completion

Status: accepted
Date: 2026-12-01

## Context

The admin report shows user charges, provider cost and profit per day and per user, and is compared with Pixelforge's `GET /v1/usage`, which groups succeeded generations by the UTC day they completed. A generation can complete the day after it was created. Failed and rejected generations have no charge row and are not billed ([0005](0005-what-the-user-pays.md)).

## Decision

- The report reads only the `charges` table, one row per succeeded generation.
- A charge belongs to the UTC date of `charges.completed_at`, as Pixelforge reported it.
- A range is two inclusive UTC dates. The query is half-open: `completed_at >= from 00:00:00` and `< (to + 1 day) 00:00:00`.
- Sums run in SQL on `bigint` nanodollars and are cast back to `bigint` ([0002](0002-money-is-an-integer-count-of-nanodollars.md)). Profit is user charge minus provider cost.
- Amounts are exact (`Money::formatFull()`, [0004](0004-money-display-format.md)).

Rejected options:

- The generation's `created_at`: a generation finishing after midnight lands on a different day than in Pixelforge's usage.
- The admin's time zone: days differ from Pixelforge's.
- Rounded amounts: rows would not add up to the totals.

## Consequences

- A report day and a `GET /v1/usage` day hold the same generations.
- A late webhook can add a charge to a past day. A past day is final only after late webhooks and the poll have settled ([0015](0015-the-poll-of-stuck-generations.md)).
- Indexes on `charges.completed_at` and `(user_id, completed_at)` serve the report queries.

## Related

- [0013](0013-a-deleted-account-is-anonymized-not-removed.md): an anonymized user keeps its charges and shows with its placeholder.
