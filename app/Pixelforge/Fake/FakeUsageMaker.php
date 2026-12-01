<?php

namespace App\Pixelforge\Fake;

use App\Models\FakeGeneration;
use Random\IntervalBoundary;
use Random\Randomizer;

/**
 * The usage of a succeeded fake generation, by the token tables of GET /v1/pricing
 * (FakePixelforge::TOKENS): the text tokens of the prompt within the variance, 765 tokens per
 * reference image, the output tokens of the size and quality, and the reasoning tokens at random
 * within the range of the quality.
 */
final class FakeUsageMaker
{
    /**
     * @return array{input_text_tokens: int, input_image_tokens: int, output_tokens: int, reasoning_tokens: int, total_tokens: int}
     */
    public static function make(FakeGeneration $generation): array
    {
        $tokens = FakePixelforge::TOKENS;
        $variance = $tokens['text_token_variance'];
        $reasoning = $tokens['reasoning'][$generation->quality->value];
        $randomizer = new Randomizer;

        $usage = [
            'input_text_tokens' => self::inputTextTokens(
                mb_strlen($generation->prompt),
                $randomizer->getFloat(1 - $variance, 1 + $variance, IntervalBoundary::ClosedClosed),
            ),
            'input_image_tokens' => $tokens['per_reference_image'] * count($generation->reference_images),
            'output_tokens' => $tokens['output'][$generation->quality->value][$generation->size->value],
            'reasoning_tokens' => $randomizer->getInt($reasoning['min'], $reasoning['max']),
        ];

        return [...$usage, 'total_tokens' => array_sum($usage)];
    }

    /** round(ceil(chars / 4) × factor), at least 1. */
    public static function inputTextTokens(int $characters, float $factor): int
    {
        $base = (int) ceil($characters / FakePixelforge::TOKENS['characters_per_text_token']);

        return max(1, (int) round($base * $factor));
    }
}
