# 0011. Credits are an append-only ledger with a hold at submit

Status: accepted
Date: 2026-12-01

## Context

The charge of a generation is known only at its terminal status and can exceed the estimate ([0005](0005-what-the-user-pays.md)). Users can submit in parallel, and events and jobs can repeat ([0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md)). The admin report must be able to explain every change of credits.

## Decision

- Ledger. Each change is a new entry in signed nanodollars ([0002](0002-money-is-an-integer-count-of-nanodollars.md)): `purchase` adds, `hold` subtracts, `release` adds, `charge` subtracts. Entries are never updated or deleted. A fifth type, or a correction entry, is a change of this ADR.
- Balance is the SQL sum of the user's entries, so it already subtracts open holds. A cached balance, if any, is written in the same transaction and is never the source of truth.
- Hold at submit. The submit locks the user row (`lockForUpdate`), saves the `pending` generation and posts a `hold` of its `estimate_max`, in one transaction. If the balance is below `estimate_max`, it refuses and writes nothing.
- Settle at the terminal status, in the same transaction. `succeeded`: a `release` of the full hold and a `charge` of the actual `user_charge`, which references the `charges` row. `failed` or `rejected`: a `release` of the full hold, no charge.
- Once only. A unique index on `(generation_id, type)` allows one hold, release and charge per generation. A `purchase` has its own idempotency key behind a unique index.
- Charge above the hold. The full charge is posted, and the balance can go below zero. The app logs the overrun as an estimator defect. The next submit is refused until the balance covers its max.

Rejected options:

- A balance check with no hold: parallel submits all pass and overspend.
- A hold of `estimate_min`: the balance goes below zero in normal use.
- A balance column the code overwrites: no explanation of changes, and lost updates.
- Cap the charge at the hold: breaks `user_charge = provider_cost * 5 / 4`.

## Consequences

- Only three writers: the submit writes `hold`, the terminal transition writes `release` and `charge`, the purchase writes `purchase`.
- The database refuses a second hold, release or charge per generation, and a second purchase with the same key.
- A negative balance comes only from a charge above its hold, and each one is logged.
