# 0006. The price list of the estimate

Status: accepted
Date: 2026-12-01

## Context

The estimate needs the rates and token tables from `GET /v1/pricing`. They change rarely, and the estimate must work when Pixelforge is slow, down or not configured. A charge never uses this list ([0005](0005-what-the-user-pays.md)).

The API sends `tokens.text_token_variance` as a JSON number (`0.15`), which PHP decodes as a float. [0002](0002-money-is-an-integer-count-of-nanodollars.md) rules out floats in money math.

## Decision

`App\Pricing\PricingCatalog::current()` returns a `PriceList` whose `source` is:

- `fresh`: fetched less than `services.pixelforge.pricing_ttl` (3600 s) ago. Returned from cache with no request.
- `stale`: the last good copy, older than the TTL.
- `fallback`: no fetch has succeeded yet; the bundled `resources/pixelforge/pricing-fallback.json`, with a null `fetchedAt`.

`PricingCatalog::cached()` returns the last good copy (fresh or stale by age) or the bundled one. It never fetches or takes the lock. A page that a poll reloads uses `cached()` ([0010](0010-live-status-by-inertia-polling.md)). A stored estimate uses `current()`.

Fetching:

- A fetch fails on a non-2xx, a connection error or timeout, an unmappable body, a missing driver or key (`PixelforgeNotConfigured`), or a response that `PriceList` refuses (for example a rate `Rates` refuses, or a bad variance). It logs a warning, never throws, and never replaces the last good copy.
- After a failure, no fetch for 60 s, or for a longer `Retry-After` up to one hour (key `pixelforge.pricing.failed`).
- One fetch at a time, under the cache lock `pixelforge.pricing.fetch` (up to 30 s). A caller that finds it taken makes no request and gets the stale or fallback copy. The cache store must support locks.
- The cache holds plain arrays (the decoded response and a Unix fetch time) under `pixelforge.pricing.last_good`, with no expiry. An entry that does not parse counts as none.

The variance is an integer of basis points (`0.15` is 1500, range 0–9999). A JSON number becomes its shortest decimal string via `var_export`; a string is read as is. It must match `0` or `0.` plus 1 to 4 digits, else the fetch fails. The estimator uses basis points as integers.

Rejected options:

- Throw when Pixelforge fails: the form would lose its estimate.
- A scheduled refresh job: on-demand reads with a TTL are enough.
- Serialize `PriceList` into the cache: a class change on deploy would break the entry.

## Consequences

- A stored estimate can use prices up to an hour old, or older when Pixelforge is down. A shown estimate (`cached()`) can be older still. `source` lets the screen say so.
- `resources/pixelforge/pricing-fallback.json` must change when Pixelforge publishes new prices.
- A price change that breaks these rules is refused, and the app keeps the last good copy; the log shows it.
- A variance with more than 4 decimal places needs a new ADR.
