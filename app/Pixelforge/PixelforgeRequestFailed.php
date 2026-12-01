<?php

namespace App\Pixelforge;

use App\Pixelforge\Errors\ConcurrencyLimitExceeded;
use App\Pixelforge\Errors\ContentPolicyViolation;
use App\Pixelforge\Errors\DailyLimitExceeded;
use App\Pixelforge\Errors\DateRangeTooLong;
use App\Pixelforge\Errors\IdempotencyKeyReused;
use App\Pixelforge\Errors\InvalidApiKey;
use App\Pixelforge\Errors\NotFound;
use App\Pixelforge\Errors\Overloaded;
use App\Pixelforge\Errors\RateLimitExceeded;
use App\Pixelforge\Errors\ValidationFailed;
use Illuminate\Http\Client\Response;

/**
 * A non-2xx answer of Pixelforge, with the fields of its error envelope. Each documented error
 * code has a subclass in App\Pixelforge\Errors, chosen by the code alone, whatever the status.
 * This class itself is an unknown code or a body that is not an error envelope.
 *
 * @phpstan-consistent-constructor
 */
class PixelforgeRequestFailed extends PixelforgeException
{
    /**
     * @var array<string, class-string<self>>
     */
    private const CLASSES = [
        'invalid_api_key' => InvalidApiKey::class,
        'validation_failed' => ValidationFailed::class,
        'content_policy_violation' => ContentPolicyViolation::class,
        'not_found' => NotFound::class,
        'idempotency_key_reused' => IdempotencyKeyReused::class,
        'rate_limit_exceeded' => RateLimitExceeded::class,
        'concurrency_limit_exceeded' => ConcurrencyLimitExceeded::class,
        'daily_limit_exceeded' => DailyLimitExceeded::class,
        'overloaded' => Overloaded::class,
        'date_range_too_long' => DateRangeTooLong::class,
    ];

    /**
     * @param  array<array-key, mixed>  $errors  The problems per parameter, e.g. ['size' => ['…']].
     * @param  ?string  $errorMessage  The message of the error envelope, as Pixelforge wrote it.
     */
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly ?string $errorCode = null,
        public readonly ?string $type = null,
        public readonly ?string $param = null,
        public readonly array $errors = [],
        public readonly ?int $retryAfter = null,
        public readonly ?string $errorMessage = null,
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

        $class = self::CLASSES[$code ?? ''] ?? self::class;

        return new $class(
            message: "Pixelforge {$method} {$path} answered {$response->status()}"
                .($code === null ? '' : " {$code}")
                .($string('message') === null ? '.' : ": {$string('message')}"),
            status: $response->status(),
            errorCode: $code,
            type: $string('type'),
            param: $string('param'),
            errors: is_array($error['errors'] ?? null) ? $error['errors'] : [],
            retryAfter: ctype_digit($retryAfter) ? (int) $retryAfter : null,
            errorMessage: $string('message'),
        );
    }

    /**
     * An unknown answer: a 5xx is usually transient, a 4xx with no known code is not.
     */
    public function retryable(): bool
    {
        return $this->status >= 500;
    }
}
