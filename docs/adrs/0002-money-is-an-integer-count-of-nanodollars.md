# 0002. Money is an integer count of nanodollars

Status: accepted
Date: 2026-12-01

## Context

The app stores balances, provider costs and user charges. The Pixelforge API returns each amount as an exact decimal string with 9 decimal places, for example `"0.046125000"`. Rates are in USD per 1M tokens. A float cannot hold these amounts exactly, so a float sum can drift from the true amount.

## Decision

Each amount of money is an integer count of nanodollars (1e-9 USD). The database stores it in a `bigint` column. The code handles it through one `Money` value object.

- Unit. One nanodollar is the smallest unit of the API strings. Each rate is a whole number of nanodollars per token: text 5,000, image 10,000, output 40,000, reasoning 12,500. Thus the provider cost at these rates is an exact integer.
- Parsing. `Money` parses a decimal string with string operations, never with `(float)`. It refuses a string with more than 9 decimal places. It refuses a float input.
- Markup. The 25% markup is exact: `cost * 5 / 4`. The app does not round. Each per-token rate is a multiple of 4 nanodollars, so the division never leaves a remainder, whatever the token counts. The cost code checks this when it loads a rate, and refuses a rate that breaks it. Thus a price change cannot round an amount silently.
- Display. The display format rounds only for the screen, for example `$0.0461`. The exact 9-place value stays available for the admin and for debugging.
- Browser. The server computes each amount. The browser shows only a string that the server gave it. JS does no arithmetic on money and never holds an amount as a `number`.
- Range. A signed `bigint` holds about $9.2 billion in nanodollars. This is far above any balance that the app holds.

Rejected options:

- Cents: too coarse. One generation can cost less than one cent.
- A decimal column with bcmath on each operation: correct, but slower, and a call that skips bcmath goes back to float arithmetic.
- Floats: they cannot hold most decimal amounts exactly.

## Consequences

- A PHP `float` or a JS `number` that holds an amount of money is a defect.
- A new money column is a `bigint` with the `MoneyCast` cast.
- A new provider rate that is not a whole number of nanodollars per token, or not a multiple of 4 nanodollars per token, makes the cost code throw when it loads the rate, before any charge. A person then decides the rounding rule in a new ADR.
- The display rounding affects only the screen. It never changes a stored or charged amount.
- An API response sends money to the browser as a string: the display string from `format()` for a user, the exact 9-place decimal for the admin. The browser never parses either into a `number`.
