<?php

namespace App\Enums;

use App\Money\Money;

/**
 * The fixed packs of the Buy credits dialog (ASGN-39). The form sends the key; the server reads
 * the amount from here, never from the request.
 */
enum CreditPack: string
{
    case Usd5 = 'usd_5';
    case Usd10 = 'usd_10';
    case Usd25 = 'usd_25';

    public function amount(): Money
    {
        // Nanodollars (ADR 0002).
        return Money::ofNanos(match ($this) {
            self::Usd5 => 5_000_000_000,
            self::Usd10 => 10_000_000_000,
            self::Usd25 => 25_000_000_000,
        });
    }

    /**
     * The packs as the shared prop creditPacks: the key and the display string of the amount.
     *
     * @return list<array{key: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $pack): array => ['key' => $pack->value, 'label' => $pack->amount()->format()],
            self::cases(),
        );
    }
}
