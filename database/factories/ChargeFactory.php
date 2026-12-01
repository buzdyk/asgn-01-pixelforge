<?php

namespace Database\Factories;

use App\Models\Charge;
use App\Models\Generation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A charge copies the user, the costs and the completed_at of its succeeded generation.
 *
 * @extends Factory<Charge>
 */
class ChargeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'generation_id' => Generation::factory()->succeeded(),
            'user_id' => fn (array $attributes) => self::generation($attributes)->user_id,
            'provider_cost' => fn (array $attributes) => self::generation($attributes)->provider_cost,
            'user_charge' => fn (array $attributes) => self::generation($attributes)->user_charge,
            'completed_at' => fn (array $attributes) => self::generation($attributes)->completed_at,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function generation(array $attributes): Generation
    {
        return Generation::query()->whereKey($attributes['generation_id'])->firstOrFail();
    }
}
