<?php

namespace App\Pixelforge\Data;

final readonly class Pricing
{
    /**
     * @param  array<array-key, mixed>  $tokens  The raw token tables of the API, e.g. output and reasoning.
     */
    public function __construct(
        public string $currency,
        public string $unit,
        public Rates $rates,
        public array $tokens,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            currency: Fields::string($data, 'currency'),
            unit: Fields::string($data, 'unit'),
            rates: Rates::fromArray(Fields::array($data, 'rates')),
            tokens: Fields::array($data, 'tokens'),
        );
    }
}
