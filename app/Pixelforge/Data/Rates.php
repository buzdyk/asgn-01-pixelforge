<?php

namespace App\Pixelforge\Data;

/**
 * USD per 1M tokens, as the exact decimal strings of the API, e.g. "5.00".
 */
final readonly class Rates
{
    public function __construct(
        public string $inputText,
        public string $inputImage,
        public string $output,
        public string $reasoning,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            inputText: Fields::string($data, 'input_text_tokens'),
            inputImage: Fields::string($data, 'input_image_tokens'),
            output: Fields::string($data, 'output_tokens'),
            reasoning: Fields::string($data, 'reasoning_tokens'),
        );
    }
}
