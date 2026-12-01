<?php

namespace Database\Factories;

use App\Models\Charge;
use App\Models\Generation;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A charge copies the user, the costs and the completed_at of its succeeded generation; the
 * completedAt, onDay and amounts states set them on the charge only.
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
     * A charge of a new succeeded generation of the user.
     */
    public function ownedBy(User $user): static
    {
        return $this->state(fn (array $attributes) => [
            'generation_id' => Generation::factory()->succeeded()->for($user),
        ]);
    }

    /**
     * A charge whose Pixelforge completed_at is the given instant (UTC); the report counts it
     * on the UTC date of it (ADR 0020).
     */
    public function completedAt(DateTimeInterface|string $at): static
    {
        return $this->state(fn (array $attributes) => [
            'completed_at' => CarbonImmutable::parse($at, 'UTC'),
        ]);
    }

    /**
     * A charge at noon UTC of the given date, YYYY-MM-DD.
     */
    public function onDay(string $date): static
    {
        return $this->completedAt($date.' 12:00:00');
    }

    /**
     * A charge with the given amounts in nanodollars.
     */
    public function amounts(int $providerCost, int $userCharge): static
    {
        return $this->state(fn (array $attributes) => [
            'provider_cost' => Money::ofNanos($providerCost),
            'user_charge' => Money::ofNanos($userCharge),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function generation(array $attributes): Generation
    {
        return Generation::query()->whereKey($attributes['generation_id'])->firstOrFail();
    }
}
