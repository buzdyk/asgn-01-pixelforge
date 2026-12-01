<?php

namespace App\Exceptions\Pixelforge\Errors;

use App\Exceptions\Pixelforge\PixelforgeRequestFailed;

/**
 * The prompt was rejected (content_policy_violation). Nothing was created or billed.
 */
final class ContentPolicyViolation extends PixelforgeRequestFailed
{
    public function retryable(): bool
    {
        return false;
    }
}
