<?php

namespace App\Http\Resources;

use App\Models\Charge;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One charge of the drill-down of the admin report: the exact amounts (ADR 0004), the provider
 * cost included. For the admin only (ADR 0005).
 *
 * @mixin Charge
 */
class ReportChargeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Charge $charge */
        $charge = $this->resource;

        return [
            'generationId' => $charge->generation_id,
            'completedAt' => $charge->completed_at->utc()->toIso8601ZuluString(),
            'prompt' => $charge->generation->prompt,
            'size' => $charge->generation->size->value,
            'quality' => $charge->generation->quality->value,
            'charged' => $charge->user_charge->formatFull(),
            'providerCost' => $charge->provider_cost->formatFull(),
            'profit' => $charge->user_charge->subtract($charge->provider_cost)->formatFull(),
        ];
    }
}
