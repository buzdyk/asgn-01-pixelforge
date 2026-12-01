<?php

namespace App\Pricing;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\Pricing\PriceSource;
use App\Exceptions\Pricing\InvalidRateException;
use Carbon\CarbonImmutable;
use UnexpectedValueException;

/**
 * The current rates and token tables of Pixelforge, for the estimate only (ADR 0006). A charge
 * uses the rates of the generation itself.
 */
final readonly class PriceList
{
    /**
     * @param  array<string, array<string, int>>  $outputTokens  keyed by Quality value, then Size value
     * @param  array<string, TokenRange>  $reasoningTokens  keyed by Quality value
     */
    private function __construct(
        public Rates $rates,
        public int $charactersPerTextToken,
        public int $textTokenVarianceBasisPoints,
        public int $tokensPerReferenceImage,
        private array $outputTokens,
        private array $reasoningTokens,
        public PriceSource $source,
        public ?CarbonImmutable $fetchedAt,
    ) {}

    /**
     * Reads a response of GET /v1/pricing. Extra keys are ignored.
     *
     * @param  array<array-key, mixed>  $response
     *
     * @throws UnexpectedValueException
     * @throws InvalidRateException
     */
    public static function fromArray(array $response, PriceSource $source, ?CarbonImmutable $fetchedAt): self
    {
        if (($response['currency'] ?? null) !== 'usd') {
            throw new UnexpectedValueException('The price list is not in usd.');
        }

        if (($response['unit'] ?? null) !== 'per_1m_tokens') {
            throw new UnexpectedValueException('The rates of the price list are not per_1m_tokens.');
        }

        $tokens = self::object($response, 'tokens');
        $output = self::object($tokens, 'output', 'tokens.');
        $reasoning = self::object($tokens, 'reasoning', 'tokens.');

        $outputTokens = [];
        $reasoningTokens = [];

        foreach (GenerationQuality::cases() as $quality) {
            $sizes = self::object($output, $quality->value, 'tokens.output.');

            foreach (GenerationSize::cases() as $size) {
                $outputTokens[$quality->value][$size->value] = self::count($sizes, $size->value, "output.{$quality->value}.");
            }

            $range = self::object($reasoning, $quality->value, 'tokens.reasoning.');
            $min = self::count($range, 'min', "reasoning.{$quality->value}.");
            $max = self::count($range, 'max', "reasoning.{$quality->value}.");

            if ($min > $max) {
                throw new UnexpectedValueException("tokens.reasoning.{$quality->value} has a min of {$min} above its max of {$max}.");
            }

            $reasoningTokens[$quality->value] = new TokenRange($min, $max);
        }

        $charactersPerTextToken = self::count($tokens, 'characters_per_text_token');

        if ($charactersPerTextToken === 0) {
            throw new UnexpectedValueException('tokens.characters_per_text_token is 0.');
        }

        return new self(
            rates: Rates::fromArray(self::object($response, 'rates')),
            charactersPerTextToken: $charactersPerTextToken,
            textTokenVarianceBasisPoints: self::basisPoints($tokens['text_token_variance'] ?? null),
            tokensPerReferenceImage: self::count($tokens, 'per_reference_image'),
            outputTokens: $outputTokens,
            reasoningTokens: $reasoningTokens,
            source: $source,
            fetchedAt: $fetchedAt,
        );
    }

    public function outputTokens(GenerationQuality $quality, GenerationSize $size): int
    {
        return $this->outputTokens[$quality->value][$size->value];
    }

    public function reasoningTokens(GenerationQuality $quality): TokenRange
    {
        return $this->reasoningTokens[$quality->value];
    }

    /**
     * A fraction from 0 to under 1 as basis points: 0.15 -> 1500. A JSON number arrives as a
     * float, so it is read through its shortest decimal string ("0.15"), never by float
     * arithmetic. More than 4 decimal places, a negative value or 1 and more are refused.
     */
    private static function basisPoints(mixed $value): int
    {
        $decimal = match (true) {
            is_float($value) && ! is_finite($value) => throw new UnexpectedValueException('tokens.text_token_variance is not a finite number.'),
            is_int($value), is_float($value) => json_encode($value, JSON_THROW_ON_ERROR),
            is_string($value) => $value,
            default => throw new UnexpectedValueException('tokens.text_token_variance is '.get_debug_type($value).', expected a number.'),
        };

        if (preg_match('/^0(?:\.(\d{1,4}))?$/D', $decimal, $matches) !== 1) {
            throw new UnexpectedValueException("tokens.text_token_variance of {$decimal} is not from 0 to under 1 with at most 4 decimal places.");
        }

        return (int) str_pad($matches[1] ?? '', 4, '0');
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function count(array $data, string $key, string $path = ''): int
    {
        $value = $data[$key] ?? null;

        if (! is_int($value) || $value < 0) {
            throw new UnexpectedValueException("tokens.{$path}{$key} is not a count of 0 or more.");
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function object(array $data, string $key, string $path = ''): array
    {
        $value = $data[$key] ?? null;

        if (! is_array($value)) {
            throw new UnexpectedValueException("The price list has no object {$path}{$key}.");
        }

        return $value;
    }
}
