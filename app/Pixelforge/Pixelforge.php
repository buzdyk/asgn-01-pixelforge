<?php

namespace App\Pixelforge;

use App\Pixelforge\Data\CreateGenerationParams;
use App\Pixelforge\Data\Generation;
use App\Pixelforge\Data\GenerationPage;
use App\Pixelforge\Data\Pricing;
use App\Pixelforge\Data\UsageReport;
use Carbon\CarbonImmutable;

/**
 * The Pixelforge API (https://pixelforge.promptedit.dev/docs). Each method throws a
 * PixelforgeException: on a non-2xx answer the PixelforgeRequestFailed subclass of the error
 * code (App\Pixelforge\Errors: InvalidApiKey, ValidationFailed, ContentPolicyViolation,
 * NotFound, IdempotencyKeyReused, RateLimitExceeded, ConcurrencyLimitExceeded,
 * DailyLimitExceeded, Overloaded, DateRangeTooLong), or PixelforgeRequestFailed itself for an
 * unknown code; on a connection error or a timeout PixelforgeUnreachable, which is
 * GenerationOutcomeUnknown on createGeneration. retryable() says whether a retry can help. A
 * response that it cannot map throws UnexpectedValueException.
 */
interface Pixelforge
{
    public function createGeneration(CreateGenerationParams $params, string $idempotencyKey): Generation;

    public function getGeneration(string $id): Generation;

    public function listGenerations(?int $limit = null, ?GenerationStatus $status = null, ?string $cursor = null): GenerationPage;

    public function getPricing(): Pricing;

    /**
     * The billed usage per UTC day, from the day of $start to the day of $end, both inclusive.
     */
    public function getUsage(CarbonImmutable $start, CarbonImmutable $end): UsageReport;
}
