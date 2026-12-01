<?php

namespace App\Pixelforge;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * A non-2xx answer of Pixelforge, with the fields of its error envelope.
 */
final class PixelforgeRequestFailed extends RuntimeException
{
    /**
     * @param  array<array-key, mixed>  $errors  The problems per parameter, e.g. ['size' => ['…']].
     */
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly ?string $errorCode = null,
        public readonly ?string $type = null,
        public readonly ?string $param = null,
        public readonly array $errors = [],
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $status);
    }

    public static function fromResponse(string $method, string $path, Response $response): self
    {
        $error = $response->json('error');
        $error = is_array($error) ? $error : [];
        $string = fn (string $key): ?string => is_string($error[$key] ?? null) ? $error[$key] : null;

        $code = $string('code');
        $retryAfter = $response->header('Retry-After');

        return new self(
            message: "Pixelforge {$method} {$path} answered {$response->status()}"
                .($code === null ? '' : " {$code}")
                .($string('message') === null ? '.' : ": {$string('message')}"),
            status: $response->status(),
            errorCode: $code,
            type: $string('type'),
            param: $string('param'),
            errors: is_array($error['errors'] ?? null) ? $error['errors'] : [],
            retryAfter: ctype_digit($retryAfter) ? (int) $retryAfter : null,
        );
    }
}
