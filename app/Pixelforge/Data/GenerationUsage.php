<?php

namespace App\Pixelforge\Data;

final readonly class GenerationUsage
{
    public function __construct(
        public int $inputTextTokens,
        public int $inputImageTokens,
        public int $outputTokens,
        public int $reasoningTokens,
        public int $totalTokens,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            inputTextTokens: Fields::int($data, 'input_text_tokens'),
            inputImageTokens: Fields::int($data, 'input_image_tokens'),
            outputTokens: Fields::int($data, 'output_tokens'),
            reasoningTokens: Fields::int($data, 'reasoning_tokens'),
            totalTokens: Fields::int($data, 'total_tokens'),
        );
    }
}
