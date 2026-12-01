<?php

namespace App\Pixelforge\Fake;

use App\Enums\Pixelforge\Fake\Keyword;
use App\Enums\Pixelforge\GenerationStatus;
use App\Models\FakeGeneration;
use App\Pixelforge\Data\CreateGenerationParams;
use App\Pixelforge\Data\Generation;
use App\Pixelforge\Data\GenerationPage;
use App\Pixelforge\Data\Pricing;
use App\Pixelforge\Data\UsageReport;
use App\Pixelforge\Pixelforge;
use App\Pricing\CostCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Lottery;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Pixelforge in the app, on the fake_pixelforge_generations table (ADR 0009). It answers as the
 * docs say (https://pixelforge.promptedit.dev/docs), and throws each error as the typed
 * PixelforgeRequestFailed that HttpPixelforge throws for the same answer (FakeErrors).
 *
 * Each call checks the key first (reject_key answers 401), then counts toward the requests per
 * minute (FakeRateLimit); GET /pricing is not counted toward it. A create then checks its
 * params, looks up its key for a replay, and under the lock checks the daily and the concurrency
 * limits.
 */
final class FakePixelforge implements Pixelforge
{
    /** USD per 1M tokens, the documented rates. */
    public const RATES = [
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ];

    /** The token tables of GET /v1/pricing. */
    public const TOKENS = [
        'characters_per_text_token' => 4,
        'text_token_variance' => 0.15,
        'per_reference_image' => 765,
        'output' => [
            'low' => ['1024x1024' => 280, '1536x1024' => 420, '1024x1536' => 420],
            'medium' => ['1024x1024' => 1100, '1536x1024' => 1650, '1024x1536' => 1650],
            'high' => ['1024x1024' => 4300, '1536x1024' => 6450, '1024x1536' => 6450],
        ],
        'reasoning' => [
            'low' => ['min' => 0, 'max' => 500],
            'medium' => ['min' => 200, 'max' => 2000],
            'high' => ['min' => 1000, 'max' => 8000],
        ],
    ];

    /** The image of each succeeded generation, a file of public/. */
    public const PLACEHOLDER_IMAGE = 'fake-pixelforge-placeholder.png';

    /** Generations queued or processing at once. */
    private const CONCURRENCY_LIMIT = 3;

    /** With random failures on, 1 create in 20 answers 503 overloaded. */
    private const OVERLOADED_ODDS = 20;

    /** The key of the advisory lock that makes the limit check and the insert of a create atomic. */
    private const CREATE_LOCK = 0x50_46_47_45_4E; // "PFGEN"

    private const DEFAULT_LIMIT = 20;

    /** The days of a usage report, both ends included. */
    private const MAX_USAGE_DAYS = 92;

    private readonly FakeRateLimit $rateLimit;

    /**
     * @param  int  $dailyLimit  Generations created per UTC day.
     * @param  bool  $rejectKey  Answer each call 401 invalid_api_key, as for a revoked key.
     */
    public function __construct(
        private readonly CostCalculator $costs,
        private readonly bool $randomFailures,
        Cache $cache,
        int $ratePerMinute = 60,
        private readonly int $dailyLimit = 500,
        private readonly bool $rejectKey = false,
    ) {
        $this->rateLimit = new FakeRateLimit($cache, $ratePerMinute);
    }

    public function createGeneration(CreateGenerationParams $params, string $idempotencyKey): Generation
    {
        $this->admit('POST', '/generations');

        $errors = FakeValidation::errors($params);

        if ($errors !== []) {
            throw FakeErrors::validationFailed('POST', '/generations', $errors);
        }

        $paramsHash = self::paramsHash($params);
        $stored = FakeGeneration::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($stored !== null) {
            return self::replay($stored, $paramsHash);
        }

        $keywords = Keyword::inPrompt($params->prompt);

        if (in_array(Keyword::Blocked, $keywords, true)) {
            throw FakeErrors::contentPolicyViolation();
        }

        if (in_array(Keyword::Overloaded, $keywords, true) || $this->randomlyOverloaded($keywords)) {
            throw FakeErrors::overloaded();
        }

        try {
            $created = DB::transaction(function () use ($params, $idempotencyKey, $paramsHash, $keywords): Generation|FakeGeneration {
                DB::select('select pg_advisory_xact_lock(?)', [self::CREATE_LOCK]);

                // A create with the same key may have stored its row since the lookup above:
                // answer as its replay, before its row counts toward the limit.
                $stored = FakeGeneration::query()->where('idempotency_key', $idempotencyKey)->first();

                if ($stored !== null) {
                    return self::replay($stored, $paramsHash);
                }

                // Before the concurrency check: a full day is not helped by a free slot.
                $today = now()->utc()->toImmutable()->startOfDay();
                $createdToday = FakeGeneration::query()
                    ->where('created_at', '>=', $today)
                    ->where('created_at', '<', $today->addDay())
                    ->count();

                if ($createdToday >= $this->dailyLimit) {
                    throw FakeErrors::dailyLimitExceeded();
                }

                $active = FakeGeneration::query()
                    ->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing])
                    ->count();

                if ($active >= self::CONCURRENCY_LIMIT) {
                    throw FakeErrors::concurrencyLimitExceeded();
                }

                return self::store($params, $idempotencyKey, $paramsHash, $keywords);
            });
        } catch (UniqueConstraintViolationException) {
            // A create with the same key stored its row first: answer as its replay.
            return self::replay(
                FakeGeneration::query()->where('idempotency_key', $idempotencyKey)->firstOrFail(),
                $paramsHash,
            );
        }

        if ($created instanceof Generation) {
            return $created;
        }

        // After the commit, so that the queue worker finds the row.
        AdvanceFakeGeneration::afterCreate($created);

        return Generation::fromArray($created->toApi());
    }

    public function getGeneration(string $id): Generation
    {
        $this->admit('GET', '/generations/'.rawurlencode($id));

        $generation = FakeGeneration::query()->find($id) ?? throw FakeErrors::notFound($id);

        return Generation::fromArray($generation->toApi());
    }

    public function listGenerations(?int $limit = null, ?GenerationStatus $status = null, ?string $cursor = null): GenerationPage
    {
        if ($limit !== null && ($limit < 1 || $limit > 100)) {
            throw new InvalidArgumentException("The limit must be from 1 to 100, got {$limit}.");
        }

        $this->admit('GET', '/generations');

        $limit ??= self::DEFAULT_LIMIT;

        $rows = FakeGeneration::query()
            ->when($status, fn (Builder $query, GenerationStatus $status) => $query->where('status', $status))
            ->when($cursor, function (Builder $query, string $cursor): void {
                [$createdAt, $id] = self::decodeCursor($cursor);
                $query->whereRaw('(created_at, id) < (?, ?)', [$createdAt, $id]);
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        $page = $rows->take($limit);
        $last = $page->last();

        return GenerationPage::fromArray([
            'object' => 'list',
            'data' => $page->map(fn (FakeGeneration $generation): array => $generation->toApi())->values()->all(),
            'has_more' => $hasMore,
            'next_cursor' => $hasMore && $last !== null ? self::encodeCursor($last) : null,
        ]);
    }

    public function getPricing(): Pricing
    {
        // Not counted toward the rate limit; reject_key still answers 401.
        $this->authenticate('GET', '/pricing');

        return Pricing::fromArray([
            'object' => 'pricing',
            'currency' => 'usd',
            'unit' => 'per_1m_tokens',
            'rates' => self::RATES,
            'tokens' => self::TOKENS,
        ]);
    }

    public function getUsage(CarbonImmutable $start, CarbonImmutable $end): UsageReport
    {
        $this->admit('GET', '/usage');

        $first = $start->utc()->startOfDay();
        $last = $end->utc()->startOfDay();

        if ($last < $first) {
            throw FakeErrors::validationFailed('GET', '/usage', [
                'end_date' => ['The end date field must be a date after or equal to start date.'],
            ]);
        }

        if ((int) $first->diffInDays($last) + 1 > self::MAX_USAGE_DAYS) {
            throw FakeErrors::dateRangeTooLong();
        }

        return UsageReport::fromArray((new FakeUsage($this->costs))->report($start, $end));
    }

    /** The checks that each authenticated call passes first: the key, then the rate limit. */
    private function admit(string $method, string $path): void
    {
        $this->authenticate($method, $path);
        $this->rateLimit->hit($method, $path);
    }

    /** With reject_key, the 401 and the error line of HttpPixelforge, with no key in it. */
    private function authenticate(string $method, string $path): void
    {
        if (! $this->rejectKey) {
            return;
        }

        Log::error('Pixelforge rejected the API key. Check PIXELFORGE_API_KEY.', [
            'method' => $method,
            'path' => $path,
            'status' => 401,
        ]);

        throw FakeErrors::invalidApiKey($method, $path);
    }

    /**
     * @param  list<Keyword>  $keywords
     */
    private function randomlyOverloaded(array $keywords): bool
    {
        return $this->randomFailures
            && ! in_array(Keyword::Succeed, $keywords, true)
            && Lottery::odds(1, self::OVERLOADED_ODDS)->choose() === true;
    }

    /**
     * @param  list<Keyword>  $keywords
     */
    private static function store(CreateGenerationParams $params, string $idempotencyKey, string $paramsHash, array $keywords): FakeGeneration
    {
        $generation = new FakeGeneration;

        $generation->forceFill([
            'id' => 'gen_'.Str::ulid(),
            'status' => GenerationStatus::Queued,
            'prompt' => $params->prompt,
            'size' => $params->size,
            'quality' => $params->quality,
            'reference_images' => $params->referenceImages,
            'metadata' => $params->metadata,
            'image_url' => null,
            'image_url_expires_at' => null,
            'usage' => null,
            'rates' => self::RATES,
            'error' => null,
            'idempotency_key' => $idempotencyKey,
            'params_hash' => $paramsHash,
            'keywords' => array_map(fn (Keyword $keyword): string => $keyword->value, $keywords),
            'created_at' => now()->utc()->startOfSecond(),
            'started_at' => null,
            'completed_at' => null,
        ])->save();

        return $generation;
    }

    /** The stored generation as it is now, or 409 when the key came with other parameters. */
    private static function replay(FakeGeneration $stored, string $paramsHash): Generation
    {
        if (! hash_equals($stored->params_hash, $paramsHash)) {
            throw FakeErrors::idempotencyKeyReused();
        }

        return Generation::fromArray($stored->toApi(), replayed: true);
    }

    /** The parameters of a create, with the defaults filled in; the order of the metadata keys does not count. */
    private static function paramsHash(CreateGenerationParams $params): string
    {
        $metadata = $params->metadata;
        ksort($metadata, SORT_STRING);

        return hash('sha256', json_encode([
            'prompt' => $params->prompt,
            'size' => $params->size->value,
            'quality' => $params->quality->value,
            'reference_images' => $params->referenceImages,
            'metadata' => (object) $metadata,
        ], JSON_THROW_ON_ERROR));
    }

    /** base64url of the JSON [created_at, id] of the last generation of a page. */
    private static function encodeCursor(FakeGeneration $last): string
    {
        $json = json_encode([$last->created_at->utc()->format('Y-m-d H:i:s'), $last->id], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * @return array{string, string}
     */
    private static function decodeCursor(string $cursor): array
    {
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $value = $json === false ? null : json_decode($json, true);

        if (! is_array($value) || count($value) !== 2 || ! is_string($value[0] ?? null) || ! is_string($value[1] ?? null)
            || ! CarbonImmutable::canBeCreatedFromFormat($value[0], 'Y-m-d H:i:s')) {
            throw FakeErrors::validationFailed('GET', '/generations', [
                'cursor' => ['The cursor is not a next_cursor of the list.'],
            ]);
        }

        return [$value[0], $value[1]];
    }
}
