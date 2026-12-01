<?php

namespace App\Enums;

/**
 * The status of a local generation. Pending and Rejected are ours: before the submit, and a
 * submit that Pixelforge refused. The others are the statuses of Pixelforge.
 */
enum GenerationStatus: string
{
    case Pending = 'pending';
    case Queued = 'queued';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Rejected = 'rejected';
}
