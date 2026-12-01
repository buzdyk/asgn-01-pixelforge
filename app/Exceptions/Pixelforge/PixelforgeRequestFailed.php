<?php

namespace App\Exceptions\Pixelforge;

use App\Exceptions\Pixelforge\Errors\ConcurrencyLimitExceeded;
use App\Exceptions\Pixelforge\Errors\ContentPolicyViolation;
use App\Exceptions\Pixelforge\Errors\DailyLimitExceeded;
use App\Exceptions\Pixelforge\Errors\DateRangeTooLong;
use App\Exceptions\Pixelforge\Errors\IdempotencyKeyReused;
use App\Exceptions\Pixelforge\Errors\InvalidApiKey;
use App\Exceptions\Pixelforge\Errors\NotFound;
use App\Exceptions\Pixelforge\Errors\Overloaded;
use App\Exceptions\Pixelforge\Errors\RateLimitExceeded;
use App\Exceptions\Pixelforge\Errors\ValidationFailed;
use Illuminate\Http\Client\Response;

/**
 * A non-2xx answer of Pixelforge, with the fields of its error envelope. Each documented error code
 * has a subclass in App\Exceptions\Pixelforge\Errors, chosen by the code alone, whatever the
 * status. This class itself is an unknown code or a body that is not an error envelope.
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

        return self::fromEnvelope(
            $method,
            $path,
            $response->status(),
            is_array($error) ? $error : [],
            ['Retry-After' => $response->header('Retry-After')],
        );
    }

    /**
     * The exception of an answer with this status, error envelope and headers. The code of the
     * envelope picks the class; the Retry-After header gives retryAfter when it is whole seconds.
     *
     * @param  array<array-key, mixed>  $error  The `error` object of the body.
     * @param  array<string, string>  $headers  The headers of the answer, any case of the names.
     */
    public static function fromEnvelope(string $method, string $path, int $status, array $error, array $headers = []): self
    {
        $string = fn (string $key): ?string => is_string($error[$key] ?? null) ? $error[$key] : null;

        $code = $string('code');
        $retryAfter = array_change_key_case($headers, CASE_LOWER)['retry-after'] ?? '';

        $class = self::CLASSES[$code ?? ''] ?? self::class;

        return new $class(
            message: "Pixelforge {$method} {$path} answered {$status}"
                .($code === null ? '' : " {$code}")
                .($string('message') === null ? '.' : ": {$string('message')}"),
            status: $status,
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
