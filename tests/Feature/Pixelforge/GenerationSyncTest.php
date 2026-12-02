<?php

use App\Enums\CreditEntryType;
use App\Enums\GenerationStatus;
use App\Exceptions\Pixelforge\UnknownGeneration;
use App\Exceptions\Pricing\InvalidRateException;
use App\Models\Charge;
use App\Models\CreditEntry;
use App\Models\Generation;
use App\Pixelforge\Data\Generation as Snapshot;
use App\Pixelforge\GenerationSync;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

const SYNC_PIXELFORGE_ID = 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K';

/**
 * A snapshot of a Pixelforge fixture, with the local_id of a row in its metadata when given.
 *
 * @param  array<string, mixed>  $overrides  top-level fields of the generation object
 */
function syncSnapshot(string $fixture, ?string $localId = null, array $overrides = []): Snapshot
{
    $data = pixelforgeFixture($fixture);

    if ($localId !== null) {
        $data['metadata'] = ['local_id' => $localId];
    }

    return Snapshot::fromArray(array_replace($data, $overrides));
}

/** The queued fixture as Pixelforge reports it once the work has started. */
function processingSnapshot(?string $localId = null): Snapshot
{
    return syncSnapshot('generation-queued', $localId, ['status' => 'processing', 'started_at' => '2026-11-04T14:03:13Z']);
}

/**
 * The stored columns of a row, to compare a row before and after a call.
 *
 * @return array<string, mixed>
 */
function storedRow(Generation $generation): array
{
    return Generation::query()->whereKey($generation->id)->firstOrFail()->getAttributes();
}

function sync(): GenerationSync
{
    return app(GenerationSync::class);
}

beforeEach(function () {
    $this->travelTo('2026-12-01 10:00:00');
});

test('a snapshot with no row throws and writes nothing', function (?string $localId) {
    $other = Generation::factory()->create();
    $before = storedRow($other);

    expect(fn () => sync()->apply(syncSnapshot('generation-queued', $localId)))->toThrow(UnknownGeneration::class);

    expect(storedRow($other))->toBe($before)
        ->and(Generation::query()->count())->toBe(1);
})->with([
    'no local_id and an unknown pixelforge_id' => [null],
    'a local_id of no row' => ['0193a1b2-0000-7000-8000-000000000000'],
]);

test('a row of the local_id that follows another Pixelforge generation throws and writes nothing', function () {
    $generation = Generation::factory()->queued()->create(['pixelforge_id' => 'gen_other']);
    $before = storedRow($generation);

    expect(fn () => sync()->apply(processingSnapshot($generation->id)))->toThrow(UnknownGeneration::class);

    expect(storedRow($generation))->toBe($before);
});

test('a local_id that is not a UUID falls back to the pixelforge_id', function () {
    $generation = Generation::factory()->queued()->create(['pixelforge_id' => SYNC_PIXELFORGE_ID]);

    $row = sync()->apply(syncSnapshot('generation-queued', overrides: ['status' => 'processing', 'metadata' => ['local_id' => '42']]));

    expect($row->id)->toBe($generation->id)
        ->and($row->fresh()?->status)->toBe(GenerationStatus::Processing);
});

test('a null pixelforge_id is set, also when the status does not move', function () {
    $generation = Generation::factory()->processing()->create(['pixelforge_id' => null]);

    sync()->apply(syncSnapshot('generation-queued', $generation->id));

    $row = $generation->fresh();
    expect($row?->pixelforge_id)->toBe(SYNC_PIXELFORGE_ID)
        ->and($row?->status)->toBe(GenerationStatus::Processing)
        ->and($row?->queued_at?->toIso8601String())->toBe($generation->queued_at?->toIso8601String());
});

test('a processing webhook before the create response finds the row by local_id and sets pixelforge_id', function () {
    $generation = Generation::factory()->create();

    $row = sync()->apply(processingSnapshot($generation->id));

    expect($row->id)->toBe($generation->id);

    $row = $generation->fresh();
    expect($row?->pixelforge_id)->toBe(SYNC_PIXELFORGE_ID)
        ->and($row?->status)->toBe(GenerationStatus::Processing)
        ->and($row?->started_at?->toIso8601String())->toBe('2026-11-04T14:03:13+00:00');
});

test('a forward move to queued or processing stores the status, the rates and the timestamps', function (string $from, Closure $snapshot, GenerationStatus $to, ?string $startedAt) {
    $generation = Generation::factory()->{$from}()->create(['pixelforge_id' => null]);

    sync()->apply($snapshot($generation->id));

    $row = $generation->fresh();
    $rates = $row->rates ?? [];
    ksort($rates);

    expect($row?->status)->toBe($to)
        ->and($rates)->toBe([
            'input_image_tokens' => '10.00',
            'input_text_tokens' => '5.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ])
        ->and($row?->queued_at?->toIso8601String())->toBe('2026-11-04T14:03:11+00:00')
        ->and($row?->started_at?->toIso8601String())->toBe($startedAt)
        ->and($row?->usage)->toBeNull()
        ->and($row?->provider_cost)->toBeNull()
        ->and($row?->completed_at)->toBeNull()
        ->and(Charge::query()->count())->toBe(0);
})->with([
    'pending to queued' => ['pending', fn (string $id) => syncSnapshot('generation-queued', $id), GenerationStatus::Queued, null],
    'pending to processing' => ['pending', fn (string $id) => processingSnapshot($id), GenerationStatus::Processing, '2026-11-04T14:03:13+00:00'],
    'queued to processing' => ['queued', fn (string $id) => processingSnapshot($id), GenerationStatus::Processing, '2026-11-04T14:03:13+00:00'],
]);

test('a move to succeeded stores the usage, the image and the cost, and one charge of the same amounts', function (string $from) {
    $generation = Generation::factory()->{$from}()->create(['pixelforge_id' => null]);

    $returned = sync()->apply(syncSnapshot('generation-succeeded', $generation->id));

    $row = $generation->fresh();
    expect($returned->status)->toBe(GenerationStatus::Succeeded)
        ->and($row?->status)->toBe(GenerationStatus::Succeeded)
        ->and($row?->pixelforge_id)->toBe(SYNC_PIXELFORGE_ID)
        ->and($row?->usage)->toEqual([
            'input_text_tokens' => 12,
            'input_image_tokens' => 765,
            'output_tokens' => 6450,
            'reasoning_tokens' => 3184,
            'total_tokens' => 10411,
        ])
        ->and($row?->image_url)->toStartWith('https://pixelforge.promptedit.dev/images/'.SYNC_PIXELFORGE_ID.'.png')
        ->and($row?->image_url_expires_at?->toIso8601String())->toBe('2026-11-05T14:03:29+00:00')
        ->and($row?->queued_at?->toIso8601String())->toBe('2026-11-04T14:03:11+00:00')
        ->and($row?->started_at?->toIso8601String())->toBe('2026-11-04T14:03:13+00:00')
        ->and($row?->completed_at?->toIso8601String())->toBe('2026-11-04T14:03:29+00:00')
        ->and($row?->provider_cost?->nanos())->toBe(305_510_000)
        ->and($row?->user_charge?->nanos())->toBe(381_887_500);

    $charges = Charge::query()->get();
    expect($charges)->toHaveCount(1);

    $charge = $charges->firstOrFail();
    expect($charge->generation_id)->toBe($generation->id)
        ->and($charge->user_id)->toBe($generation->user_id)
        ->and($charge->provider_cost->nanos())->toBe(305_510_000)
        ->and($charge->user_charge->nanos())->toBe(381_887_500)
        ->and($charge->completed_at->toIso8601String())->toBe('2026-11-04T14:03:29+00:00');

    $entry = CreditEntry::query()->sole();
    expect($entry->type)->toBe(CreditEntryType::Charge)
        ->and($entry->amount->nanos())->toBe(-381_887_500)
        ->and($entry->user_id)->toBe($generation->user_id)
        ->and($entry->generation_id)->toBe($generation->id)
        ->and($entry->charge_id)->toBe($charge->id);
})->with(['pending', 'queued', 'processing']);

test('a succeeded snapshot at a rate that is not a multiple of 4 nanodollars per token is charged, rounded to the nanodollar', function () {
    $generation = Generation::factory()->processing()->create(['pixelforge_id' => null]);

    // Pixelforge changed the reasoning rate to $12.51 per 1M: 12,510 nanodollars per token.
    sync()->apply(syncSnapshot('generation-succeeded', $generation->id, [
        'usage' => ['input_text_tokens' => 12, 'input_image_tokens' => 765, 'output_tokens' => 6450, 'reasoning_tokens' => 3185, 'total_tokens' => 10412],
        'rates' => ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.51'],
    ]));

    // 305,554,350 × 5 / 4 = 381,942,937.5, rounded half up.
    $row = $generation->fresh();
    expect($row?->status)->toBe(GenerationStatus::Succeeded)
        ->and($row?->provider_cost?->nanos())->toBe(305_554_350)
        ->and($row?->user_charge?->nanos())->toBe(381_942_938);

    $charge = Charge::query()->sole();
    expect($charge->provider_cost->nanos())->toBe(305_554_350)
        ->and($charge->user_charge->nanos())->toBe(381_942_938);

    expect(CreditEntry::query()->where('type', CreditEntryType::Charge)->sole()->amount->nanos())->toBe(-381_942_938);
});

test('a failed insert of the charge entry rolls back the charge and the status', function () {
    $generation = Generation::factory()->processing()->create(['pixelforge_id' => null]);
    $before = storedRow($generation);
    DB::beforeExecuting(function (string $query) {
        if (str_starts_with($query, 'insert into "credit_entries"')) {
            throw new RuntimeException('The database went away.');
        }
    });

    expect(fn () => sync()->apply(syncSnapshot('generation-succeeded', $generation->id)))->toThrow(RuntimeException::class);

    expect(storedRow($generation))->toBe($before)
        ->and(Charge::query()->count())->toBe(0)
        ->and(CreditEntry::query()->count())->toBe(0);
});

test('a succeeded snapshot that cannot be charged throws and leaves the row as it was', function (array $overrides, string $exception) {
    $generation = Generation::factory()->create();
    $before = storedRow($generation);

    expect(fn () => sync()->apply(syncSnapshot('generation-succeeded', $generation->id, $overrides)))->toThrow($exception);

    expect(storedRow($generation))->toBe($before)
        ->and(Charge::query()->count())->toBe(0)
        ->and(CreditEntry::query()->count())->toBe(0);
})->with([
    'null usage' => [['usage' => null], InvalidArgumentException::class],
    'null completed_at' => [['completed_at' => null], InvalidArgumentException::class],
    'a rate that is not a decimal' => [
        ['rates' => ['input_text_tokens' => 'five', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50']],
        InvalidRateException::class,
    ],
]);

test('a move to failed stores the error and the timestamps, and charges nothing', function () {
    $generation = Generation::factory()->processing()->create(['pixelforge_id' => SYNC_PIXELFORGE_ID]);

    sync()->apply(syncSnapshot('generation-failed'));

    $row = $generation->fresh();
    expect($row?->status)->toBe(GenerationStatus::Failed)
        ->and($row?->error_code)->toBe('internal_error')
        ->and($row?->error_message)->toBe('Something went wrong on our side while generating. You were not charged; please retry.')
        ->and($row?->queued_at?->toIso8601String())->toBe('2026-11-04T14:03:11+00:00')
        ->and($row?->started_at?->toIso8601String())->toBe('2026-11-04T14:03:13+00:00')
        ->and($row?->completed_at?->toIso8601String())->toBe('2026-11-04T14:03:29+00:00')
        ->and($row?->usage)->toBeNull()
        ->and($row?->provider_cost)->toBeNull()
        ->and($row?->user_charge)->toBeNull()
        ->and(Charge::query()->count())->toBe(0)
        ->and(CreditEntry::query()->count())->toBe(0);
});

test('the same status, an older status or a terminal row writes nothing and charges nothing', function (string $from, string $fixture, array $overrides) {
    $generation = Generation::factory()->{$from}()->create(['pixelforge_id' => SYNC_PIXELFORGE_ID]);
    $before = storedRow($generation);
    $charges = Charge::query()->count();
    $entries = CreditEntry::query()->count();

    $this->travel(5)->minutes();
    sync()->apply(syncSnapshot($fixture, $generation->id, $overrides));

    expect(storedRow($generation))->toBe($before)
        ->and(Charge::query()->count())->toBe($charges)
        ->and(CreditEntry::query()->count())->toBe($entries);
})->with([
    'queued, queued again' => ['queued', 'generation-queued', []],
    'processing, processing again' => ['processing', 'generation-queued', ['status' => 'processing']],
    'processing, then an older queued' => ['processing', 'generation-queued', []],
    'succeeded, then failed' => ['succeeded', 'generation-failed', []],
    'succeeded, then processing' => ['succeeded', 'generation-queued', ['status' => 'processing']],
    'failed, then succeeded' => ['failed', 'generation-succeeded', []],
    'rejected, then failed' => ['rejected', 'generation-failed', []],
]);

test('the same succeeded snapshot twice leaves the same row and one charge', function () {
    $generation = Generation::factory()->create();
    $snapshot = syncSnapshot('generation-succeeded', $generation->id);

    sync()->apply($snapshot);
    $after = storedRow($generation);

    $this->travel(5)->minutes();
    sync()->apply($snapshot);

    expect(storedRow($generation))->toBe($after)
        ->and(Charge::query()->where('generation_id', $generation->id)->count())->toBe(1)
        ->and(Charge::query()->count())->toBe(1)
        ->and(CreditEntry::query()->where('type', CreditEntryType::Charge)->count())->toBe(1)
        ->and(CreditEntry::query()->count())->toBe(1);
});

test('succeeded then processing leaves the same row and one charge', function () {
    $generation = Generation::factory()->create();

    sync()->apply(syncSnapshot('generation-succeeded', $generation->id));
    $after = storedRow($generation);

    $this->travel(5)->minutes();
    sync()->apply(processingSnapshot($generation->id));

    expect(storedRow($generation))->toBe($after)
        ->and(Charge::query()->count())->toBe(1)
        ->and(CreditEntry::query()->count())->toBe(1);
});

test('a succeeded snapshot on a rejected row writes nothing and logs an error', function () {
    $log = Log::spy();
    $generation = Generation::factory()->rejected()->create();
    $before = storedRow($generation);

    sync()->apply(syncSnapshot('generation-succeeded', $generation->id));

    expect(storedRow($generation))->toBe($before)
        ->and(Charge::query()->count())->toBe(0)
        ->and(CreditEntry::query()->count())->toBe(0);
    $log->shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => $context === [
        'generation_id' => $generation->id,
        'pixelforge_id' => SYNC_PIXELFORGE_ID,
    ]);
});

test('reject moves a pending row to rejected with the reason', function () {
    $generation = Generation::factory()->create();

    expect(sync()->reject($generation, 'The selected size is invalid.'))->toBeTrue();

    $row = $generation->fresh();
    expect($row?->status)->toBe(GenerationStatus::Rejected)
        ->and($row?->rejected_at?->toDateTimeString())->toBe('2026-12-01 10:00:00')
        ->and($row?->error_message)->toBe('The selected size is invalid.')
        ->and($row?->error_code)->toBeNull()
        ->and($generation->status)->toBe(GenerationStatus::Rejected)
        ->and(CreditEntry::query()->count())->toBe(0);
});

test('reject keeps the Pixelforge error code when given', function () {
    $generation = Generation::factory()->create();

    expect(sync()->reject($generation, 'The selected size is invalid.', 'validation_failed'))->toBeTrue();

    expect($generation->fresh()?->error_code)->toBe('validation_failed');
});

test('reject of a row that is not pending writes nothing', function (string $from) {
    $generation = Generation::factory()->{$from}()->create();
    $before = storedRow($generation);

    expect(sync()->reject($generation, 'Too late.'))->toBeFalse();

    expect(storedRow($generation))->toBe($before);
})->with(['queued', 'processing', 'succeeded', 'failed', 'rejected']);

test('reject reads the locked row, not the stale model', function () {
    $generation = Generation::factory()->create();
    $stale = Generation::query()->findOrFail($generation->id);

    sync()->apply(syncSnapshot('generation-queued', $generation->id));

    expect(sync()->reject($stale, 'Too late.'))->toBeFalse()
        ->and($generation->fresh()?->status)->toBe(GenerationStatus::Queued);
});
