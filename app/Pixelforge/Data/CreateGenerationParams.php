<?php

namespace App\Pixelforge\Data;

use App\Pixelforge\Quality;
use App\Pixelforge\Size;

final readonly class CreateGenerationParams
{
    /**
     * @param  list<string>  $referenceImages
     * @param  array<array-key, string>  $metadata  A numeric key such as "42" is an int in PHP.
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
     * @return array{prompt: string, size: string, quality: string, reference_images?: list<string>, metadata?: object}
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

        // As an object, so that numeric keys such as "0" encode as a JSON object, not a list.
        if ($this->metadata !== []) {
            $body['metadata'] = (object) $this->metadata;
        }

        return $body;
    }
}
