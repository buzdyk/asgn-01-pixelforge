<?php

namespace App\Pixelforge\Data;

use App\Pixelforge\Quality;
use App\Pixelforge\Size;

final readonly class CreateGenerationParams
{
    /**
     * @param  list<string>  $referenceImages
     * @param  array<string, string>  $metadata
     */
    public function __construct(
        public string $prompt,
        public Size $size = Size::Square,
        public Quality $quality = Quality::Medium,
        public array $referenceImages = [],
        public array $metadata = [],
    ) {}

    /**
     * The body of POST /generations: only the documented keys, since Pixelforge rejects any other.
     *
     * @return array{prompt: string, size: string, quality: string, reference_images?: list<string>, metadata?: array<string, string>}
     */
    public function toBody(): array
    {
        $body = [
            'prompt' => $this->prompt,
            'size' => $this->size->value,
            'quality' => $this->quality->value,
        ];

        if ($this->referenceImages !== []) {
            $body['reference_images'] = $this->referenceImages;
        }

        // An empty metadata array would encode as a JSON list, not an object.
        if ($this->metadata !== []) {
            $body['metadata'] = $this->metadata;
        }

        return $body;
    }
}
