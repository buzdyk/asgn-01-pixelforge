<?php

use App\Models\WebhookEvent;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

test('a second event with the same event_id fails at insert', function () {
    $first = WebhookEvent::factory()->create();

    // The savepoint of DB::transaction() keeps the test transaction usable after the error.
    expect(fn () => DB::transaction(fn () => WebhookEvent::factory()->create(['event_id' => $first->event_id])))
        ->toThrow(UniqueConstraintViolationException::class);

    expect(WebhookEvent::query()->where('event_id', $first->event_id)->count())->toBe(1);
});

test('an event for an unknown generation is stored', function () {
    $event = WebhookEvent::factory()->create(['pixelforge_id' => 'gen_UNKNOWN']);

    expect(WebhookEvent::query()->whereKey($event->id)->value('pixelforge_id'))->toBe('gen_UNKNOWN');
});

test('the factory makes a row that passes every constraint', function () {
    $event = WebhookEvent::factory()->processed()->create()->fresh();

    expect($event->event_id)->toStartWith('evt_')
        ->and($event->payload['id'])->toBe($event->event_id)
        ->and($event->received_at)->not->toBeNull()
        ->and($event->processed_at)->not->toBeNull();
});

test('no attribute is fillable', function () {
    expect(fn () => new WebhookEvent(['event_id' => 'evt_1']))
        ->toThrow(MassAssignmentException::class);
});
