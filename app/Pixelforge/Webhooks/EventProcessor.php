<?php

namespace App\Pixelforge\Webhooks;

use App\Enums\Pixelforge\Webhooks\EventOutcome;
use App\Exceptions\Pixelforge\UnknownGeneration;
use App\Models\WebhookEvent;
use App\Pixelforge\Data\Generation as Snapshot;
use App\Pixelforge\GenerationSync;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

/**
 * Stores a verified Pixelforge event once per event_id and applies the generation in it, in one
 * transaction (ADR 0007). A duplicate hits the unique index and changes nothing. Any exception
 * other than UnknownGeneration rolls back the event row too, so the next delivery applies it.
 */
final class EventProcessor
{
    /** The event types whose data.object is a generation snapshot. */
    public const GENERATION_TYPES = ['generation.processing', 'generation.succeeded', 'generation.failed'];

    public function __construct(private readonly GenerationSync $sync) {}

    /**
     * @param  string  $payload  the verified raw event body, stored as JSON without re-encoding
     */
    public function process(string $eventId, string $type, string $payload): EventOutcome
    {
        // The decoded body only reads data.object: decoding turns an empty JSON object into [].
        $body = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        $object = is_array($body) && is_array($body['data'] ?? null) ? ($body['data']['object'] ?? null) : null;
        $pixelforgeId = is_array($object) && is_string($object['id'] ?? null) ? $object['id'] : null;

        return DB::transaction(function () use ($eventId, $type, $payload, $object, $pixelforgeId): EventOutcome {
            $stored = WebhookEvent::query()->insertOrIgnore([
                'event_id' => $eventId,
                'type' => $type,
                'pixelforge_id' => $pixelforgeId,
                'payload' => $payload,
                'received_at' => now(),
            ]);

            if ($stored === 0) {
                return EventOutcome::Duplicate;
            }

            if (! in_array($type, self::GENERATION_TYPES, true)) {
                Log::info('Pixelforge webhook: an event of an unknown type is stored and not applied.', [
                    'event_id' => $eventId,
                    'type' => $type,
                ]);

                return EventOutcome::UnknownType;
            }

            if (! is_array($object)) {
                throw new UnexpectedValueException('Pixelforge sent data.object as '.get_debug_type($object).', expected an object.');
            }

            try {
                $this->sync->apply(Snapshot::fromArray($object));
            } catch (UnknownGeneration) {
                // The savepoint of apply() is rolled back; the event row stays.
                Log::warning('Pixelforge webhook: the event is for an unknown generation.', [
                    'event_id' => $eventId,
                    'pixelforge_id' => $pixelforgeId,
                ]);

                return EventOutcome::UnknownGeneration;
            }

            WebhookEvent::query()->where('event_id', $eventId)->update(['processed_at' => now()]);

            return EventOutcome::Applied;
        });
    }
}
