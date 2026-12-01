<?php

namespace App\Casts;

use App\Exceptions\Money\InvalidMoney;
use App\Money\Money;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A bigint column of nanodollars as Money, and null as null.
 *
 * @implements CastsAttributes<Money|null, mixed>
 */
final class MoneyCast implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Money
    {
        if ($value === null) {
            return null;
        }

        // A driver may return a bigint as a string of digits; FILTER_VALIDATE_INT refuses one past the int range.
        if (is_string($value)) {
            $value = filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) ?? $value;
        }

        return Money::ofNanos($value);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?int
    {
        if ($value === null) {
            return null;
        }

        if (! $value instanceof Money) {
            throw InvalidMoney::wrongType(Money::class.' or null', $value);
        }

        return $value->nanos();
    }
}
