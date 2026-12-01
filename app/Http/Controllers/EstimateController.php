<?php

namespace App\Http\Controllers;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Http\Requests\EstimateGenerationRequest;
use App\Money\Money;
use App\Pricing\CostEstimator;
use App\Pricing\Estimate;
use App\Pricing\PricingCatalog;
use App\Pricing\TokenType;
use Illuminate\Http\JsonResponse;

/**
 * The live estimate of the Generate form (ASGN-27). It runs the same estimator on the same price
 * list as the submit, so the range of the form is what the submit stores. The response has
 * user amounts only, as formatted strings (ADR 0002, 0004, 0005): no provider cost, no rate.
 */
class EstimateController extends Controller
{
    public function __invoke(EstimateGenerationRequest $request, PricingCatalog $catalog, CostEstimator $estimator): JsonResponse
    {
        $estimate = $estimator->estimate(
            $catalog->current(),
            $request->prompt(),
            GenerationSize::from($request->validated('size')),
            GenerationQuality::from($request->validated('quality')),
            (int) $request->validated('reference_image_count'),
        );

        return response()->json(self::present($estimate));
    }

    /**
     * @return array<string, mixed>
     */
    private static function present(Estimate $estimate): array
    {
        return [
            ...self::range($estimate->userMin, $estimate->userMax),
            'source' => $estimate->source->value,
            'parts' => array_map(fn (TokenType $type) => [
                'type' => $type->value,
                ...self::range($estimate->userMinParts[$type->value], $estimate->userMaxParts[$type->value]),
            ], TokenType::cases()),
        ];
    }

    /**
     * @return array{min: string, max: string, min_exact: string, max_exact: string}
     */
    private static function range(Money $min, Money $max): array
    {
        return [
            'min' => $min->format(),
            'max' => $max->format(),
            'min_exact' => $min->formatFull(),
            'max_exact' => $max->formatFull(),
        ];
    }
}
