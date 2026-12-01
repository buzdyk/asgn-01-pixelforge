<?php

namespace App\Pricing;

use App\Models\Generation;
use Illuminate\Http\Request;

/**
 * The estimate of a new generation over the price list of ADR 0006, by one path for the estimate
 * that a submit stores and the estimate that a page shows before the click.
 *
 * The stored estimate uses PricingCatalog::current(), which fetches once the TTL is over. The
 * shown estimate uses PricingCatalog::cached(), which never fetches, so a polled page stays cheap
 * (ADR 0010). cached() reads the cache on each call, so it is read once per request and kept on
 * the request: History asks for it on each row that can retry.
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
