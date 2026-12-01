# 0011. Credits are an append-only ledger with a hold at submit

Status: accepted
Date: 2026-12-01

## Context

A user buys credits and spends them on generations. The actual charge of a generation is known only at its terminal status, and it can be above the estimate (ADR 0005). A user can send many submits in parallel. A webhook event can come again, and a job can run again ([0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md)). The admin report compares the charges with the provider bill, so each change of credits must have an explanation later.

## Decision

- Ledger. Each change of credits is a new entry, in signed nanodollars ([0002](0002-money-is-an-integer-count-of-nanodollars.md)). There are four types: `purchase` adds, `hold` subtracts, `release` adds, `charge` subtracts. The code never updates or deletes an entry. A fifth type is a change of this ADR, and so is a correction entry, since each type is once only for a generation.
- Balance. The balance is the SQL sum of the entries of the user, so it already subtracts the open holds. A cached balance on the user, if the app has one, is written in the same transaction as the entry. It is never the source of truth.
- Hold at submit. The submit locks the user row (`lockForUpdate`). In the same transaction, it saves the `pending` generation and posts a `hold` of its `estimate_max`. The `estimate_max` is the user charge with the markup. When the balance is below that max, the app refuses the submit and writes nothing.
- Settle at the terminal status. The release and the charge go in the transaction that moves the generation to its terminal status ([0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md)). For `succeeded`, the app posts a `release` of the full hold and a `charge` of the actual `user_charge` ([0005](0005-what-the-user-pays.md)). The `charge` entry references the `charges` row of the generation (ASGN-16), in the same transaction. For `failed` or `rejected`, it posts a `release` of the full hold and no charge.
- Once only. A unique index on `(generation_id, type)` allows one hold, one release and one charge for each generation. Thus a replayed event or a job that runs again fails at the insert. For the charge, the unique index on `charges.generation_id` ([0005](0005-what-the-user-pays.md)) rejects a second charge first, and this index rejects it in the ledger too. A `purchase` has no generation. It has its own idempotency key behind a unique index, so a double submit of the purchase form cannot buy twice.
- Charge above the hold. While the max of the estimator is a true bound, the charge is at most the hold, so parallel submits cannot spend more than the balance. When the charge is above the hold, the app posts the full charge. This occurs with stale prices or a token count outside the range of the estimator. The balance can then go below zero. The app logs the overrun as a defect of the estimator. The next submit is refused until the balance covers its max.

Rejected options:

- A balance check with no hold: parallel submits all pass the check and spend more than the balance.
- A hold of `estimate_min`: the charge can be above the hold, so the balance goes below zero in normal use.
- A balance column that the code overwrites: a change has no explanation later, and two writers can lose an update.
- A cap on the charge at the hold: the charge then breaks `user_charge = provider_cost * 5 / 4` (ADR 0005).

## Consequences

- Three writers write the ledger. The submit (ASGN-41) writes `hold`. The terminal transition (ASGN-20, [0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md)) writes `release` and `charge`. The purchase (ASGN-39) writes `purchase`. An entry from other code is a defect.
- An update or a delete of an entry is a defect.
- The database refuses a second hold, release or charge for one generation, and a second purchase with the same key.
- A balance below zero comes only from a charge above its hold. The log shows each such overrun.
- The user can submit again only when the balance covers the `estimate_max` of the new generation.

## Related

- [0002](0002-money-is-an-integer-count-of-nanodollars.md): the unit of each amount.
- [0005](0005-what-the-user-pays.md): what the user pays, the estimate, and the `charges` row of each charge.
- [0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md): the terminal transition, where the release and the charge go.
