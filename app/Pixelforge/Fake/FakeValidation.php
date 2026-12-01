<?php

namespace App\Pixelforge\Fake;

use App\Pixelforge\Data\CreateGenerationParams;
use Illuminate\Support\Str;

/**
 * The parameter checks of POST /v1/generations that the docs list. The size and the quality are
 * enums of the client, and toBody() sends no unknown parameter, so neither is checked here.
 */
final class FakeValidation
{
    public const MAX_PROMPT_LENGTH = 4000;

    public const MAX_REFERENCE_IMAGES = 4;

    public const MAX_METADATA_KEYS = 20;

    public const MAX_METADATA_VALUE_LENGTH = 500;

    /**
     * Every problem of the params, by parameter, in the order of the body: empty when they are valid.
     *
     * @return array<string, list<string>>
     */
    public static function errors(CreateGenerationParams $params): array
    {
        return array_filter([
            'prompt' => self::prompt($params->prompt),
            'reference_images' => self::referenceImages($params->referenceImages),
            'metadata' => self::metadata($params->metadata),
        ]);
    }

    /**
     * @return list<string>
     */
    private static function prompt(string $prompt): array
    {
        if (trim($prompt) === '') {
            return ['The prompt field is required.'];
        }

        // Characters, not bytes, as the max:4000 of the form.
        if (mb_strlen($prompt) > self::MAX_PROMPT_LENGTH) {
            return ['The prompt field must not be greater than '.self::MAX_PROMPT_LENGTH.' characters.'];
        }

        return [];
    }

    /**
     * @param  list<string>  $urls
     * @return list<string>
     */
    private static function referenceImages(array $urls): array
    {
        $errors = [];

        if (count($urls) > self::MAX_REFERENCE_IMAGES) {
            $errors[] = 'The reference images field must not have more than '.self::MAX_REFERENCE_IMAGES.' items.';
        }

        foreach ($urls as $index => $url) {
            if (! Str::isUrl($url, ['http', 'https'])) {
                $errors[] = "The reference_images.{$index} field must be a valid http or https URL.";
            }
        }

        return $errors;
    }

    /**
     * @param  array<array-key, string>  $metadata
     * @return list<string>
     */
    private static function metadata(array $metadata): array
    {
        $errors = [];

        if (count($metadata) > self::MAX_METADATA_KEYS) {
            $errors[] = 'The metadata field must not have more than '.self::MAX_METADATA_KEYS.' keys.';
        }

        foreach ($metadata as $key => $value) {
            if (mb_strlen($value) > self::MAX_METADATA_VALUE_LENGTH) {
                $errors[] = "The metadata.{$key} field must not be greater than ".self::MAX_METADATA_VALUE_LENGTH.' characters.';
            }
        }

        return $errors;
    }
}
