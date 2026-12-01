<?php

namespace App\Exceptions\Pixelforge;

use RuntimeException;

/**
 * A Pixelforge generation with no local row: none for its metadata.local_id or its id, or the
 * row of its local_id already follows another Pixelforge generation.
 */
final class UnknownGeneration extends RuntimeException
{
    public static function for(string $pixelforgeId, ?string $localId): self
    {
        return new self(sprintf(
            'No local generation for the Pixelforge generation "%s" (local_id %s).',
            $pixelforgeId,
            $localId === null ? 'none' : '"'.$localId.'"',
        ));
    }

    public static function claimedByAnother(string $pixelforgeId, string $localId, string $otherPixelforgeId): self
    {
        return new self(sprintf(
            'The local generation "%s" of the Pixelforge generation "%s" follows "%s".',
            $localId,
            $pixelforgeId,
            $otherPixelforgeId,
        ));
    }
}
