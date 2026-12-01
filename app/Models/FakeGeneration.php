<?php

namespace App\Models;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\Pixelforge\Fake\Keyword;
use App\Enums\Pixelforge\GenerationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;

/**
 * A generation that the fake Pixelforge knows (ADR 0009). Only FakePixelforge writes it, so no
 * attribute is fillable.
 *
 * @property string $id 'gen_' + ULID.
 * @property GenerationStatus $status
 * @property string $prompt
 * @property GenerationSize $size
 * @property GenerationQuality $quality
 * @property list<string> $reference_images
 * @property array<array-key, string> $metadata
 * @property string|null $image_url Unused: toApi() signs the URL of the image when it is read.
 * @property CarbonImmutable|null $image_url_expires_at
 * @property array<string, int>|null $usage
 * @property array<string, string> $rates USD per 1M tokens, as decimal strings.
 * @property array{code: string, message: string}|null $error
 * @property string $idempotency_key
 * @property string $params_hash
 * @property list<string> $keywords The values of the Keyword cases of the prompt.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $completed_at
 * @property string|null $processing_event The raw body of the generation.processing event, kept for [reorder] only.
 */
#[Table('fake_pixelforge_generations', keyType: 'string', incrementing: false)]
#[WithoutTimestamps]
class FakeGeneration extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => GenerationStatus::class,
            'size' => GenerationSize::class,
            'quality' => GenerationQuality::class,
            'reference_images' => 'array',
            'metadata' => 'array',
            'image_url_expires_at' => 'datetime',
            'usage' => 'array',
            'rates' => 'array',
            'error' => 'array',
            'keywords' => 'array',
            'created_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * The generation object of the API, as the HTTP driver decodes it from a response.
     *
     * @return array<string, mixed>
     */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'object' => 'generation',
            'status' => $this->status->value,
            'prompt' => $this->prompt,
            'size' => $this->size->value,
            'quality' => $this->quality->value,
            'reference_images' => $this->reference_images,
            'metadata' => $this->metadata,
            'image_url' => $this->imageUrl(),
            'image_url_expires_at' => self::time($this->image_url_expires_at),
            'usage' => $this->usage,
            'rates' => $this->rates,
            'error' => $this->error,
            'created_at' => self::time($this->created_at),
            'started_at' => self::time($this->started_at),
            'completed_at' => self::time($this->completed_at),
        ];
    }

    public function hasKeyword(Keyword $keyword): bool
    {
        return in_array($keyword->value, $this->keywords, true);
    }

    /**
     * A URL of the fake image route, signed on each read and valid until image_url_expires_at, so
     * a get, a list or a webhook carries a fresh URL with the same expiry.
     */
    private function imageUrl(): ?string
    {
        if ($this->status !== GenerationStatus::Succeeded || $this->image_url_expires_at === null) {
            return null;
        }

        return URL::temporarySignedRoute('fake-pixelforge.image', $this->image_url_expires_at, ['id' => $this->id]);
    }

    private static function time(?CarbonImmutable $time): ?string
    {
        return $time?->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
