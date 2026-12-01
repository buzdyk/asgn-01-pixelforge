# 0022. Arch tests hold app/ to the Pest presets with no exemption

Status: accepted
Date: 2026-12-01

## Context

The rules of the team (no debug call, no weak hash or random, no native sleep, no float for money, ADR [0002](0002-money-is-an-integer-count-of-nanodollars.md)) had no check on the code. Pest ships the `php()`, `laravel()` and `security()` arch presets. The `laravel()` preset also fixes a layout: an enum is in `App\Enums`, a `Throwable` in `App\Exceptions`, an Eloquent model in `App\Models`, a console command ends in `Command`, and a controller has only resource methods or `__invoke`.

## Decision

- The `Arch` suite (`tests/Arch/`) runs the `php()`, `laravel()` and `security()` presets of the installed Pest over `App`. No class is exempt. A finding changes the code, not the preset.
- An enum or an exception of one area sits in a sub-namespace of `App\Enums` or `App\Exceptions` named after the area, under the same path it had in `App`: `App\Pixelforge\Errors\NotFound` is `App\Exceptions\Pixelforge\Errors\NotFound`, `App\Pricing\TokenType` is `App\Enums\Pricing\TokenType`.
- An action that is not a resource method is an invokable controller of its own, for example `RetryGenerationController`.
- Three project rules sit beside the presets: no native sleep in `App` (the `Sleep` facade is allowed); no float type, `(float)` cast, `floatval` or float literal in the money code, found by a PHP token scan; and each class under `tests/` whose name ends in `Test` extends `Tests\TestCase`. A Pest test file is bound to `Tests\TestCase` in `tests/Pest.php`.

Rejected options:

- `ignoring()` for the classes that broke a preset: each exemption hides a later break in the same class.
- A flat `App\Exceptions` and `App\Enums`: the name of a class then does not show its area.
- A test-class rule by Pest `arch()` with `ignoring()` for the helper classes: a list to keep up when a helper is added.

## Consequences

- A new enum, exception, model or command goes where the preset expects it, or the suite fails.
- A new money class in `app/Money/`, `app/Pricing/`, `app/Enums/Pricing/` or `app/Exceptions/{Money,Pricing}/` falls under the float scan.
- A PHPUnit test class boots the app, since `Tests\TestCase` is a Laravel test case.
- `declare(strict_types=1)` and the `strict()` preset are not part of this suite.
