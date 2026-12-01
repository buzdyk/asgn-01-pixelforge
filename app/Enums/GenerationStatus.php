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

    /**
     * True only for a real forward move (ADR 0007). The same status gives false: the caller
     * writes nothing. Rejected comes only from Pending.
     */
    public function canTransitionTo(self $to): bool
    {
        if ($this === $to || $this->isTerminal()) {
            return false;
        }

        if ($to === self::Rejected) {
            return $this === self::Pending;
        }

        return $to->rank() > $this->rank();
    }

    /** Succeeded, Failed and Rejected. */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::Succeeded, self::Failed, self::Rejected => true,
            self::Pending, self::Queued, self::Processing => false,
        };
    }

    /** The place in the provider chain. Rejected has its own rule in canTransitionTo. */
    private function rank(): int
    {
        return match ($this) {
            self::Pending => 0,
            self::Queued => 1,
            self::Processing => 2,
            self::Succeeded, self::Failed, self::Rejected => 3,
        };
    }
}
