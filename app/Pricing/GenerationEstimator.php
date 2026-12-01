<?php

namespace App\Pricing;

use App\Models\Generation;
use Illuminate\Http\Request;

/**
 * The estimate of a new generation at the current price list (ADR 0006). A submit stores it at
 * PricingCatalog::current(); a page shows it at PricingCatalog::cached(), which never fetches. The
 * shown price list is read once per request and kept on the request: cached() reads the cache on
 * each call.
 */
final class GenerationEstimator
{
    public function __construct(
        private readonly PricingCatalog $catalog,
        private readonly CostEstimator $estimator,
    ) {}

    /** The estimate that the submit of the generation stores. */
    public function estimate(Generation $generation): Estimate
    {
        return $this->over($this->catalog->current(), $generation);
    }

    /** The estimate that a page shows for the generation; its source says when it may be out of date. */
    public function shown(Request $request, Generation $generation): Estimate
    {
        $prices = $request->attributes->get(self::class);

        if (! $prices instanceof PriceList) {
            $prices = $this->catalog->cached();
            $request->attributes->set(self::class, $prices);
        }

        return $this->over($prices, $generation);
    }

    private function over(PriceList $prices, Generation $generation): Estimate
    {
        return $this->estimator->estimate(
            $prices,
            $generation->prompt,
            $generation->size,
            $generation->quality,
            count($generation->reference_images),
        );
    }
}
