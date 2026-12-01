<?php

namespace App\Http\Controllers;

use App\Credits\CreditLedger;
use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\Pricing\TokenType;
use App\Http\Requests\EstimateGenerationRequest;
use App\Models\User;
use App\Money\Money;
use App\Pricing\CostEstimator;
use App\Pricing\Estimate;
use App\Pricing\PricingCatalog;
use Illuminate\Http\JsonResponse;

/**
 * A live estimate: the estimator and price list of the submit (ASGN-27). User amounts only, as
 * formatted strings (ADR 0004, 0005): no provider cost, no rate. The server says whether the
 * balance covers the max (ADR 0002: no money math in JS); the submit checks it again (ADR 0011).
 */
class EstimateController extends Controller
{
    public function __invoke(EstimateGenerationRequest $request, PricingCatalog $catalog, CostEstimator $estimator, CreditLedger $ledger): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $estimate = $estimator->estimate(
            $catalog->current(),
            $request->prompt(),
            GenerationSize::from($request->validated('size')),
            GenerationQuality::from($request->validated('quality')),
            (int) $request->validated('reference_image_count'),
        );

        return response()->json([
            ...self::present($estimate),
            'affordable' => $ledger->covers($ledger->balance($user), $estimate->userMax),
        ]);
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
