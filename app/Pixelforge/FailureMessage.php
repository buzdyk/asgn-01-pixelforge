<?php

namespace App\Pixelforge;

use App\Enums\GenerationStatus;

/**
 * The one message a user reads for a failed or rejected generation, chosen by its status and its
 * error_code when the row is read, never taken from the provider text (ADR 0017). error_message
 * stays a record for us; only the field error of a validation_failed rejection is shown.
 */
final class FailureMessage
{
    public const GENERATION_FAILED = "The model couldn't make an image for this prompt. Try rewording it.";

    public const PROVIDER_ERROR = 'Provider error. Retrying usually works.';

    public const CONTENT_POLICY = "This prompt was blocked by the provider's content policy.";

    public const BUSY = 'The provider is busy. Try again in a minute.';

    public const DAILY_LIMIT = 'Daily limit reached. Try again after 00:00 UTC.';

    public const GENERIC = 'Something went wrong on our side.';

    /** Each failed or rejected row cost nothing (ADR 0005). */
    public const NOTE = 'You were not charged.';

    /** The generic text that the submit job stored before ADR 0017; an old row may still hold it. */
    private const OLD_GENERIC = 'Something went wrong on our side. You were not charged.';

    /**
     * Null while the row is in flight or succeeded.
     */
    public static function for(GenerationStatus $status, ?string $errorCode, ?string $errorMessage = null): ?string
    {
        return match ($status) {
            GenerationStatus::Failed => match ($errorCode) {
                'generation_failed' => self::GENERATION_FAILED,
                'internal_error' => self::PROVIDER_ERROR,
                default => self::GENERIC,
            },
            GenerationStatus::Rejected => match ($errorCode) {
                'content_policy_violation' => self::CONTENT_POLICY,
                'rate_limit_exceeded', 'overloaded', 'concurrency_limit_exceeded' => self::BUSY,
                'daily_limit_exceeded' => self::DAILY_LIMIT,
                'validation_failed' => in_array($errorMessage, [null, '', self::OLD_GENERIC], true) ? self::GENERIC : $errorMessage,
                default => self::GENERIC,
            },
            GenerationStatus::Pending, GenerationStatus::Queued, GenerationStatus::Processing, GenerationStatus::Succeeded => null,
        };
    }

    /**
     * The message for a rejected row, for the submit job to store.
     */
    public static function rejected(?string $errorCode, ?string $errorMessage = null): string
    {
        return self::for(GenerationStatus::Rejected, $errorCode, $errorMessage) ?? self::GENERIC;
    }
}
