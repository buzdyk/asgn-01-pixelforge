<?php

namespace App\Pixelforge\Data;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\Pixelforge\GenerationStatus;
use Carbon\CarbonImmutable;

final readonly class Generation
{
    /**
     * @param  list<string>  $referenceImages
     * @param  array<array-key, string>  $metadata  A numeric key such as "42" is an int in PHP.
     */
    public function __construct(
        public string $id,
        public GenerationStatus $status,
        public string $prompt,
        public GenerationSize $size,
        public GenerationQuality $quality,
        public array $referenceImages,
        public array $metadata,
        public ?string $imageUrl,
        public ?CarbonImmutable $imageUrlExpiresAt,
        public ?GenerationUsage $usage,
        public Rates $rates,
        public ?GenerationError $error,
        public CarbonImmutable $createdAt,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $completedAt,
        public bool $replayed = false,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data, bool $replayed = false): self
    {
        $usage = Fields::nullableArray($data, 'usage');
        $error = Fields::nullableArray($data, 'error');

        return new self(
            id: Fields::string($data, 'id'),
            status: Fields::enum($data, 'status', GenerationStatus::class),
            prompt: Fields::string($data, 'prompt'),
            size: Fields::enum($data, 'size', GenerationSize::class),
            quality: Fields::enum($data, 'quality', GenerationQuality::class),
            referenceImages: Fields::stringList($data, 'reference_images'),
            metadata: Fields::stringMap($data, 'metadata'),
            imageUrl: Fields::nullableString($data, 'image_url'),
            imageUrlExpiresAt: Fields::nullableTime($data, 'image_url_expires_at'),
            usage: $usage === null ? null : GenerationUsage::fromArray($usage),
            rates: Rates::fromArray(Fields::array($data, 'rates')),
            error: $error === null ? null : GenerationError::fromArray($error),
            createdAt: Fields::time($data, 'created_at'),
            startedAt: Fields::nullableTime($data, 'started_at'),
            completedAt: Fields::nullableTime($data, 'completed_at'),
            replayed: $replayed,
        );
    }
}
