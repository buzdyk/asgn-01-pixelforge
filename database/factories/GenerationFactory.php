<?php

namespace Database\Factories;

use App\Credits\CreditLedger;
use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use App\Money\Money;
use App\Pricing\CostCalculator;
use App\Pricing\Rates;
use App\Pricing\Usage;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * The default state is pending. Each other state fills the fields that its status has.
 *
 * @extends Factory<Generation>
 */
class GenerationFactory extends Factory
{
    /** The published rates, USD per 1M tokens, as Pixelforge sends them. */
    private const RATES = [
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ];

    /**
     * The estimated provider cost of the default generation, in nanodollars. The estimate columns
     * hold the user charge of this range: the provider cost * 5 / 4.
     */
    public const ESTIMATED_PROVIDER_COST_MIN = 40_000_000;

    public const ESTIMATED_PROVIDER_COST_MAX = 320_000_000;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'pixelforge_id' => null,
            'status' => GenerationStatus::Pending,
            'prompt' => fake()->sentence(),
            'size' => fake()->randomElement(GenerationSize::cases()),
            'quality' => fake()->randomElement(GenerationQuality::cases()),
            'reference_images' => [],
            'estimate_min' => CostCalculator::markUp(Money::ofNanos(self::ESTIMATED_PROVIDER_COST_MIN)),
            'estimate_max' => CostCalculator::markUp(Money::ofNanos(self::ESTIMATED_PROVIDER_COST_MAX)),
            'rates' => null,
            'usage' => null,
            'provider_cost' => null,
            'user_charge' => null,
            'image_url' => null,
            'image_url_expires_at' => null,
            'error_code' => null,
            'error_message' => null,
            'queued_at' => null,
            'started_at' => null,
            'completed_at' => null,
            'rejected_at' => null,
            'created_at' => now()->subMinutes(10),
        ];
    }

    public function pending(): static
    {
        return $this;
    }

    public function queued(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => GenerationStatus::Queued,
            'pixelforge_id' => 'gen_'.Str::ulid(),
            'rates' => self::RATES,
            'queued_at' => now()->subMinutes(9),
        ]);
    }

    public function processing(): static
    {
        return $this->queued()->state(fn (array $attributes) => [
            'status' => GenerationStatus::Processing,
            'started_at' => now()->subMinutes(8),
        ]);
    }

    public function succeeded(): static
    {
        return $this->processing()->state(function (array $attributes) {
            $usage = [
                'input_text_tokens' => 12,
                'input_image_tokens' => 765,
                'output_tokens' => 6450,
                'reasoning_tokens' => 3184,
                'total_tokens' => 10411,
            ];
            $cost = (new CostCalculator)->calculate(Usage::fromArray($usage), Rates::fromArray(self::RATES));
            $completedAt = now()->subMinutes(7);

            return [
                'status' => GenerationStatus::Succeeded,
                'usage' => $usage,
                'provider_cost' => $cost->providerCost,
                'user_charge' => $cost->userCharge,
                'image_url' => 'https://pixelforge.promptedit.dev/images/'.$attributes['pixelforge_id'].'.png',
                'image_url_expires_at' => $completedAt->addDay(),
                'completed_at' => $completedAt,
            ];
        });
    }

    public function failed(): static
    {
        return $this->processing()->state(fn (array $attributes) => [
            'status' => GenerationStatus::Failed,
            'error_code' => 'internal_error',
            'error_message' => 'Something went wrong on our side while generating. You were not charged; please retry.',
            'completed_at' => now()->subMinutes(7),
        ]);
    }

    public function rejected(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => GenerationStatus::Rejected,
            'error_code' => 'validation_failed',
            'error_message' => 'The selected size is invalid.',
            'rejected_at' => now()->subMinutes(9),
        ]);
    }

    /**
     * The hold of its estimate_max, as the submit posts it (ADR 0011).
     */
    public function held(): static
    {
        return $this->afterCreating(function (Generation $generation): void {
            app(CreditLedger::class)->postHold($generation);
        });
    }
}
