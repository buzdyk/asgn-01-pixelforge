<?php

namespace Tests\Feature\Pixelforge\Fake;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Pixelforge\Fake\FakeGeneration;
use App\Pixelforge\Fake\FakePixelforge;
use App\Pixelforge\GenerationStatus;
use App\Pricing\CostCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The fake driver and rows of its store, for the tests of the fake.
 */
final class FakeRows
{
    /**
     * The fake with the documented limits by default, on the cache store of the tests (array).
     */
    public static function pixelforge(
        bool $randomFailures = false,
        int $ratePerMinute = 60,
        int $dailyLimit = 500,
        bool $rejectKey = false,
        ?Repository $cache = null,
    ): FakePixelforge {
        return new FakePixelforge(
            costs: new CostCalculator,
            randomFailures: $randomFailures,
            cache: $cache ?? Cache::store(),
            ratePerMinute: $ratePerMinute,
            dailyLimit: $dailyLimit,
            rejectKey: $rejectKey,
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function store(array $attributes = []): FakeGeneration
    {
        $generation = new FakeGeneration;

        $generation->forceFill([
            'id' => 'gen_'.Str::ulid(),
            'status' => GenerationStatus::Queued,
            'prompt' => 'A lighthouse on a cliff at dawn',
            'size' => GenerationSize::Square,
            'quality' => GenerationQuality::Medium,
            'reference_images' => [],
            'metadata' => [],
            'image_url' => null,
            'image_url_expires_at' => null,
            'usage' => null,
            'rates' => FakePixelforge::RATES,
            'error' => null,
            'idempotency_key' => (string) Str::uuid(),
            'params_hash' => 'unused',
            'keywords' => [],
            'created_at' => now(),
            'started_at' => null,
            'completed_at' => null,
            ...$attributes,
        ])->save();

        return $generation;
    }

    /**
     * A succeeded row with its usage, completed at $completedAt.
     *
     * @param  array{int, int, int, int}  $tokens  input text, input image, output, reasoning
     * @param  array<string, mixed>  $attributes
     */
    public static function succeeded(CarbonImmutable $completedAt, array $tokens, array $attributes = []): FakeGeneration
    {
        [$inputText, $inputImage, $output, $reasoning] = $tokens;

        return self::store([
            'status' => GenerationStatus::Succeeded,
            'image_url' => 'https://pixelforge.test/images/x.png',
            'image_url_expires_at' => $completedAt->addDay(),
            'usage' => [
                'input_text_tokens' => $inputText,
                'input_image_tokens' => $inputImage,
                'output_tokens' => $output,
                'reasoning_tokens' => $reasoning,
                'total_tokens' => $inputText + $inputImage + $output + $reasoning,
            ],
            'created_at' => $completedAt->subSeconds(20),
            'started_at' => $completedAt->subSeconds(15),
            'completed_at' => $completedAt,
            ...$attributes,
        ]);
    }
}
