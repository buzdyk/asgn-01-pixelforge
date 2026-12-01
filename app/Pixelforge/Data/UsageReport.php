<?php

namespace App\Pixelforge\Data;

final readonly class UsageReport
{
    /**
     * @param  list<UsageDay>  $days
     */
    public function __construct(
        public array $days,
        public UsageDay $total,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            days: array_map(UsageDay::fromArray(...), Fields::objectList($data, 'data')),
            total: UsageDay::fromArray(Fields::array($data, 'total')),
        );
    }
}
