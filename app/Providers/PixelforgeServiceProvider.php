<?php

namespace App\Providers;

use App\Exceptions\Pixelforge\PixelforgeNotConfigured;
use App\Pixelforge\Fake\FakePixelforge;
use App\Pixelforge\HttpPixelforge;
use App\Pixelforge\Pixelforge;
use App\Pixelforge\RetryPolicy;
use App\Pricing\CostCalculator;
use App\Pricing\PricingCatalog;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\ServiceProvider;

class PixelforgeServiceProvider extends ServiceProvider
{
    /**
     * Bind the Pixelforge driver that services.pixelforge.driver names, the price list of the
     * estimate, and the retry policy of a failed call.
     */
    public function register(): void
    {
        $this->app->singleton(Pixelforge::class, function (): Pixelforge {
            $config = $this->app->make(Repository::class);
            $driver = $config->string('services.pixelforge.driver');

            return match ($driver) {
                'http' => $this->http($config),
                'fake' => $this->fake($config),
                default => throw PixelforgeNotConfigured::unknownDriver($driver),
            };
        });

        $this->app->singleton(PricingCatalog::class, fn (): PricingCatalog => new PricingCatalog(
            container: $this->app,
            cache: $this->app->make(Cache::class),
            ttl: $this->app->make(Repository::class)->integer('services.pixelforge.pricing_ttl'),
            fallbackPath: resource_path('pixelforge/pricing-fallback.json'),
        ));

        $this->app->singleton(RetryPolicy::class, function (): RetryPolicy {
            $config = $this->app->make(Repository::class);

            return new RetryPolicy(
                maxAttempts: $config->integer('services.pixelforge.retry.max_attempts'),
                baseSeconds: $config->integer('services.pixelforge.retry.base_seconds'),
                capSeconds: $config->integer('services.pixelforge.retry.cap_seconds'),
                maxRetryAfterSeconds: $config->integer('services.pixelforge.retry.max_retry_after_seconds'),
            );
        });
    }

    private function http(Repository $config): HttpPixelforge
    {
        $apiKey = $config->get('services.pixelforge.api_key');

        if (! is_string($apiKey) || $apiKey === '') {
            throw PixelforgeNotConfigured::missing('PIXELFORGE_API_KEY', 'http');
        }

        return new HttpPixelforge(
            baseUrl: $config->string('services.pixelforge.base_url'),
            apiKey: $apiKey,
            connectTimeout: $config->integer('services.pixelforge.connect_timeout'),
            timeout: $config->integer('services.pixelforge.timeout'),
        );
    }

    /** The fake needs no API key, but signs its webhooks with the secret (ADR 0009). */
    private function fake(Repository $config): FakePixelforge
    {
        if ($this->app->isProduction()) {
            throw PixelforgeNotConfigured::fakeInProduction();
        }

        $secret = $config->get('services.pixelforge.webhook_secret');

        if (! is_string($secret) || $secret === '') {
            throw PixelforgeNotConfigured::missing('PIXELFORGE_WEBHOOK_SECRET', 'fake');
        }

        return new FakePixelforge(
            costs: $this->app->make(CostCalculator::class),
            randomFailures: $config->boolean('services.pixelforge.fake.random_failures'),
            cache: $this->app->make(Cache::class),
            ratePerMinute: $config->integer('services.pixelforge.fake.rate_per_minute'),
            dailyLimit: $config->integer('services.pixelforge.fake.daily_limit'),
            rejectKey: $config->boolean('services.pixelforge.fake.reject_key'),
        );
    }
}
