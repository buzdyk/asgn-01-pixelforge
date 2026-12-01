<?php

namespace App\Pixelforge\Webhooks;

/**
 * The type of a Pixelforge event: the `type` of the body, else the
 * Pixelforge-Event-Type header, else null.
 */
class EventType
{
    public static function resolve(mixed $bodyType, mixed $headerType): ?string
    {
        if (is_string($bodyType)) {
            return $bodyType;
        }

        return is_string($headerType) ? $headerType : null;
    }
}
