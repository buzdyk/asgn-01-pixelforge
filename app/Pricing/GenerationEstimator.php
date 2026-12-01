<?php

namespace App\Pricing;

use App\Models\Generation;
use Illuminate\Http\Request;

/**
 * The estimate of a new generation by the path of the submit: the estimator over the current
 * price list (ADR 0006). The submit stores it, and a row that can "Try again" shows it before the
 * click by the same code, so the shown cost is what the retry stores unless the prices change in
 * between.
 *
 * PricingCatalog::current() reads the cache on each call (a query with the database store, and
 * a fetch once the TTL is over), so the price list is read once per request, on the first call,
 * and kept on the request: History asks for it on each row that can retry.
 */
final class GenerationEstimator
{
    public function __construct(
        private readonly PricingCatalog $catalog,
        private readonly CostEstimator $estimator,
    ) {}

    public function estimate(Request $request, Generation $generation): Estimate
    {
        return $this->estimator->estimate(
            $this->prices($request),
            $generation->prompt,
            $generation->size,
            $generation->quality,
            count($generation->reference_images),
        );
    }

    private function prices(Request $request): PriceList
    {
        $prices = $request->attributes->get(self::class);

        if (! $prices instanceof PriceList) {
            $prices = $this->catalog->current();
            $request->attributes->set(self::class, $prices);
        }

        return $prices;
    }
}
