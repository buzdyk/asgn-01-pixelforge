<?php

namespace App\Pixelforge;

use App\Enums\Pixelforge\GenerationStatus;
use App\Exceptions\Pixelforge\Errors\InvalidApiKey;
use App\Exceptions\Pixelforge\GenerationOutcomeUnknown;
use App\Exceptions\Pixelforge\PixelforgeRequestFailed;
use App\Exceptions\Pixelforge\PixelforgeUnreachable;
use App\Pixelforge\Data\CreateGenerationParams;
use App\Pixelforge\Data\Generation;
use App\Pixelforge\Data\GenerationPage;
use App\Pixelforge\Data\Pricing;
use App\Pixelforge\Data\UsageReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * The only class that calls Pixelforge over HTTP. A non-2xx answer throws the
 * PixelforgeRequestFailed subclass of its error code (App\Exceptions\Pixelforge\Errors), and an
 * invalid_api_key is also logged at error level. A connection error or a timeout throws
 * PixelforgeUnreachable, or GenerationOutcomeUnknown on create, with the ConnectionException as its
 * previous exception.
 */
final class HttpPixelforge implements Pixelforge
{
    public function __construct(
        private readonly string $baseUrl,
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly int $connectTimeout,
        private readonly int $timeout,
    ) {}

    public function createGeneration(CreateGenerationParams $params, string $idempotencyKey): Generation
    {
        $response = $this->send('POST', 'generations', $params->toBody(), $idempotencyKey);

        return Generation::fromArray($this->json($response), $response->header('Idempotent-Replayed') === 'true');
    }

    public function getGeneration(string $id): Generation
    {
        return Generation::fromArray($this->json($this->send('GET', 'generations/'.rawurlencode($id))));
    }

    public function listGenerations(?int $limit = null, ?GenerationStatus $status = null, ?string $cursor = null): GenerationPage
    {
        if ($limit !== null && ($limit < 1 || $limit > 100)) {
            throw new InvalidArgumentException("The limit must be from 1 to 100, got {$limit}.");
        }

        $query = array_filter(
            ['limit' => $limit, 'status' => $status?->value, 'cursor' => $cursor],
            fn (int|string|null $value): bool => $value !== null,
        );

        return GenerationPage::fromArray($this->json($this->send('GET', 'generations', $query)));
    }

    public function getPricing(): Pricing
    {
        return Pricing::fromArray($this->json($this->send('GET', 'pricing')));
    }

    public function getUsage(CarbonImmutable $start, CarbonImmutable $end): UsageReport
    {
        $query = [
            'start_date' => $start->utc()->format('Y-m-d'),
            'end_date' => $end->utc()->format('Y-m-d'),
        ];

        return UsageReport::fromArray($this->json($this->send('GET', 'usage', $query)));
    }

    /**
     * @param  array<string, mixed>  $data  The query of a GET, the JSON body of a POST.
     * @param  ?string  $idempotencyKey  Only on create: a connection error then has an unknown outcome.
     */
    private function send(string $method, string $path, array $data = [], ?string $idempotencyKey = null): Response
    {
        $headers = $idempotencyKey === null ? [] : ['Idempotency-Key' => $idempotencyKey];

        try {
            $response = $this->request()->withHeaders($headers)->send($method, $path, [
                $method === 'GET' ? 'query' : 'json' => $data,
            ]);
        } catch (ConnectionException $e) {
            throw $idempotencyKey === null
                ? new PixelforgeUnreachable($method, '/'.$path, $e)
                : new GenerationOutcomeUnknown($idempotencyKey, $e);
        }

        $this->logRateLimit($method, $path, $response);

        if (! $response->successful()) {
            $exception = PixelforgeRequestFailed::fromResponse($method, '/'.$path, $response);

            if ($exception instanceof InvalidApiKey) {
                Log::error('Pixelforge rejected the API key. Check PIXELFORGE_API_KEY.', [
                    'method' => $method,
                    'path' => '/'.$path,
                    'status' => $response->status(),
                ]);
            }

            throw $exception;
        }

        return $response;
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withToken($this->apiKey)
            ->acceptJson()
            ->asJson()
            ->connectTimeout($this->connectTimeout)
            ->timeout($this->timeout);
    }

    private function logRateLimit(string $method, string $path, Response $response): void
    {
        if (! $response->hasHeader('X-RateLimit-Limit') && ! $response->hasHeader('X-RateLimit-Remaining')) {
            return;
        }

        Log::debug('Pixelforge rate limit', [
            'method' => $method,
            'path' => '/'.$path,
            'limit' => $response->header('X-RateLimit-Limit'),
            'remaining' => $response->header('X-RateLimit-Remaining'),
        ]);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function json(Response $response): array
    {
        $data = $response->json();

        if (! is_array($data)) {
            throw new UnexpectedValueException("Pixelforge answered {$response->status()} with a body that is not a JSON object.");
        }

        return $data;
    }
}
