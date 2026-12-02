# 0022. Arch tests hold app/ to the Pest presets with no exemption

Status: accepted
Date: 2026-12-01

## Context

The team rules (no debug calls, no weak hash or random, no native sleep, no float for money per [0002](0002-money-is-an-integer-count-of-nanodollars.md)) need a check. Pest ships `php()`, `laravel()` and `security()` arch presets. `laravel()` also fixes a layout: enums in `App\Enums`, throwables in `App\Exceptions`, models in `App\Models`, commands ending in `Command`, and controllers with only resource methods or `__invoke`.

## Decision

- The `Arch` suite (`tests/Arch/`) runs `php()`, `laravel()` and `security()` over `App`. No class is exempt; a finding changes the code.
- An area's enums and exceptions sit in a sub-namespace of `App\Enums` or `App\Exceptions` mirroring their old path: `App\Exceptions\Pixelforge\Errors\NotFound`, `App\Enums\Pricing\TokenType`.
- A non-resource action is its own invokable controller, for example `RetryGenerationController`.
- Three project rules sit beside the presets: no native sleep in `App` (the `Sleep` facade is allowed); no float type, `(float)`, `floatval` or float literal in money code, found by a token scan; each class under `tests/` ending in `Test` extends `Tests\TestCase`. Pest test files are bound to `Tests\TestCase` in `tests/Pest.php`.

Rejected options:

- `ignoring()` for classes that break a preset: each exemption hides later breaks in that class.
- Flat `App\Exceptions` and `App\Enums`: the class name no longer shows its area.

## Consequences

- A new enum, exception, model or command goes where the preset expects, or the suite fails.
- New classes in `app/Money/`, `app/Pricing/`, `app/Enums/Pricing/` or `app/Exceptions/{Money,Pricing}/` fall under the float scan.
- `declare(strict_types=1)` and the `strict()` preset are not part of this suite.
