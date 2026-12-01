<?php

namespace App\Pixelforge\Data;

final readonly class GenerationPage
{
    /**
     * @param  list<Generation>  $data
     */
    public function __construct(
        public array $data,
        public bool $hasMore,
        public ?string $nextCursor,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            data: array_map(Generation::fromArray(...), Fields::objectList($data, 'data')),
            hasMore: Fields::bool($data, 'has_more'),
            nextCursor: Fields::nullableString($data, 'next_cursor'),
        );
    }
}
