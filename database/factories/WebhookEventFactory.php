<?php

namespace Database\Factories;

use App\Models\WebhookEvent;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WebhookEvent>
 */
class WebhookEventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $eventId = 'evt_'.Str::ulid();
        $type = 'generation.succeeded';
        $pixelforgeId = 'gen_'.Str::ulid();

        return [
            'event_id' => $eventId,
            'type' => $type,
            'pixelforge_id' => $pixelforgeId,
            'payload' => ['id' => $eventId, 'type' => $type, 'data' => ['object' => ['id' => $pixelforgeId]]],
            'received_at' => now(),
            'processed_at' => null,
        ];
    }

    public function processed(): static
    {
        return $this->state(fn (array $attributes) => [
            'processed_at' => now(),
        ]);
    }
}
