<?php

namespace App\Providers;

use App\Pixelforge\HttpPixelforge;
use App\Pixelforge\Pixelforge;
use App\Pixelforge\PixelforgeNotConfigured;
use App\Pricing\PricingCatalog;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\ServiceProvider;

class PixelforgeServiceProvider extends ServiceProvider
{
    /**
     * Bind the Pixelforge driver that services.pixelforge.driver names, and the price list of
     * the estimate.
     */
    public function register(): void
    {
        $this->app->singleton(Pixelforge::class, function (): Pixelforge {
            $config = $this->app->make(Repository::class);
            $driver = $config->string('services.pixelforge.driver');

            // The fake driver comes with ASGN-42.
            if ($driver !== 'http') {
                throw PixelforgeNotConfigured::unknownDriver($driver);
            }

            $apiKey = $config->get('services.pixelforge.api_key');

            if (! is_string($apiKey) || $apiKey === '') {
                throw PixelforgeNotConfigured::missing('PIXELFORGE_API_KEY');
            }

            return new HttpPixelforge(
                baseUrl: $config->string('services.pixelforge.base_url'),
                apiKey: $apiKey,
                connectTimeout: $config->integer('services.pixelforge.connect_timeout'),
                timeout: $config->integer('services.pixelforge.timeout'),
            );
        });

        $this->app->singleton(PricingCatalog::class, fn (): PricingCatalog => new PricingCatalog(
            container: $this->app,
            cache: $this->app->make(Cache::class),
            ttl: $this->app->make(Repository::class)->integer('services.pixelforge.pricing_ttl'),
            fallbackPath: resource_path('pixelforge/pricing-fallback.json'),
        ));
    }
}
