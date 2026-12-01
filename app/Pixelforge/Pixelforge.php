<?php

namespace App\Pixelforge;

use App\Enums\Pixelforge\GenerationStatus;
use App\Pixelforge\Data\CreateGenerationParams;
use App\Pixelforge\Data\Generation;
use App\Pixelforge\Data\GenerationPage;
use App\Pixelforge\Data\Pricing;
use App\Pixelforge\Data\UsageReport;
use Carbon\CarbonImmutable;

/**
 * The Pixelforge API (https://pixelforge.promptedit.dev/docs). A call that Pixelforge fails throws
 * a PixelforgeException, and retryable() says whether a retry can help: on a non-2xx answer the
 * PixelforgeRequestFailed subclass of its error code (App\Exceptions\Pixelforge\Errors), or the
 * base class for an unknown code; on a connection error or a timeout PixelforgeUnreachable
 * (GenerationOutcomeUnknown on createGeneration). A 2xx body that the client cannot map throws
 * UnexpectedValueException; listGenerations throws InvalidArgumentException for a limit outside 1
 * to 100.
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
