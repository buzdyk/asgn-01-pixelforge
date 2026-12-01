<?php

namespace App\Pixelforge\Fake;

use App\Enums\Pixelforge\GenerationStatus;
use App\Enums\Pricing\TokenType;
use App\Models\FakeGeneration;
use App\Money\Money;
use App\Pricing\CostCalculator;
use App\Pricing\Rates;
use App\Pricing\Usage;
use Carbon\CarbonImmutable;

/**
 * The usage report of the fake: the succeeded generations by the UTC day they completed, each
 * day with zeros included, and the provider cost of each by the CostCalculator.
 */
final class FakeUsage
{
    public function __construct(private readonly CostCalculator $costs) {}

    /**
     * The usage report of GET /v1/usage, from the UTC day of $start to the UTC day of $end.
     *
     * @return array<string, mixed>
     */
    public function report(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $first = $start->utc()->startOfDay();
        $last = $end->utc()->startOfDay();

        $byDay = FakeGeneration::query()
            ->where('status', GenerationStatus::Succeeded)
            ->where('completed_at', '>=', $first)
            ->where('completed_at', '<', $last->addDay())
            ->get()
            ->groupBy(fn (FakeGeneration $generation): string => $generation->completed_at?->utc()->format('Y-m-d') ?? '');

        $days = [];
        $all = [];

        for ($day = $first; $day <= $last; $day = $day->addDay()) {
            $date = $day->format('Y-m-d');
            $generations = $byDay->get($date)?->all() ?? [];
            $days[] = ['date' => $date, ...$this->usageOf($generations)];
            $all = [...$all, ...$generations];
        }

        return [
            'object' => 'usage',
            'start_date' => $first->format('Y-m-d'),
            'end_date' => $last->format('Y-m-d'),
            'data' => $days,
            'total' => $this->usageOf($all),
        ];
    }

    /**
     * The tokens and the provider cost of succeeded generations, as one entry of the usage report.
     *
     * @param  array<int, FakeGeneration>  $generations
     * @return array<string, int|string>
     */
    private function usageOf(array $generations): array
    {
        $entry = ['generations' => count($generations)];
        $cost = Money::zero();

        foreach (TokenType::cases() as $type) {
            $entry[$type->value] = 0;
        }

        foreach ($generations as $generation) {
            $usage = Usage::fromArray($generation->usage ?? []);

            foreach (TokenType::cases() as $type) {
                $entry[$type->value] += $usage->tokens($type);
            }

            $cost = $cost->add($this->costs->calculate($usage, Rates::fromArray($generation->rates))->providerCost);
        }

        return [...$entry, 'cost_usd' => $cost->toDecimal()];
    }
}
