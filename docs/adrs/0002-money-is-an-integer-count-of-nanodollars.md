# 0002. Money is an integer count of nanodollars

Status: accepted
Date: 2026-12-01

## Context

Pixelforge returns each amount as a decimal string with 9 places, for example `"0.046125000"`, and rates in USD per 1M tokens. A float cannot hold these amounts exactly.

## Decision

Each amount is an integer count of nanodollars (1e-9 USD), stored in a `bigint` column and handled through one `Money` value object.

- Rates are whole nanodollars per token: text 5,000, image 10,000, output 40,000, reasoning 12,500. So the provider cost is an exact integer.
- `Money` parses decimal strings with string operations, never `(float)`. It refuses more than 9 decimal places and refuses float input.
- The 25% markup is `cost * 5 / 4` per token-type line, rounded half up to the nanodollar; the user charge is the sum of those lines, so the breakdown adds up to it. At today's rates (each a multiple of 4 nanodollars per token) nothing rounds. Pixelforge can publish any rate, and a refused rate would leave a finished generation uncharged, so the cost code accepts any whole number of nanodollars per token.
- Display rounds only for the screen ([0004](0004-money-display-format.md)). The exact 9-place value stays available for the admin.
- The server computes every amount. The browser only shows strings from the server and never holds an amount as a `number`.
- A signed `bigint` holds about $9.2 billion.

Rejected options:

- Cents: one generation can cost less than a cent.
- A decimal column with bcmath: slower, and a call that skips bcmath falls back to floats.

## Consequences

- A PHP `float` or a JS `number` that holds money is a defect.
- A new money column is a `bigint` with `MoneyCast`.
- A rate that is not a multiple of 4 nanodollars per token makes a line round by at most half a nanodollar, at most 2 nanodollars per generation.
- An API response sends money as a string: `format()` for a user, the exact 9-place decimal for the admin.
