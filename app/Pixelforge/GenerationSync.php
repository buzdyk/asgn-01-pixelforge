<?php

namespace App\Pixelforge;

use App\Credits\CreditLedger;
use App\Enums\GenerationStatus as LocalStatus;
use App\Exceptions\Pixelforge\UnknownGeneration;
use App\Exceptions\Pricing\InvalidRateException;
use App\Models\Charge;
use App\Models\CreditEntry;
use App\Models\Generation;
use App\Money\Money;
use App\Pixelforge\Data\Generation as Snapshot;
use App\Pricing\CostCalculator;
use App\Pricing\Rates;
use App\Pricing\Usage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The one writer of the status of a generation, of its charge, and of its charge and release
 * entries (ADR 0007, ADR 0005, ADR 0011). Each call locks the row in one transaction and moves it
 * only forward, so a replay, a duplicate or an older snapshot changes nothing, and a generation is
 * charged and released at most once.
 */
final class GenerationSync
{
    public function __construct(
        private readonly CostCalculator $calculator,
        private readonly CreditLedger $ledger,
    ) {}

    /**
     * Brings the local row up to date from a Pixelforge generation.
     *
     * @return Generation the locked, updated row
     *
     * @throws UnknownGeneration
     * @throws InvalidRateException
     * @throws InvalidArgumentException
     */
    public function apply(Snapshot $snapshot): Generation
    {
        return DB::transaction(function () use ($snapshot): Generation {
            $generation = $this->lockRow($snapshot);
            $to = $snapshot->status->toLocal();

            if ($generation->status === LocalStatus::Rejected && $to === LocalStatus::Succeeded) {
                Log::error('Pixelforge finished a generation that we rejected: its work is billed to us and not charged.', [
                    'generation_id' => $generation->id,
                    'pixelforge_id' => $snapshot->id,
                ]);

                return $generation;
            }

            $generation->pixelforge_id ??= $snapshot->id;

            if ($generation->status->canTransitionTo($to)) {
                $this->move($generation, $snapshot, $to);
            }

            $generation->save();

            return $generation;
        });
    }

    /**
     * Makes a pending generation rejected: Pixelforge surely created nothing.
     *
     * @param  ?string  $errorCode  The code of the Pixelforge error answer, when there is one.
     * @return bool true when the row moved
     */
    public function reject(Generation $generation, string $reason, ?string $errorCode = null): bool
    {
        $moved = DB::transaction(function () use ($generation, $reason, $errorCode): bool {
            $locked = Generation::query()->whereKey($generation->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->status->canTransitionTo(LocalStatus::Rejected)) {
                return false;
            }

            $locked->status = LocalStatus::Rejected;
            $locked->rejected_at = now();
            $locked->error_code = $errorCode;
            $locked->error_message = $reason;
            $locked->save();

            $this->release($locked);

            return true;
        });

        if ($moved) {
            $generation->refresh();
        }

        return $moved;
    }

    /**
     * The row of metadata.local_id when it is a UUID, else the row of the Pixelforge id.
     */
    private function lockRow(Snapshot $snapshot): Generation
    {
        $localId = $snapshot->metadata['local_id'] ?? null;
        $localId = is_string($localId) && Str::isUuid($localId) ? $localId : null;

        $query = Generation::query()->lockForUpdate();
        $generation = $localId !== null
            ? $query->whereKey($localId)->first()
            : $query->where('pixelforge_id', $snapshot->id)->first();

        if ($generation === null) {
            throw UnknownGeneration::for($snapshot->id, $localId);
        }

        if ($generation->pixelforge_id !== null && $generation->pixelforge_id !== $snapshot->id) {
            throw UnknownGeneration::claimedByAnother($snapshot->id, $generation->id, $generation->pixelforge_id);
        }

        return $generation;
    }

    private function move(Generation $generation, Snapshot $snapshot, LocalStatus $to): void
    {
        $generation->status = $to;
        $generation->rates = self::rates($snapshot);
        $generation->queued_at = $snapshot->createdAt;
        $generation->started_at = $snapshot->startedAt;

        if ($to === LocalStatus::Succeeded) {
            $this->succeed($generation, $snapshot);
        } elseif ($to === LocalStatus::Failed) {
            $generation->error_code = $snapshot->error?->code;
            $generation->error_message = $snapshot->error?->message;
            $generation->completed_at = $snapshot->completedAt;
            $this->release($generation);
        }
    }

    /**
     * The usage, the image and the cost of the snapshot, and the one charge of the generation with
     * its charge entry in the ledger.
     */
    private function succeed(Generation $generation, Snapshot $snapshot): void
    {
        if ($snapshot->usage === null) {
            throw new InvalidArgumentException("The succeeded Pixelforge generation \"{$snapshot->id}\" has no usage.");
        }

        if ($snapshot->completedAt === null) {
            throw new InvalidArgumentException("The succeeded Pixelforge generation \"{$snapshot->id}\" has no completed_at.");
        }

        $usage = [
            'input_text_tokens' => $snapshot->usage->inputTextTokens,
            'input_image_tokens' => $snapshot->usage->inputImageTokens,
            'output_tokens' => $snapshot->usage->outputTokens,
            'reasoning_tokens' => $snapshot->usage->reasoningTokens,
            'total_tokens' => $snapshot->usage->totalTokens,
        ];
        $cost = $this->calculator->calculate(Usage::fromArray($usage), Rates::fromArray(self::rates($snapshot)));

        $generation->usage = $usage;
        $generation->image_url = $snapshot->imageUrl;
        $generation->image_url_expires_at = $snapshot->imageUrlExpiresAt;
        $generation->completed_at = $snapshot->completedAt;
        $generation->provider_cost = $cost->providerCost;
        $generation->user_charge = $cost->userCharge;

        $charge = new Charge;
        $charge->generation_id = $generation->id;
        $charge->user_id = $generation->user_id;
        $charge->provider_cost = $cost->providerCost;
        $charge->user_charge = $cost->userCharge;
        $charge->completed_at = $snapshot->completedAt;
        $charge->save();

        $this->ledger->postCharge($charge);
        $hold = $this->release($generation);

        // The max of the estimator was no true bound (ADR 0011): the full charge stands, and the
        // balance can go below zero.
        $held = $hold === null ? null : Money::zero()->subtract($hold->amount);

        if ($held !== null && $cost->userCharge->compare($held) > 0) {
            Log::error('The charge of a generation is above its hold: the estimate max is too low.', [
                'generation_id' => $generation->id,
                'hold' => $held->formatFull(),
                'charge' => $cost->userCharge->formatFull(),
            ]);
        }
    }

    /**
     * The release of the hold of a generation at its terminal status. A row from before the holds
     * has none and gets no release.
     *
     * @return CreditEntry|null the hold
     */
    private function release(Generation $generation): ?CreditEntry
    {
        $hold = $this->ledger->holdOf($generation);

        if ($hold !== null) {
            $this->ledger->postRelease($hold);
        }

        return $hold;
    }

    /**
     * @return array<string, string> USD per 1M tokens, the decimal strings as received
     */
    private static function rates(Snapshot $snapshot): array
    {
        return [
            'input_text_tokens' => $snapshot->rates->inputText,
            'input_image_tokens' => $snapshot->rates->inputImage,
            'output_tokens' => $snapshot->rates->output,
            'reasoning_tokens' => $snapshot->rates->reasoning,
        ];
    }
}
