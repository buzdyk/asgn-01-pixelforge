<?php

namespace App\Pricing;

use App\Enums\Pricing\PriceSource;
use App\Enums\Pricing\TokenType;
use App\Exceptions\Pixelforge\PixelforgeException;
use App\Exceptions\Pixelforge\PixelforgeNotConfigured;
use App\Exceptions\Pixelforge\PixelforgeRequestFailed;
use App\Exceptions\Pricing\InvalidRateException;
use App\Pixelforge\Data\Pricing;
use App\Pixelforge\Pixelforge;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Log;
use LogicException;
use UnexpectedValueException;

/**
 * The price list of the estimate: GET /v1/pricing, cached for the TTL, with the last good copy
 * and then a bundled fallback for when a fetch fails (ADR 0006). The cache holds plain arrays.
 */
final class PricingCatalog
{
    /** The last valid response and its fetch time: ['response' => array, 'fetched_at' => int]. */
    private const LAST_GOOD_KEY = 'pixelforge.pricing.last_good';

    /**
     * Set after a failed fetch for RETRY_SECONDS, or for the Retry-After of the answer when it
     * is longer, up to MAX_PAUSE_SECONDS, so a down Pixelforge is not asked each time.
     */
    private const FAILED_KEY = 'pixelforge.pricing.failed';

    private const RETRY_SECONDS = 60;

    /** The longest pause after a failed fetch, whatever the Retry-After says. */
    private const MAX_PAUSE_SECONDS = 3600;

    /** Held during a fetch, so that only one caller waits on Pixelforge at a time. */
    private const FETCH_LOCK_KEY = 'pixelforge.pricing.fetch';

    /** Longer than the connect timeout and the timeout of the request together. */
    private const FETCH_LOCK_SECONDS = 30;

    private ?PriceList $fallback = null;

    public function __construct(
        private readonly Container $container,
        private readonly Cache $cache,
        private readonly int $ttl,
        private readonly string $fallbackPath,
    ) {}

    /**
     * Never throws for a Pixelforge failure: it falls back to the stale copy, then to the bundled one.
     */
    public function current(): PriceList
    {
        $lastGood = $this->lastGood();

        if ($lastGood?->source === PriceSource::Fresh) {
            return $lastGood;
        }

        if ($this->cache->has(self::FAILED_KEY)) {
            return $lastGood ?? $this->fallback();
        }

        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            throw new LogicException('The cache store of the price list must support locks.');
        }

        // Another caller is fetching: it does not wait, and it takes the copy it has.
        $lock = $store->lock(self::FETCH_LOCK_KEY, self::FETCH_LOCK_SECONDS);

        if (! $lock->get()) {
            return $lastGood ?? $this->fallback();
        }

        try {
            return $this->fetch();
        } catch (PixelforgeNotConfigured|PixelforgeException|HttpClientException|UnexpectedValueException|InvalidRateException $e) {
            $retryAfter = $e instanceof PixelforgeRequestFailed ? ($e->retryAfter ?? 0) : 0;
            $this->cache->put(self::FAILED_KEY, true, min(max(self::RETRY_SECONDS, $retryAfter), self::MAX_PAUSE_SECONDS));
            $priceList = $lastGood ?? $this->fallback();

            Log::warning('The Pixelforge price list could not be fetched; the estimate uses the '.$priceList->source->value.' copy.', [
                'source' => $priceList->source->value,
                'exception' => $e::class,
                'reason' => $e->getMessage(),
            ]);

            return $priceList;
        } finally {
            $lock->release();
        }
    }

    /**
     * The price list for a page that shows an estimate: the last good copy, Fresh or Stale by its
     * age, else the bundled one. One cache read. It never fetches and never takes the lock, so a
     * polled page never waits on Pixelforge (ADR 0010).
     */
    public function cached(): PriceList
    {
        return $this->lastGood() ?? $this->fallback();
    }

    private function fetch(): PriceList
    {
        $response = self::response($this->container->make(Pixelforge::class)->getPricing());
        $fetchedAt = CarbonImmutable::now()->getTimestamp();

        $priceList = PriceList::fromArray($response, PriceSource::Fresh, CarbonImmutable::createFromTimestampUTC($fetchedAt));

        $this->cache->forever(self::LAST_GOOD_KEY, ['response' => $response, 'fetched_at' => $fetchedAt]);

        return $priceList;
    }

    /**
     * The cached copy, Fresh while it is younger than the TTL, Stale after. A cache entry that no
     * longer parses, e.g. after a change of the rules, counts as none.
     */
    private function lastGood(): ?PriceList
    {
        $entry = $this->cache->get(self::LAST_GOOD_KEY);

        if (! is_array($entry) || ! is_array($entry['response'] ?? null) || ! is_int($entry['fetched_at'] ?? null)) {
            return null;
        }

        $age = CarbonImmutable::now()->getTimestamp() - $entry['fetched_at'];
        $source = $age < $this->ttl ? PriceSource::Fresh : PriceSource::Stale;

        try {
            return PriceList::fromArray($entry['response'], $source, CarbonImmutable::createFromTimestampUTC($entry['fetched_at']));
        } catch (UnexpectedValueException|InvalidRateException) {
            return null;
        }
    }

    /**
     * The bundled copy of the published values. It ships with the app, so a broken file throws.
     */
    private function fallback(): PriceList
    {
        if ($this->fallback !== null) {
            return $this->fallback;
        }

        $response = json_decode((string) file_get_contents($this->fallbackPath), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($response)) {
            throw new LogicException("The fallback price list {$this->fallbackPath} is not a JSON object.");
        }

        return $this->fallback = PriceList::fromArray($response, PriceSource::Fallback, null);
    }

    /**
     * The decoded response, as a plain array for the cache.
     *
     * @return array<string, mixed>
     */
    private static function response(Pricing $pricing): array
    {
        return [
            'currency' => $pricing->currency,
            'unit' => $pricing->unit,
            'rates' => [
                TokenType::InputText->value => $pricing->rates->inputText,
                TokenType::InputImage->value => $pricing->rates->inputImage,
                TokenType::Output->value => $pricing->rates->output,
                TokenType::Reasoning->value => $pricing->rates->reasoning,
            ],
            'tokens' => $pricing->tokens,
        ];
    }
}
