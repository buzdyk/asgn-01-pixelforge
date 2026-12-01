<?php

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Pixelforge\Fake\FakeGeneration;
use App\Pixelforge\Fake\FakeUsageMaker;

/**
 * The usage of an unsaved fake generation: the usage maker reads only the prompt, the size, the
 * quality and the refs.
 *
 * @return array<string, int>
 */
function fakeUsageOf(string $prompt, GenerationSize $size, GenerationQuality $quality, int $refs = 0): array
{
    $generation = new FakeGeneration;
    $generation->forceFill([
        'prompt' => $prompt,
        'size' => $size,
        'quality' => $quality,
        'reference_images' => array_fill(0, $refs, 'https://example.com/ref.png'),
    ]);

    return FakeUsageMaker::make($generation);
}

it('counts the text tokens as round(ceil(chars / 4) × factor), at least 1', function (int $characters, float $factor, int $tokens) {
    expect(FakeUsageMaker::inputTextTokens($characters, $factor))->toBe($tokens);
})->with([
    '400 chars, low end' => [400, 0.85, 85],
    '400 chars, high end' => [400, 1.15, 115],
    '400 chars, no variance' => [400, 1.0, 100],
    '10 chars round up to 3' => [10, 1.0, 3],
    '6 chars, low end' => [6, 0.85, 2],
    '1 char, low end' => [1, 0.85, 1],
    'no chars' => [0, 1.0, 1],
]);

it('makes the usage of the pricing table', function (GenerationSize $size, GenerationQuality $quality, int $output, int $minReasoning, int $maxReasoning) {
    $usage = fakeUsageOf(str_repeat('a', 400), $size, $quality, refs: 3);

    expect(array_keys($usage))->toBe(['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens', 'total_tokens'])
        ->and($usage['input_text_tokens'])->toBeBetween(85, 115)
        ->and($usage['input_image_tokens'])->toBe(3 * 765)
        ->and($usage['output_tokens'])->toBe($output)
        ->and($usage['reasoning_tokens'])->toBeBetween($minReasoning, $maxReasoning)
        ->and($usage['total_tokens'])->toBe($usage['input_text_tokens'] + $usage['input_image_tokens'] + $usage['output_tokens'] + $usage['reasoning_tokens']);
})->with([
    'low square' => [GenerationSize::Square, GenerationQuality::Low, 280, 0, 500],
    'low landscape' => [GenerationSize::Landscape, GenerationQuality::Low, 420, 0, 500],
    'medium square' => [GenerationSize::Square, GenerationQuality::Medium, 1100, 200, 2000],
    'medium portrait' => [GenerationSize::Portrait, GenerationQuality::Medium, 1650, 200, 2000],
    'high square' => [GenerationSize::Square, GenerationQuality::High, 4300, 1000, 8000],
    'high landscape' => [GenerationSize::Landscape, GenerationQuality::High, 6450, 1000, 8000],
]);

it('counts characters, not bytes, and no refs as 0 image tokens', function () {
    // ceil(8 / 4) = 2, and round(2 × [0.85, 1.15]) is 2.
    $usage = fakeUsageOf(str_repeat('ü', 8), GenerationSize::Square, GenerationQuality::Low);

    expect($usage['input_text_tokens'])->toBe(2)
        ->and($usage['input_image_tokens'])->toBe(0);
});
