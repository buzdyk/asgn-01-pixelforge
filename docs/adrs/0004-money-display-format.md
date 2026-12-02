# 0004. The display format of money

Status: accepted
Date: 2026-12-01

## Context

[0002](0002-money-is-an-integer-count-of-nanodollars.md) rounds money only for the screen. One format must show both a fraction of a cent ($0.046125) and a balance ($5.00).

## Decision

`Money::format()` makes the string a user sees:

- Round to 4 places, half-up (away from zero).
- Trim trailing zeros, keeping at least 2 places: `$0.0461`, `$0.06`, `$5.00`.
- Group thousands with a comma: `$1,234.50`.
- The sign goes before the dollar sign: `-$0.0461`.
- A non-zero amount that rounds to zero shows as `< $0.0001` or `> -$0.0001`. Only zero shows as `$0.00`.

The rounding uses integers and strings, never floats, and only makes the string.

`Money::formatFull()` shows the exact 9 places (`$0.046125000`) for the admin and for debugging.

Rejected options:

- 2 places: a generation would show as `$0.05` or `$0.00`.
- Always 4 places: a balance would show as `$5.0000`.

## Consequences

- Each screen shows money through `format()` or `formatFull()`. The browser does not format it again.
- A sum of displayed amounts can differ from the displayed sum by up to $0.0001 per row. The exact amounts are the truth.
