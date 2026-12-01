<?php

namespace App\Http\Resources;

use App\Credits\CreditLedger;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Money\Money;
use App\Pixelforge\FailureMessage;
use App\Pricing\GenerationEstimator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the History page. The server decides all that the row shows: the money strings
 * (ADR 0004), the amount kind (ADR 0005), whether the status is terminal, whether the image
 * has expired, and the failure message of the error code (ADR 0018). Never the provider cost,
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
            'estimate' => self::range($generation->estimate_min, $generation->estimate_max),
            'charge' => $this->charge($generation),
            'failure' => $this->failure($request, $generation),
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
     * The message of the status and error code (ADR 0018), and the note that failed work cost
     * nothing (ADR 0005). Null unless the row failed or was rejected. can_retry is true for an
     * internal_error failure with no "Try again" copy yet: the query loads retry_exists.
     * retry_estimate is the cost of "Try again" before the click (ui.md §1): the estimate of the
     * copy at the cached price list, not the stored estimate of the row. It makes no Pixelforge
     * call, so the poll stays cheap (ADR 0010). Its source says when the prices may be out of date
     * (ADR 0006). Null when the row cannot retry. retry_affordable says before the click whether
     * the balance of the owner, holds subtracted, covers the max of retry_estimate (ui.md §1), by
     * the rule of the submit (ADR 0011); null with no retry_estimate. The balance is read once per
     * request, not per row. The submit stays the authority: the flag can be stale.
     *
     * @return array{message: string, note: string, can_retry: bool, retry_estimate: array{min: string, max: string, min_exact: string, max_exact: string, source: string}|null, retry_affordable: bool|null}|null
     */
    private function failure(Request $request, Generation $generation): ?array
    {
        $message = FailureMessage::for($generation->status, $generation->error_code, $generation->error_message);

        if ($message === null) {
            return null;
        }

        $canRetry = $generation->failedWithRetryableError() && ! $generation->retry_exists;
        $retryEstimate = $canRetry ? app(GenerationEstimator::class)->shown($request, $generation->retryCopy()) : null;
        $ledger = app(CreditLedger::class);

        return [
            'message' => $message,
            'note' => FailureMessage::NOTE,
            'can_retry' => $canRetry,
            'retry_estimate' => $retryEstimate === null ? null : [
                ...self::range($retryEstimate->userMin, $retryEstimate->userMax),
                'source' => $retryEstimate->source->value,
            ],
            'retry_affordable' => $retryEstimate === null
                ? null
                : $ledger->covers($ledger->shownBalance($request, $generation->user_id), $retryEstimate->userMax),
        ];
    }

    /**
     * A user amount range as the screen shows it (ADR 0004).
     *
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
