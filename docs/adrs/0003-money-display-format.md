# 0003. The display format of money

Status: accepted
Date: 2026-12-01

## Context

ADR 0002 stores each amount as an integer count of nanodollars and says that the display format rounds only for the screen. It does not say how. One generation costs a fraction of a cent, for example $0.046125, and a balance is a whole number of cents, for example $5.00. One format must show both well.

## Decision

`Money::format()` makes the string that a user sees:

- Round to 4 decimal places, half-up (away from zero): 0.00005 USD shows as `$0.0001`, −0.00005 USD as `-$0.0001`.
- Trim trailing zeros, but keep at least 2 decimal places: `$0.0461`, `$0.06`, `$5.00`, `$0.00`.
- Group the dollars by thousands with a comma: `$1,234.50`.
- A negative amount puts the sign before the dollar sign: `-$0.0461`.
- A non-zero amount that rounds to $0.0000 never shows as zero. A positive one shows as `< $0.0001`. A negative one shows as `> -$0.0001`: it is true as written, and it keeps the dollar sign after the minus, as in each other negative amount.
- Only zero shows as `$0.00`.

The rounding works on integers and strings, never on a float. It only makes the string: the value, the stored amount and the charged amount never round.

`Money::formatFull()` shows the exact amount with 9 decimal places, for example `$0.046125000`, for the admin and for debugging.

Rejected options:

- 2 places (cents): one generation would show as `$0.05` or `$0.00`.
- Always 4 places: a balance would show as `$5.0000`.
- `-< $0.0001` for a tiny negative amount: it reads badly and puts a sign before a comparison.

## Consequences

- Each screen shows money through `format()` or `formatFull()`. The browser gets the string and does not format it again (ADR 0002).
- A sum of displayed amounts can differ from the displayed sum by up to $0.0001 per row. The exact amounts are the truth.
