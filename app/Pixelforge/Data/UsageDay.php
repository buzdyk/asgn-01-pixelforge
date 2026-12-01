<?php

namespace App\Pixelforge\Data;

use Carbon\CarbonImmutable;

final readonly class UsageDay
{
    /**
     * @param  ?CarbonImmutable  $date  The UTC day, or null for the total of a report.
     * @param  string  $costUsd  The exact decimal string of the API, e.g. "0.169080000".
     */
    public function __construct(
        public ?CarbonImmutable $date,
        public int $generations,
        public int $inputTextTokens,
        public int $inputImageTokens,
        public int $outputTokens,
        public int $reasoningTokens,
        public string $costUsd,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            date: Fields::nullableDate($data, 'date'),
            generations: Fields::int($data, 'generations'),
            inputTextTokens: Fields::int($data, 'input_text_tokens'),
            inputImageTokens: Fields::int($data, 'input_image_tokens'),
            outputTokens: Fields::int($data, 'output_tokens'),
            reasoningTokens: Fields::int($data, 'reasoning_tokens'),
            costUsd: Fields::string($data, 'cost_usd'),
        );
    }
}
