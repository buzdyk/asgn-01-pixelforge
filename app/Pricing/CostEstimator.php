<?php

namespace App\Pricing;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\Pricing\TokenType;
use App\Money\Money;
use InvalidArgumentException;
use OverflowException;

/**
 * Turns a prompt, a size, a quality and a reference image count into the min/max cost of a
 * generation, with the values of a price list (ADR 0006). Integer math only (ADR 0002).
 */
final class CostEstimator
{
    private const BASIS_POINTS = 10_000;

    public function __construct(private readonly CostCalculator $calculator = new CostCalculator) {}

    /**
     * @throws InvalidArgumentException
     */
    public function estimate(
        PriceList $prices,
        string $prompt,
        GenerationSize $size,
        GenerationQuality $quality,
        int $referenceImageCount,
    ): Estimate {
        if ($referenceImageCount < 0) {
            throw new InvalidArgumentException("The reference image count must be 0 or more, got {$referenceImageCount}.");
        }

        if (! mb_check_encoding($prompt, 'UTF-8')) {
            throw new InvalidArgumentException('The prompt is not valid UTF-8.');
        }

        $tokens = [
            TokenType::InputText->value => self::textTokens($prices, $prompt),
            TokenType::InputImage->value => self::imageTokens($prices, $referenceImageCount),
            TokenType::Output->value => self::exactly($prices->outputTokens($quality, $size)),
            TokenType::Reasoning->value => $prices->reasoningTokens($quality),
        ];

        try {
            $min = $this->calculator->calculate(Usage::fromArray(array_map(fn (TokenRange $range) => $range->min, $tokens)), $prices->rates);
            $max = $this->calculator->calculate(Usage::fromArray(array_map(fn (TokenRange $range) => $range->max, $tokens)), $prices->rates);
        } catch (OverflowException $e) {
            throw new InvalidArgumentException('The inputs are too large to estimate.', previous: $e);
        }

        return new Estimate(
            providerMin: $min->providerCost,
            providerMax: $max->providerCost,
            userMin: $min->userCharge,
            userMax: $max->userCharge,
            tokens: $tokens,
            source: $prices->source,
            userMinParts: self::userParts($min),
            userMaxParts: self::userParts($max),
        );
    }

    /**
     * The user amount of each provider line. Each rate is a multiple of 4 nanodollars (ADR 0002),
     * so each markup is exact and the parts add up to the user charge.
     *
     * @return array<string, Money>
     */
    private static function userParts(Cost $cost): array
    {
        return array_map(CostCalculator::markUp(...), $cost->lines);
    }

    /**
     * The text tokens of the prompt: its characters (not bytes) per token, rounded up, then
     * widened by the variance, down for the min and up for the max.
     */
    private static function textTokens(PriceList $prices, string $prompt): TokenRange
    {
        $estimate = self::ceilDiv(mb_strlen($prompt, 'UTF-8'), $prices->charactersPerTextToken);
        $bp = $prices->textTokenVarianceBasisPoints;

        return new TokenRange(
            intdiv($estimate * (self::BASIS_POINTS - $bp), self::BASIS_POINTS),
            self::ceilDiv($estimate * (self::BASIS_POINTS + $bp), self::BASIS_POINTS),
        );
    }

    private static function imageTokens(PriceList $prices, int $count): TokenRange
    {
        $perImage = $prices->tokensPerReferenceImage;

        // An int overflow in PHP silently becomes a float.
        if ($perImage !== 0 && $count > intdiv(PHP_INT_MAX, $perImage)) {
            throw new InvalidArgumentException("The reference image count of {$count} is too large to estimate.");
        }

        return self::exactly($perImage * $count);
    }

    private static function exactly(int $tokens): TokenRange
    {
        return new TokenRange($tokens, $tokens);
    }

    /** The quotient of two counts of 0 or more, rounded up. */
    private static function ceilDiv(int $dividend, int $divisor): int
    {
        return intdiv($dividend, $divisor) + ($dividend % $divisor === 0 ? 0 : 1);
    }
}
