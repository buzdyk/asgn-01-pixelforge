# 0005. What the user pays: the estimate, the charge, and failed work

Status: accepted
Date: 2026-12-01

## Context

The text and reasoning tokens of a generation are known only after Pixelforge finishes it. Pixelforge can change its rates at any time, and the cached price list can be old ([0006](0006-the-price-list-of-the-estimate.md)). Pixelforge reports the actual usage and rates of each finished generation, and its bill follows that report.

## Decision

- Estimate. Before submit, the user sees a min/max range of the user charge, never one price. The server computes it from the cached `/v1/pricing` and stores it as `estimate_min` and `estimate_max`. The form shows the stored numbers.
- Charge. The charge uses the `usage` and `rates` of the finished generation, which Pixelforge fixes at create, not the current price list.
- Markup. `user_charge = provider_cost * 5 / 4`, per line, rounded half up to the nanodollar ([0002](0002-money-is-an-integer-count-of-nanodollars.md)).
- Above the range. A charge can exceed `estimate_max`. The user pays the actual charge, with no cap, so it matches the provider report. [0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md) covers the effect on the balance.
- Failed work. A `failed` or `rejected` generation costs nothing and has no charge row. Pixelforge does not bill it (its `usage` is null).
- Exactly once. Only the sync service records a charge ([0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md)). A unique index on `charges.generation_id` refuses a second one.
- Labels. Each amount on screen is an estimate, a charge, or free. The cost breakdown shows tokens times the user rate. Only the admin report shows the provider cost.

Rejected options:

- Charge at the current price list: it can change after the estimate and then not match the provider bill.
- Cap the charge at `estimate_max`: the charge stops being provider cost plus 25%.
- Guard against a double charge in PHP only: two parallel calls can both pass the check.

## Consequences

- A charge that uses the estimate's price list is a defect.
- A charge row for a `failed` or `rejected` generation is a defect.
- A charge inserted outside the sync service is a defect.
- The admin report compares user charges with provider costs times 5/4, row by row.
- A charge above `estimate_max` means the estimate was wrong, not the charge.
- No user-facing page or API response contains the provider cost.

## Related

- [0004](0004-money-display-format.md): the display format.
