<?php

use App\Enums\Pixelforge\GenerationStatus;
use App\Exceptions\Pixelforge\Errors\DateRangeTooLong;
use App\Exceptions\Pixelforge\Errors\ValidationFailed;
use App\Models\FakeGeneration;
use App\Pixelforge\Data\Generation;
use App\Pixelforge\Data\GenerationPage;
use App\Pixelforge\Data\Pricing;
use App\Pixelforge\Data\UsageReport;
use Carbon\CarbonImmutable;
use Tests\Feature\Pixelforge\Fake\FakeRows;

it('gets a stored generation', function () {
    $row = FakeRows::store(['prompt' => 'A cat', 'metadata' => ['order_id' => '1042']]);

    $generation = FakeRows::pixelforge()->getGeneration($row->id);

    expect($generation->id)->toBe($row->id)
        ->and($generation->prompt)->toBe('A cat')
        ->and($generation->metadata)->toBe(['order_id' => '1042'])
        ->and($generation->replayed)->toBeFalse();
});

it('lists newest first, 20 by default', function () {
    $ids = [];
    foreach (range(0, 20) as $minute) {
        $this->travelTo(CarbonImmutable::parse('2026-11-04 14:00:00')->addMinutes($minute));
        $ids[] = FakeRows::store()->id;
    }

    $page = FakeRows::pixelforge()->listGenerations();

    expect(array_map(fn (Generation $generation) => $generation->id, $page->data))
        ->toBe(array_slice(array_reverse($ids), 0, 20))
        ->and($page->hasMore)->toBeTrue()
        ->and($page->nextCursor)->toBeString();
});

it('pages through all generations with the cursor, ties of created_at included', function () {
    $this->travelTo('2026-11-04 14:00:00');
    $ids = array_map(fn () => FakeRows::store()->id, range(1, 5));
    $this->travelTo('2026-11-04 14:00:01');
    $ids[] = FakeRows::store()->id;

    $seen = [];
    $cursor = null;
    do {
        $page = FakeRows::pixelforge()->listGenerations(limit: 2, cursor: $cursor);
        $seen = [...$seen, ...array_map(fn (Generation $generation) => $generation->id, $page->data)];
        $cursor = $page->nextCursor;
    } while ($page->hasMore);

    expect($seen)->toBe(array_reverse($ids))
        ->and($cursor)->toBeNull();
});

it('lists only the generations of a status', function () {
    FakeRows::store(['status' => GenerationStatus::Queued]);
    $processing = FakeRows::store(['status' => GenerationStatus::Processing]);

    $page = FakeRows::pixelforge()->listGenerations(status: GenerationStatus::Processing);

    expect(array_map(fn (Generation $generation) => $generation->id, $page->data))->toBe([$processing->id])
        ->and($page->hasMore)->toBeFalse()
        ->and($page->nextCursor)->toBeNull();
});

it('takes a limit from 1 to 100', function () {
    FakeRows::store();
    FakeRows::store();

    expect(FakeRows::pixelforge()->listGenerations(limit: 1)->data)->toHaveCount(1)
        ->and(FakeRows::pixelforge()->listGenerations(limit: 100)->data)->toHaveCount(2);
});

it('refuses a limit out of range before the call, as the http driver', function (int $limit) {
    expect(fn () => FakeRows::pixelforge()->listGenerations(limit: $limit))
        ->toThrow(InvalidArgumentException::class);
})->with([0, 101]);

it('answers a cursor that the list did not give with 422 validation_failed', function (string $cursor) {
    try {
        FakeRows::pixelforge()->listGenerations(cursor: $cursor);
        $this->fail('The fake took the cursor.');
    } catch (ValidationFailed $e) {
        expect($e->status)->toBe(422)
            ->and($e->errorCode)->toBe('validation_failed')
            ->and($e->param)->toBe('cursor')
            ->and($e->errors)->toBe(['cursor' => ['The cursor is not a next_cursor of the list.']]);
    }
})->with([
    'not base64 JSON' => ['not a cursor'],
    'not a time' => [rtrim(base64_encode('["yesterday","gen_1"]'), '=')],
]);

it('answers the documented pricing', function () {
    expect(FakeRows::pixelforge()->getPricing())->toEqual(Pricing::fromArray(pixelforgeFixture('pricing')));
});

it('reports the usage of succeeded generations by the UTC day they completed', function () {
    // The three generations of the docs example: 41 input text, 3300 output and 2950 reasoning
    // tokens, $0.169080000. One was created the day before it completed.
    FakeRows::succeeded(CarbonImmutable::parse('2026-11-01 00:00:05'), [13, 0, 1100, 1000], ['created_at' => CarbonImmutable::parse('2026-10-31 23:59:50')]);
    FakeRows::succeeded(CarbonImmutable::parse('2026-11-01 12:00:00'), [14, 0, 1100, 950]);
    FakeRows::succeeded(CarbonImmutable::parse('2026-11-01 23:59:59'), [14, 0, 1100, 1000]);
    // Out of the report: another day, and the statuses that are not billed.
    FakeRows::succeeded(CarbonImmutable::parse('2026-10-31 23:59:59'), [10, 0, 280, 0]);
    FakeRows::succeeded(CarbonImmutable::parse('2026-11-03 00:00:00'), [10, 0, 280, 0]);
    FakeRows::store([
        'status' => GenerationStatus::Failed,
        'error' => ['code' => 'generation_failed', 'message' => 'No image.'],
        'started_at' => CarbonImmutable::parse('2026-11-01 10:00:00'),
        'completed_at' => CarbonImmutable::parse('2026-11-01 10:00:20'),
    ]);
    FakeRows::store(['status' => GenerationStatus::Processing, 'started_at' => CarbonImmutable::parse('2026-11-01 10:00:00')]);

    $report = FakeRows::pixelforge()->getUsage(
        CarbonImmutable::parse('2026-11-01 08:00:00'),
        CarbonImmutable::parse('2026-11-02 23:00:00'),
    );

    expect($report)->toEqual(UsageReport::fromArray(pixelforgeFixture('usage')));
});

it('reads the days of the usage report in UTC', function () {
    FakeRows::succeeded(CarbonImmutable::parse('2026-11-02 03:00:00'), [10, 0, 280, 0]);

    $report = FakeRows::pixelforge()->getUsage(
        CarbonImmutable::parse('2026-11-01 22:00:00', 'America/New_York'),
        CarbonImmutable::parse('2026-11-01 22:00:00', 'America/New_York'),
    );

    expect($report->days)->toHaveCount(1)
        ->and($report->days[0]->date?->format('Y-m-d'))->toBe('2026-11-02')
        ->and($report->total->generations)->toBe(1);
});

it('maps each kind of fake row through the data classes of the client', function () {
    $succeeded = FakeRows::succeeded(CarbonImmutable::parse('2026-11-01 12:00:00'), [12, 765, 6450, 3184], [
        'reference_images' => ['https://example.com/style.png'],
        'metadata' => ['order_id' => '1042', '7' => 'seven'],
    ]);
    $failed = FakeRows::store([
        'status' => GenerationStatus::Failed,
        'error' => ['code' => 'internal_error', 'message' => 'Something went wrong on our side.'],
        'started_at' => CarbonImmutable::parse('2026-11-01 12:00:00'),
        'completed_at' => CarbonImmutable::parse('2026-11-01 12:00:10'),
    ]);
    FakeRows::store(['status' => GenerationStatus::Processing, 'started_at' => now()]);
    FakeRows::store();

    $fake = FakeRows::pixelforge();

    $page = GenerationPage::fromArray([
        'object' => 'list',
        'data' => FakeGeneration::query()->orderByDesc('created_at')->orderByDesc('id')->get()->map(fn (FakeGeneration $row) => $row->toApi())->all(),
        'has_more' => false,
        'next_cursor' => null,
    ]);
    $usage = $fake->getUsage(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-01'));

    expect($page->data)->toHaveCount(4)
        ->and(Generation::fromArray($succeeded->toApi())->usage?->totalTokens)->toBe(10411)
        ->and(Generation::fromArray($succeeded->toApi())->metadata)->toEqual(['order_id' => '1042', 7 => 'seven'])
        ->and(Generation::fromArray($failed->toApi())->error?->code)->toBe('internal_error')
        ->and($fake->listGenerations()->data)->toEqual($page->data)
        ->and($usage->total->generations)->toBe(1)
        ->and($usage->total->costUsd)->toBe('0.305510000');
});

it('reports a range of up to 92 days, both ends included', function () {
    $report = FakeRows::pixelforge()->getUsage(CarbonImmutable::parse('2026-09-01'), CarbonImmutable::parse('2026-12-01 23:00:00'));

    expect($report->days)->toHaveCount(92);
});

it('answers a range of more than 92 days with 422 date_range_too_long', function () {
    try {
        FakeRows::pixelforge()->getUsage(CarbonImmutable::parse('2026-08-31 23:00:00'), CarbonImmutable::parse('2026-12-01'));
        $this->fail('The fake took the range.');
    } catch (DateRangeTooLong $e) {
        expect($e->status)->toBe(422)
            ->and($e->errorCode)->toBe('date_range_too_long')
            ->and($e->type)->toBe('invalid_request_error')
            ->and($e->retryable())->toBeFalse();
    }
});

it('answers an end before the start with 422 validation_failed', function () {
    // The docs do not say; a report whose end precedes its start has no day to give.
    try {
        FakeRows::pixelforge()->getUsage(CarbonImmutable::parse('2026-11-02'), CarbonImmutable::parse('2026-11-01 23:59:59'));
        $this->fail('The fake took the range.');
    } catch (ValidationFailed $e) {
        expect($e->status)->toBe(422)
            ->and($e->param)->toBe('end_date');
    }

    expect(FakeRows::pixelforge()->getUsage(CarbonImmutable::parse('2026-11-01 12:00:00'), CarbonImmutable::parse('2026-11-01'))->days)->toHaveCount(1);
});
