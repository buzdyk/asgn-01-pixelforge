# 0006. The price list of the estimate

Status: accepted
Date: 2026-12-01

## Context

The estimate (ASGN-11) needs the current rates and token tables of Pixelforge. `GET /v1/pricing` returns them. The values change rarely, and the estimate must still work when Pixelforge is slow, down or not configured, for example on a fresh deploy. A charge never uses this list: it uses the `rates` of the generation itself (ASGN-47).

The API sends `tokens.text_token_variance` as a JSON number, for example `0.15`. PHP decodes it as a float. ADR 0002 rules out a float in the math of an amount of money, and the estimate is an amount of money.

## Decision

`App\Pricing\PricingCatalog::current()` returns a `PriceList`. Its `source` says where it comes from:

- `fresh`: fetched less than `services.pixelforge.pricing_ttl` seconds ago (3600). A fresh copy in the cache is returned with no request.
- `stale`: the last good copy, older than the TTL. The fetch failed, or the caller made none.
- `fallback`: no fetch has succeeded yet. The bundled copy of the published values in `resources/pixelforge/pricing-fallback.json` is used. Its `fetchedAt` is null.

`PricingCatalog::cached()` returns the last good copy, `fresh` or `stale` by its age, else the bundled copy. It never fetches and never takes the lock. A page that shows an estimate and that a poll reloads uses `cached()`, so the poll never waits on Pixelforge (ADR 0010). An estimate that the app stores uses `current()`.

A fetch fails on a non-2xx answer, a connection error or a timeout, a body that does not map, a missing driver or API key (`PixelforgeNotConfigured`), and on an invalid response: a response that `App\Pricing\PriceList` refuses, for example a rate that `App\Pricing\Rates` refuses (ADR 0002) or a variance that breaks the rule below. A failed fetch logs a warning and never throws. It never replaces the last good copy. After it, no fetch is made for 60 s, or for the `Retry-After` of the answer when that is longer, up to one hour, so a down Pixelforge is not asked on each page load. One fetch runs at a time: it holds the cache lock `pixelforge.pricing.fetch` for up to 30 s. A caller that finds the lock taken does not wait: it makes no request, logs nothing, and gets the stale or the fallback copy. The cache store must support locks.

The cache holds plain arrays, not PHP objects: the decoded response and its fetch time as a Unix timestamp, under `pixelforge.pricing.last_good`, with no expiry. The age decides between fresh and stale. A cached entry that does not parse counts as none. The key `pixelforge.pricing.failed` holds the pause after a failed fetch.

The text token variance is an integer of basis points: `0.15` is 1500, from 0 to 9999. It is read from its decimal string, never by float arithmetic. A JSON number is turned into its shortest decimal string with `var_export` (`0.15` gives `"0.15"`), and a string is read as it is. The string must be `0` or `0.` followed by 1 to 4 digits. Thus a value with more than 4 decimal places, a negative value, or a value of 1 or more fails the fetch. The estimator works with these basis points as integers too.

Rejected options:

- Hold the variance as a float: ADR 0002.
- Throw when Pixelforge fails: the form would lose its estimate whenever Pixelforge is down.
- A scheduled refresh job: a read on demand with a TTL is enough at this size.
- Serialize the `PriceList` into the cache: a deploy that changes the class would break the cached entry.

## Consequences

- An estimate that the app stores can use prices up to one hour old, or older when Pixelforge is down. A shown estimate (`cached()`) can be older still, or the bundled copy, until a caller of `current()` fetches. It is an estimate only, so this is acceptable. The `source` lets the screen say so: the Generate form (ASGN-27) and the cost of "Try again" (ASGN-74).
- When Pixelforge publishes new prices, `resources/pixelforge/pricing-fallback.json` must change with them. Until then, a fresh deploy with Pixelforge down estimates with the old values.
- A price change that breaks the rules above is refused, and the app goes on with the last good copy. The warning in the log shows it.
- A variance with more than 4 decimal places needs a new ADR.
