<?php

namespace App\Pixelforge\Webhooks;

/**
 * What EventProcessor did with one event. Each outcome is a 200 to Pixelforge.
 */
enum EventOutcome
{
    /** The event_id was already stored: no write and no apply. */
    case Duplicate;

    /** Stored with processed_at, and the generation applied. */
    case Applied;

    /** Stored with no processed_at: no local generation follows it. */
    case UnknownGeneration;

    /** Stored with no processed_at: a type that we do not apply. */
    case UnknownType;
}
