<?php

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\Pixelforge\GenerationStatus;
use App\Exceptions\Pixelforge\Errors\ConcurrencyLimitExceeded;
use App\Exceptions\Pixelforge\Errors\ContentPolicyViolation;
use App\Exceptions\Pixelforge\Errors\IdempotencyKeyReused;
use App\Exceptions\Pixelforge\Errors\NotFound;
use App\Exceptions\Pixelforge\Errors\Overloaded;
use App\Exceptions\Pixelforge\PixelforgeRequestFailed;
use App\Models\FakeGeneration;
use App\Pixelforge\Data\CreateGenerationParams;
use App\Pixelforge\Fake\FakePixelforge;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Lottery;
use Tests\Feature\Pixelforge\Fake\FakeRows;

// The lifecycle jobs of a create have their own tests (FakeLifecycleTest).
beforeEach(fn () => Queue::fake());

afterEach(fn () => Lottery::determineResultsNormally());

it('answers an error as the http driver would and stores nothing', function (Closure $arrange, Closure $act, int $status, string $code, string $type, ?int $retryAfter, string $class, bool $retryable) {
    $arrange();
    $rows = FakeGeneration::query()->count();

    try {
        $act();
        $this->fail('The fake answered with no error.');
    } catch (PixelforgeRequestFailed $e) {
        expect($e::class)->toBe($class)
            ->and($e->retryable())->toBe($retryable)
            ->and($e->status)->toBe($status)
            ->and($e->errorCode)->toBe($code)
            ->and($e->type)->toBe($type)
            ->and($e->retryAfter)->toBe($retryAfter)
            ->and($e->getMessage())->toContain("answered {$status} {$code}: ");
    }

    expect(FakeGeneration::query()->count())->toBe($rows);
})->with([
    'the [blocked] keyword' => [
        fn () => null,
        fn () => FakeRows::pixelforge()->createGeneration(new CreateGenerationParams('A cat [blocked]'), 'key-1'),
        400, 'content_policy_violation', 'invalid_request_error', null, ContentPolicyViolation::class, false,
    ],
    'the [blocked] keyword in upper case' => [
        fn () => null,
        fn () => FakeRows::pixelforge()->createGeneration(new CreateGenerationParams('A cat [BLOCKED]'), 'key-1'),
        400, 'content_policy_violation', 'invalid_request_error', null, ContentPolicyViolation::class, false,
    ],
    'the [overloaded] keyword' => [
        fn () => null,
        fn () => FakeRows::pixelforge()->createGeneration(new CreateGenerationParams('A cat [Overloaded]'), 'key-1'),
        503, 'overloaded', 'api_error', 2, Overloaded::class, true,
    ],
    'a random 503' => [
        fn () => Lottery::alwaysWin(),
        fn () => FakeRows::pixelforge(randomFailures: true)->createGeneration(new CreateGenerationParams('A cat'), 'key-1'),
        503, 'overloaded', 'api_error', 2, Overloaded::class, true,
    ],
    'three generations queued or processing' => [
        function () {
            FakeRows::store(['status' => GenerationStatus::Queued]);
            FakeRows::store(['status' => GenerationStatus::Processing]);
            FakeRows::store(['status' => GenerationStatus::Processing]);
        },
        fn () => FakeRows::pixelforge()->createGeneration(new CreateGenerationParams('A cat'), 'key-1'),
        429, 'concurrency_limit_exceeded', 'rate_limit_error', 5, ConcurrencyLimitExceeded::class, true,
    ],
    'a known key with other params' => [
        fn () => FakeRows::pixelforge()->createGeneration(new CreateGenerationParams('A cat'), 'key-1'),
        fn () => FakeRows::pixelforge()->createGeneration(new CreateGenerationParams('A dog'), 'key-1'),
        409, 'idempotency_key_reused', 'idempotency_error', null, IdempotencyKeyReused::class, false,
    ],
    'an unknown id' => [
        fn () => null,
        fn () => FakeRows::pixelforge()->getGeneration('gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K'),
        404, 'not_found', 'invalid_request_error', null, NotFound::class, false,
    ],
]);

it('rolls no random 503 when the flag is off or the prompt has [succeed]', function (bool $randomFailures, string $prompt) {
    Lottery::alwaysWin();

    FakeRows::pixelforge($randomFailures)->createGeneration(new CreateGenerationParams($prompt), 'key-1');

    expect(FakeGeneration::query()->count())->toBe(1);
})->with([
    'flag off' => [false, 'A cat'],
    'flag on, [succeed]' => [true, 'A cat [SUCCEED]'],
]);

it('counts only queued and processing generations toward the limit', function () {
    FakeRows::store(['status' => GenerationStatus::Queued]);
    FakeRows::store(['status' => GenerationStatus::Processing]);
    FakeRows::succeeded(now()->toImmutable(), [1, 0, 280, 0]);
    FakeRows::store(['status' => GenerationStatus::Failed, 'error' => ['code' => 'internal_error', 'message' => 'Oops.']]);

    FakeRows::pixelforge()->createGeneration(new CreateGenerationParams('A cat'), 'key-1');

    expect(FakeGeneration::query()->count())->toBe(5);
});

it('stores a queued generation for a new key', function () {
    $this->travelTo('2026-11-04 14:03:11');
    $params = new CreateGenerationParams(
        prompt: 'A lighthouse [slow] [Fail]',
        size: GenerationSize::Landscape,
        quality: GenerationQuality::High,
        referenceImages: ['https://example.com/style.png'],
        metadata: ['order_id' => '1042'],
    );

    $generation = FakeRows::pixelforge()->createGeneration($params, 'key-1');

    $row = FakeGeneration::query()->sole();
    expect($row->id)->toMatch('/^gen_[0-9A-HJKMNP-TV-Z]{26}$/')
        ->and($row->status)->toBe(GenerationStatus::Queued)
        ->and($row->rates)->toEqual(FakePixelforge::RATES)
        ->and($row->idempotency_key)->toBe('key-1')
        ->and($row->keywords)->toBe(['fail', 'slow'])
        ->and($row->started_at)->toBeNull()
        ->and($row->completed_at)->toBeNull()
        ->and($generation->id)->toBe($row->id)
        ->and($generation->status)->toBe(GenerationStatus::Queued)
        ->and($generation->prompt)->toBe('A lighthouse [slow] [Fail]')
        ->and($generation->size)->toBe(GenerationSize::Landscape)
        ->and($generation->quality)->toBe(GenerationQuality::High)
        ->and($generation->referenceImages)->toBe(['https://example.com/style.png'])
        ->and($generation->metadata)->toBe(['order_id' => '1042'])
        ->and($generation->rates->output)->toBe('40.00')
        ->and($generation->usage)->toBeNull()
        ->and($generation->createdAt->toIso8601ZuluString())->toBe('2026-11-04T14:03:11Z')
        ->and($generation->startedAt)->toBeNull()
        ->and($generation->completedAt)->toBeNull()
        ->and($generation->replayed)->toBeFalse();
});

it('replays a known key with the same params as the row is now, with no limit check', function () {
    $fake = FakeRows::pixelforge();
    $params = fn () => new CreateGenerationParams('A cat', metadata: ['a' => '1', 'b' => '2']);
    $first = $fake->createGeneration($params(), 'key-1');
    FakeGeneration::query()->whereKey($first->id)->update(['status' => GenerationStatus::Processing, 'started_at' => now()]);
    FakeRows::store(['status' => GenerationStatus::Queued]);
    FakeRows::store(['status' => GenerationStatus::Queued]);

    $replay = $fake->createGeneration(new CreateGenerationParams('A cat', metadata: ['b' => '2', 'a' => '1']), 'key-1');

    expect($replay->id)->toBe($first->id)
        ->and($replay->status)->toBe(GenerationStatus::Processing)
        ->and($replay->startedAt)->not->toBeNull()
        ->and($replay->replayed)->toBeTrue()
        ->and(FakeGeneration::query()->count())->toBe(3);
});

it('makes one row when two creates with the same key run at once', function () {
    // The rival create runs on a connection of its own, so its row is committed between the
    // lookup of the key and the insert of this create, as with two requests at once.
    config(['database.connections.rival' => config('database.connections.pgsql')]);
    $rivalId = null;

    FakeGeneration::creating(function (FakeGeneration $generation) use (&$rivalId) {
        if ($rivalId !== null) {
            return;
        }

        $rival = $generation->replicate();
        $rivalId = $rival->id = 'gen_'.str_repeat('0', 25).'1';
        $rival->created_at = $generation->created_at;
        $rival->setConnection('rival')->save();
    });

    try {
        $generation = FakeRows::pixelforge()->createGeneration(new CreateGenerationParams('A cat'), 'race-key');

        expect($generation->id)->toBe($rivalId)
            ->and($generation->replayed)->toBeTrue()
            ->and(FakeGeneration::query()->where('idempotency_key', 'race-key')->count())->toBe(1);
    } finally {
        DB::connection('rival')->table('fake_pixelforge_generations')->where('idempotency_key', 'race-key')->delete();
        DB::purge('rival');
    }
});

it('replays a same-key create that a rival stored before the lock, not a 429', function () {
    // Two slots are taken. The rival create commits its row with the same key on a connection of
    // its own, after the first lookup of the key and before the lock, so the count under the lock
    // sees three active rows.
    config(['database.connections.rival' => config('database.connections.pgsql')]);
    $probe = FakeGeneration::query()->findOrFail(FakeRows::pixelforge()->createGeneration(new CreateGenerationParams('A cat'), 'probe-key')->id);
    $rival = $probe->replicate();
    $rival->id = 'gen_'.str_repeat('0', 25).'2';
    $rival->idempotency_key = 'race-key';
    $rival->created_at = $probe->created_at;
    $probe->delete();
    FakeRows::store(['status' => GenerationStatus::Queued]);
    FakeRows::store(['status' => GenerationStatus::Processing]);
    $stored = false;

    DB::listen(function (QueryExecuted $query) use ($rival, &$stored) {
        if (! $stored && $query->connectionName !== 'rival' && str_contains($query->sql, 'idempotency_key')) {
            $stored = true;
            $rival->setConnection('rival')->save();
        }
    });

    try {
        $generation = FakeRows::pixelforge()->createGeneration(new CreateGenerationParams('A cat'), 'race-key');

        expect($stored)->toBeTrue()
            ->and($generation->id)->toBe($rival->id)
            ->and($generation->replayed)->toBeTrue();
    } finally {
        DB::connection('rival')->table('fake_pixelforge_generations')->where('idempotency_key', 'race-key')->delete();
        DB::purge('rival');
    }
});
