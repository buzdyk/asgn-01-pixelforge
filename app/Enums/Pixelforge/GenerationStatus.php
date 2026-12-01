<?php

namespace App\Enums\Pixelforge;

use App\Enums\GenerationStatus as LocalGenerationStatus;

/**
 * The status of a generation as Pixelforge reports it. The local status has two more cases of
 * its own (pending, rejected); toLocal() is the one mapping from this status to the local one.
 */
enum GenerationStatus: string
{
    case Queued = 'queued';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    /** No default arm: a new provider case fails the type check and the test until it is mapped. */
    public function toLocal(): LocalGenerationStatus
    {
        return match ($this) {
            self::Queued => LocalGenerationStatus::Queued,
            self::Processing => LocalGenerationStatus::Processing,
            self::Succeeded => LocalGenerationStatus::Succeeded,
            self::Failed => LocalGenerationStatus::Failed,
        };
    }
}
