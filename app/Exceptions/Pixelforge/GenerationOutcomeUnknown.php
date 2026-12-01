<?php

namespace App\Exceptions\Pixelforge;

use Illuminate\Http\Client\ConnectionException;

/**
 * A create got no answer, so Pixelforge may or may not have created the generation. Send it
 * again with the same idempotency key: a create that went through is replayed, not repeated.
 */
final class GenerationOutcomeUnknown extends PixelforgeUnreachable
{
    public function __construct(
        public readonly string $idempotencyKey,
        ConnectionException $previous,
    ) {
        parent::__construct('POST', '/generations', $previous);
    }
}
