<?php

namespace App\Http\Resources;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Pricing\BreakdownLine;
use App\Pricing\Rates;
use App\Pricing\Usage;
use App\Pricing\UserCostBreakdown;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * The detail page of one generation: the History row (its image, estimate and charge logic),
 * plus the reference images, the timeline and the breakdown of the charge at the user rates.
 * Never the provider cost, a provider rate, the usage or the rates as stored.
 *
 * @mixin Generation
 */
class GenerationDetailResource extends HistoryRowResource
{
    /** The page gets the generation itself as its prop, not under a data key. */
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Generation $generation */
        $generation = $this->resource;

        return [
            ...parent::toArray($request),
            'reference_images' => $generation->reference_images,
            'timeline' => [
                'created_at' => self::time($generation->created_at),
                'queued_at' => self::time($generation->queued_at),
                'started_at' => self::time($generation->started_at),
                'completed_at' => self::time($generation->completed_at),
                'rejected_at' => self::time($generation->rejected_at),
            ],
            'breakdown' => $this->breakdown($generation),
        ];
    }

    /**
     * The lines of the charge, only for a succeeded generation: an in-flight one has no usage
     * yet, and failed work costs nothing (ADR 0005).
     *
     * @return array{lines: list<array{type: string, tokens: int, rate: string, amount: string, exact: string}>}|null
     */
    private function breakdown(Generation $generation): ?array
    {
        if ($generation->status !== GenerationStatus::Succeeded || $generation->usage === null || $generation->rates === null) {
            return null;
        }

        $lines = (new UserCostBreakdown)->lines(Usage::fromArray($generation->usage), Rates::fromArray($generation->rates));

        return [
            'lines' => array_map(fn (BreakdownLine $line) => [
                'type' => $line->type->value,
                'tokens' => $line->tokens,
                'rate' => $line->ratePerMillion->format(),
                'amount' => $line->amount->format(),
                'exact' => $line->amount->formatFull(),
            ], $lines),
        ];
    }

    private static function time(?CarbonImmutable $time): ?string
    {
        return $time?->utc()->toIso8601ZuluString();
    }
}
