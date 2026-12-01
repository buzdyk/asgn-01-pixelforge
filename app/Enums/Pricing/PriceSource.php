<?php

namespace App\Enums\Pricing;

/**
 * Where the price list of an estimate comes from (ADR 0006).
 */
enum PriceSource: string
{
    /** Fetched from Pixelforge less than services.pixelforge.pricing_ttl seconds ago. */
    case Fresh = 'fresh';

    /** The last good copy from Pixelforge, older than the TTL: no fetch since, or the last one failed. */
    case Stale = 'stale';

    /** The bundled copy of the published values: no fetch has succeeded yet. */
    case Fallback = 'fallback';
}
