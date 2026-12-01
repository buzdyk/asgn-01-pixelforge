# 0005. What the user pays: the estimate, the charge, and failed work

Status: accepted
Date: 2026-12-01

## Context

The user pays for each generation. Part of the usage of a generation, the text tokens and the reasoning tokens, is known only after Pixelforge finishes it. Pixelforge can change its rates at any time, and the app reads the price list from a cache that can be old (ADR 0006). A generation can fail at Pixelforge, or the app can reject it before Pixelforge creates it. Pixelforge reports the actual usage and the rates of each finished generation, and the provider bill follows that report.

## Decision

- Estimate. Before the submit, the user sees the estimate as a min/max range of the user charge, with the markup. The estimate is never one price. The server computes it from the cached `/v1/pricing` ([0006](0006-the-price-list-of-the-estimate.md)) and stores it as `estimate_min` and `estimate_max`. The form shows the same numbers that the server stores (ASGN-27).
- Charge. The charge comes from the `usage` and the `rates` of the finished generation, not from the current price list. Pixelforge fixes the rates of a generation when it creates the generation.
- Markup. The user pays the provider cost plus 25%: `user_charge = provider_cost * 5 / 4`, exact ([0002](0002-money-is-an-integer-count-of-nanodollars.md)).
- Above the range. A charge can come out above `estimate_max`. The rates can change after the estimate, or the usage can go past the published ranges. The user then pays the actual charge. No cap applies, so each charge matches the provider report. The ledger ADR [0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md) states the effect on the balance and on the hold.
- Failed work. A `failed` or a `rejected` generation costs nothing, and it has no `charge` entry in the ledger. Pixelforge does not bill a failed generation: its `usage` is null.
- Exactly once. Only the snapshot service records a charge ([0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md), ASGN-20). The charge is a `charge` entry of the ledger [0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md). Its unique index on `(generation_id, type)` makes a second charge for one generation fail.
- Labels. The screen labels each amount as one of three kinds: an estimate, a charge, or free (a failed or a rejected generation). The UI issues own the exact words. A user never sees the provider cost. The cost breakdown shows the tokens times the user rate (ASGN-28). Only the admin report shows the provider cost.

Rejected options:

- A charge at the current price list: the list can change after the estimate, and the charge then does not match the provider bill.
- One estimated price: part of the usage is known only after the generation finishes.
- A cap on the charge at `estimate_max`: the charge then stops being the provider cost plus 25%.
- A check in PHP alone against a double charge: two parallel calls can both pass the check before either one inserts.

## Consequences

- A charge that uses the price list of the estimate is a defect. The price list serves the estimate only.
- A `charge` entry for a `failed` or a `rejected` generation is a defect.
- An insert of a charge outside the snapshot service is a defect. The database refuses a second charge for one generation.
- The sum of the user charges is the sum of the provider costs times 5/4, generation by generation. The admin report compares the two.
- A charge above `estimate_max` is not an error of the charge. It shows that the estimate was wrong, and the ledger ADR [0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md) says how the app handles it.
- The provider cost is a value for the admin only. A page or an API response for a user does not contain it.
- Each amount on a page for a user has one of the three labels.

## Related

- [0002](0002-money-is-an-integer-count-of-nanodollars.md): the unit of money and the exact markup.
- [0004](0004-money-display-format.md): the display format of the estimate and of the charge.
- [0006](0006-the-price-list-of-the-estimate.md): the price list of the estimate.
- [0007](0007-sync-with-pixelforge-one-snapshot-service-and-forward-only-status.md): the snapshot service, the only writer of a charge.
- [0011](0011-credits-are-an-append-only-ledger-with-a-hold-at-submit.md): the ledger, the balance and the hold.
