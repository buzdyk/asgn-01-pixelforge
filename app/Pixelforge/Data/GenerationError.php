<?php

namespace App\Pixelforge\Data;

final readonly class GenerationError
{
    public function __construct(
        public string $code,
        public string $message,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            code: Fields::string($data, 'code'),
            message: Fields::string($data, 'message'),
        );
    }
}
