<?php

namespace App\Exceptions\Pixelforge\Errors;

use App\Exceptions\Pixelforge\PixelforgeRequestFailed;
use Carbon\CarbonImmutable;

/**
 * The daily generation quota (UTC) is used up (daily_limit_exceeded). A retry helps only after
 * resetsAt, the next UTC midnight after the answer.
 */
final class DailyLimitExceeded extends PixelforgeRequestFailed
{
    public readonly CarbonImmutable $resetsAt;

    /**
     * @param  array<array-key, mixed>  $errors
     */
    public function __construct(
        string $message,
        int $status,
        ?string $errorCode = null,
        ?string $type = null,
        ?string $param = null,
        array $errors = [],
        ?int $retryAfter = null,
        ?string $errorMessage = null,
    ) {
        parent::__construct($message, $status, $errorCode, $type, $param, $errors, $retryAfter, $errorMessage);

        $this->resetsAt = now('UTC')->toImmutable()->startOfDay()->addDay();
    }

    public function retryable(): bool
    {
        return false;
    }
}
