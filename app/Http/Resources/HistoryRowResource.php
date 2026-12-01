<?php

namespace App\Http\Resources;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Money\Money;
use App\Pixelforge\FailureMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the History page. The server decides all that the row shows: the money strings
 * (ADR 0004), the amount kind (ADR 0005), whether the status is terminal, whether the image
 * has expired, and the failure message of the error code (ADR 0017). Never the provider cost,
 * the usage or the rates.
 *
 * @mixin Generation
 */
class HistoryRowResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Generation $generation */
        $generation = $this->resource;

        return [
            'id' => $generation->id,
            'prompt' => $generation->prompt,
            'size' => $generation->size->value,
            'quality' => $generation->quality->value,
            'status' => $generation->status->value,
            'is_terminal' => $generation->status->isTerminal(),
            // The slot wait of ADR 0014; waiting_since stays as a record after the row moves on.
            'waiting_for_slot' => $generation->status === GenerationStatus::Pending && $generation->waiting_since !== null,
            'image' => $this->image($generation),
            'estimate' => [
                'min' => $generation->estimate_min->format(),
                'max' => $generation->estimate_max->format(),
                'min_exact' => $generation->estimate_min->formatFull(),
                'max_exact' => $generation->estimate_max->formatFull(),
            ],
            'charge' => $this->charge($generation),
            'failure' => $this->failure($generation),
            'created_at' => $generation->created_at?->utc()->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array{url: string|null, expired: bool}
     */
    private function image(Generation $generation): array
    {
        if ($generation->image_url === null) {
            return ['url' => null, 'expired' => false];
        }

        // A URL with no expiry is not a case of Pixelforge: treat it as expired rather than show a dead link.
        $expired = $generation->image_url_expires_at === null || $generation->image_url_expires_at->lessThanOrEqualTo(now());

        return [
            'url' => $expired ? null : $generation->image_url,
            'expired' => $expired,
        ];
    }

    /**
     * Charged for a succeeded generation with its charge, free for failed work (ADR 0005), and
     * null while the work is in flight.
     *
     * @return array{kind: 'charged'|'free', amount: string, exact: string}|null
     */
    private function charge(Generation $generation): ?array
    {
        return match ($generation->status) {
            GenerationStatus::Succeeded => $generation->user_charge === null ? null : [
                'kind' => 'charged',
                'amount' => $generation->user_charge->format(),
                'exact' => $generation->user_charge->formatFull(),
            ],
            GenerationStatus::Failed, GenerationStatus::Rejected => [
                'kind' => 'free',
                'amount' => Money::zero()->format(),
                'exact' => Money::zero()->formatFull(),
            ],
            GenerationStatus::Pending, GenerationStatus::Queued, GenerationStatus::Processing => null,
        };
    }

    /**
     * The message of the error code, never the provider text (ADR 0017), and the note that failed
     * work cost nothing (ADR 0005). Null unless the row failed or was rejected. can_retry is true
     * for an internal_error failure with no "Try again" copy yet: the query loads retry_exists.
     *
     * @return array{message: string, note: string, can_retry: bool}|null
     */
    private function failure(Generation $generation): ?array
    {
        $message = FailureMessage::for($generation->status, $generation->error_code, $generation->error_message);

        if ($message === null) {
            return null;
        }

        return [
            'message' => $message,
            'note' => FailureMessage::NOTE,
            'can_retry' => $generation->failedWithRetryableError() && ! $generation->retry_exists,
        ];
    }
}
