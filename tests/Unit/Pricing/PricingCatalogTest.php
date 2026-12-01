<?php

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\Pricing\PriceSource;
use App\Enums\Pricing\TokenType;
use App\Pricing\PriceList;
use App\Pricing\PricingCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;

const PRICING_URL = 'https://pixelforge.test/v1/pricing';

beforeEach(function () {
    config([
        'services.pixelforge.driver' => 'http',
        'services.pixelforge.base_url' => 'https://pixelforge.test/v1',
        'services.pixelforge.api_key' => 'pf_test_3a7e1c9b5d2f4a6e',
        'cache.default' => 'array',
    ]);

    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-01T09:00:00Z'));
});

function catalog(): PricingCatalog
{
    return app(PricingCatalog::class);
}

/**
 * Answers GET /v1/pricing with the given responses, in turn.
 */
function fakePricing(ResponseSequence $sequence): void
{
    Http::fake([PRICING_URL => $sequence]);
}

/**
 * The pricing fixture with one change, made by $change on its decoded array.
 *
 * @param  Closure(array<string, mixed>): array<string, mixed>  $change
 * @return array<string, mixed>
 */
function pricingWith(Closure $change): array
{
    return $change(pixelforgeFixture('pricing'));
}

/**
 * Each value of a price list but its source and fetch time, for a comparison.
 *
 * @return array<string, mixed>
 */
function priceListValues(PriceList $priceList): array
{
    $values = [
        'charactersPerTextToken' => $priceList->charactersPerTextToken,
        'textTokenVarianceBasisPoints' => $priceList->textTokenVarianceBasisPoints,
        'tokensPerReferenceImage' => $priceList->tokensPerReferenceImage,
    ];

    foreach (TokenType::cases() as $type) {
        $values['rates'][$type->value] = $priceList->rates->perTokenNanos($type);
    }

    foreach (GenerationQuality::cases() as $quality) {
        foreach (GenerationSize::cases() as $size) {
            $values['output'][$quality->value][$size->value] = $priceList->outputTokens($quality, $size);
        }

        $range = $priceList->reasoningTokens($quality);
        $values['reasoning'][$quality->value] = [$range->min, $range->max];
    }

    return $values;
}

/**
 * The values of tests/Fixtures/pixelforge/pricing.json.
 *
 * @return array<string, mixed>
 */
function fixtureValues(): array
{
    return [
        'charactersPerTextToken' => 4,
        'textTokenVarianceBasisPoints' => 1500,
        'tokensPerReferenceImage' => 765,
        'rates' => [
            'input_text_tokens' => 5_000,
            'input_image_tokens' => 10_000,
            'output_tokens' => 40_000,
            'reasoning_tokens' => 12_500,
        ],
        'output' => [
            'low' => ['1024x1024' => 280, '1536x1024' => 420, '1024x1536' => 420],
            'medium' => ['1024x1024' => 1100, '1536x1024' => 1650, '1024x1536' => 1650],
            'high' => ['1024x1024' => 4300, '1536x1024' => 6450, '1024x1536' => 6450],
        ],
        'reasoning' => [
            'low' => [0, 500],
            'medium' => [200, 2000],
            'high' => [1000, 8000],
        ],
    ];
}

function expectWarning(MockInterface $log, PriceSource $source): void
{
    $log->shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $message, array $context = []) => $context['source'] === $source->value);
}

it('is bound as a singleton', function () {
    expect(catalog())->toBe(catalog());
});

it('fetches the price list when none is cached, and caches it', function () {
    $log = Log::spy();
    fakePricing(Http::sequence()->push(pixelforgeFixture('pricing')));

    $priceList = catalog()->current();

    expect($priceList->source)->toBe(PriceSource::Fresh)
        ->and($priceList->fetchedAt?->toIso8601String())->toBe('2026-12-01T09:00:00+00:00')
        ->and(priceListValues($priceList))->toBe(fixtureValues());
    Http::assertSentCount(1);
    $log->shouldNotHaveReceived('warning');
});

it('returns the cached copy without a request while it is younger than the TTL', function () {
    fakePricing(Http::sequence()->push(pixelforgeFixture('pricing')));
    catalog()->current();

    $this->travel(3599)->seconds();
    $priceList = catalog()->current();

    expect($priceList->source)->toBe(PriceSource::Fresh)
        ->and($priceList->fetchedAt?->toIso8601String())->toBe('2026-12-01T09:00:00+00:00')
        ->and(priceListValues($priceList))->toBe(fixtureValues());
    Http::assertSentCount(1);
});

it('reads the TTL from services.pixelforge.pricing_ttl', function () {
    config(['services.pixelforge.pricing_ttl' => 60]);
    fakePricing(Http::sequence()->push(pixelforgeFixture('pricing'))->push(pixelforgeFixture('pricing')));
    catalog()->current();

    $this->travel(60)->seconds();
    $priceList = catalog()->current();

    expect($priceList->source)->toBe(PriceSource::Fresh)
        ->and($priceList->fetchedAt?->toIso8601String())->toBe('2026-12-01T09:01:00+00:00');
    Http::assertSentCount(2);
});

it('fetches again once the cached copy is as old as the TTL', function () {
    $changed = pricingWith(function (array $pricing) {
        $pricing['tokens']['per_reference_image'] = 800;

        return $pricing;
    });
    fakePricing(Http::sequence()->push(pixelforgeFixture('pricing'))->push($changed));
    catalog()->current();

    $this->travel(3600)->seconds();
    $priceList = catalog()->current();

    expect($priceList->source)->toBe(PriceSource::Fresh)
        ->and($priceList->tokensPerReferenceImage)->toBe(800)
        ->and($priceList->fetchedAt?->toIso8601String())->toBe('2026-12-01T10:00:00+00:00');
    Http::assertSentCount(2);
});

it('returns the last good copy as stale when the fetch fails, and waits 60 s to fetch again', function () {
    $log = Log::spy();
    fakePricing(Http::sequence()
        ->push(pixelforgeFixture('pricing'))
        ->push(pixelforgeFixture('error-rate-limit-exceeded'), 429)
        ->push(pixelforgeFixture('pricing')));
    catalog()->current();
    $this->travel(2)->hours();

    $stale = catalog()->current();

    expect($stale->source)->toBe(PriceSource::Stale)
        ->and($stale->fetchedAt?->toIso8601String())->toBe('2026-12-01T09:00:00+00:00')
        ->and(priceListValues($stale))->toBe(fixtureValues());
    expectWarning($log, PriceSource::Stale);
    Http::assertSentCount(2);

    $this->travel(59)->seconds();
    expect(catalog()->current()->source)->toBe(PriceSource::Stale);
    Http::assertSentCount(2);

    $this->travel(1)->seconds();
    $fresh = catalog()->current();

    expect($fresh->source)->toBe(PriceSource::Fresh)
        ->and($fresh->fetchedAt?->toIso8601String())->toBe('2026-12-01T11:01:00+00:00');
    Http::assertSentCount(3);
    $log->shouldHaveReceived('warning')->once();
});

it('waits for the Retry-After of a failed fetch when it is longer than 60 s', function () {
    fakePricing(Http::sequence()
        ->push(pixelforgeFixture('error-rate-limit-exceeded'), 429, ['Retry-After' => '300'])
        ->push(pixelforgeFixture('pricing')));

    expect(catalog()->current()->source)->toBe(PriceSource::Fallback);
    Http::assertSentCount(1);

    $this->travel(60)->seconds();
    expect(catalog()->current()->source)->toBe(PriceSource::Fallback);
    Http::assertSentCount(1);

    $this->travel(239)->seconds();
    expect(catalog()->current()->source)->toBe(PriceSource::Fallback);
    Http::assertSentCount(1);

    $this->travel(1)->seconds();
    expect(catalog()->current()->source)->toBe(PriceSource::Fresh);
    Http::assertSentCount(2);
});

it('waits at most one hour after a failed fetch, whatever the Retry-After says', function () {
    fakePricing(Http::sequence()
        ->push(pixelforgeFixture('error-rate-limit-exceeded'), 429, ['Retry-After' => '99999999'])
        ->push(pixelforgeFixture('pricing')));

    expect(catalog()->current()->source)->toBe(PriceSource::Fallback);
    Http::assertSentCount(1);

    $this->travel(3599)->seconds();
    expect(catalog()->current()->source)->toBe(PriceSource::Fallback);
    Http::assertSentCount(1);

    $this->travel(1)->seconds();
    expect(catalog()->current()->source)->toBe(PriceSource::Fresh);
    Http::assertSentCount(2);
});

it('returns the copy it has, with no request and no warning, while another caller fetches', function () {
    $log = Log::spy();
    fakePricing(Http::sequence()->push(pixelforgeFixture('pricing'))->push(pixelforgeFixture('pricing')));
    catalog()->current();
    $this->travel(2)->hours();

    $fetching = Cache::lock('pixelforge.pricing.fetch', 30);
    expect($fetching->get())->toBeTrue();

    $priceList = catalog()->current();

    expect($priceList->source)->toBe(PriceSource::Stale)
        ->and($priceList->fetchedAt?->toIso8601String())->toBe('2026-12-01T09:00:00+00:00');
    Http::assertSentCount(1);
    $log->shouldNotHaveReceived('warning');

    $fetching->release();

    expect(catalog()->current()->source)->toBe(PriceSource::Fresh);
    Http::assertSentCount(2);
});

it('returns the bundled fallback when the fetch fails and no good copy exists, and waits 60 s to fetch again', function () {
    $log = Log::spy();
    fakePricing(Http::sequence()->pushStatus(503)->push(pixelforgeFixture('pricing')));

    $fallback = catalog()->current();

    expect($fallback->source)->toBe(PriceSource::Fallback)
        ->and($fallback->fetchedAt)->toBeNull()
        ->and(priceListValues($fallback))->toBe(fixtureValues());
    expectWarning($log, PriceSource::Fallback);

    $this->travel(59)->seconds();
    expect(catalog()->current()->source)->toBe(PriceSource::Fallback);
    Http::assertSentCount(1);

    $this->travel(1)->seconds();
    expect(catalog()->current()->source)->toBe(PriceSource::Fresh);
    Http::assertSentCount(2);
    $log->shouldHaveReceived('warning')->once();
});

it('counts each kind of failed fetch as a failed fetch', function (Closure $fake) {
    $log = Log::spy();
    $fake();

    expect(catalog()->current()->source)->toBe(PriceSource::Fallback);
    expectWarning($log, PriceSource::Fallback);
})->with([
    'a 500' => fn () => fakePricing(Http::sequence()->pushStatus(500)),
    'a 401' => fn () => fakePricing(Http::sequence()->push(pixelforgeFixture('error-invalid-api-key'), 401)),
    'a connection error' => fn () => fakePricing(Http::sequence()->pushFailedConnection()),
    'a timeout' => fn () => Http::fake(function () {
        throw new ConnectionException('cURL error 28: Operation timed out after 15001 milliseconds');
    }),
    'a body that is not JSON' => fn () => fakePricing(Http::sequence()->push('<html>Bad gateway</html>')),
    'a body without rates' => fn () => fakePricing(Http::sequence()->push(['object' => 'pricing', 'currency' => 'usd'])),
    'a rate that is not a string' => fn () => fakePricing(Http::sequence()->push(pricingWith(function (array $pricing) {
        $pricing['rates']['output_tokens'] = 40;

        return $pricing;
    }))),
    'no API key' => fn () => config(['services.pixelforge.api_key' => null]),
    'the fake driver with no webhook secret' => fn () => config([
        'services.pixelforge.driver' => 'fake',
        'services.pixelforge.webhook_secret' => null,
    ]),
]);

it('fetches the price list of the fake driver with no HTTP call', function () {
    $log = Log::spy();
    config([
        'services.pixelforge.driver' => 'fake',
        'services.pixelforge.webhook_secret' => 'whsec_pricing_catalog_test',
    ]);
    Http::fake();

    $priceList = catalog()->current();

    expect($priceList->source)->toBe(PriceSource::Fresh)
        ->and($priceList->fetchedAt?->toIso8601String())->toBe('2026-12-01T09:00:00+00:00')
        ->and(priceListValues($priceList))->toBe(fixtureValues());
    Http::assertNothingSent();
    $log->shouldNotHaveReceived('warning');
});

it('refuses an invalid response and keeps the last good copy', function (Closure $change) {
    $log = Log::spy();
    fakePricing(Http::sequence()->push(pixelforgeFixture('pricing'))->push(pricingWith($change))->pushStatus(500));
    catalog()->current();
    $this->travel(1)->hours();

    $priceList = catalog()->current();

    expect($priceList->source)->toBe(PriceSource::Stale)
        ->and($priceList->fetchedAt?->toIso8601String())->toBe('2026-12-01T09:00:00+00:00')
        ->and(priceListValues($priceList))->toBe(fixtureValues());
    expectWarning($log, PriceSource::Stale);
    Http::assertSentCount(2);

    // The refused response replaced nothing: the copy stays the one of 09:00 after the wait.
    $this->travel(1)->minutes();

    expect(catalog()->current()->fetchedAt?->toIso8601String())->toBe('2026-12-01T09:00:00+00:00');
})->with([
    'currency eur' => [function (array $p) {
        $p['currency'] = 'eur';

        return $p;
    }],
    'unit per_1k_tokens' => [function (array $p) {
        $p['unit'] = 'per_1k_tokens';

        return $p;
    }],
    'a rate that is not a multiple of 4 nanodollars' => [function (array $p) {
        $p['rates']['input_text_tokens'] = '5.001';

        return $p;
    }],
    'a rate that is not whole nanodollars' => [function (array $p) {
        $p['rates']['reasoning_tokens'] = '12.5005';

        return $p;
    }],
    'a negative rate' => [function (array $p) {
        $p['rates']['output_tokens'] = '-40.00';

        return $p;
    }],
    'a missing size in output' => [function (array $p) {
        unset($p['tokens']['output']['high']['1024x1536']);

        return $p;
    }],
    'a missing quality in output' => [function (array $p) {
        unset($p['tokens']['output']['medium']);

        return $p;
    }],
    'a missing quality in reasoning' => [function (array $p) {
        unset($p['tokens']['reasoning']['low']);

        return $p;
    }],
    'a negative output count' => [function (array $p) {
        $p['tokens']['output']['low']['1024x1024'] = -1;

        return $p;
    }],
    'a negative reasoning min' => [function (array $p) {
        $p['tokens']['reasoning']['low']['min'] = -1;

        return $p;
    }],
    'a negative per_reference_image' => [function (array $p) {
        $p['tokens']['per_reference_image'] = -765;

        return $p;
    }],
    'a count that is not an int' => [function (array $p) {
        $p['tokens']['output']['low']['1024x1024'] = 280.5;

        return $p;
    }],
    'min above max' => [function (array $p) {
        $p['tokens']['reasoning']['high'] = ['min' => 8001, 'max' => 8000];

        return $p;
    }],
    'characters_per_text_token of 0' => [function (array $p) {
        $p['tokens']['characters_per_text_token'] = 0;

        return $p;
    }],
    'characters_per_text_token below 0' => [function (array $p) {
        $p['tokens']['characters_per_text_token'] = -4;

        return $p;
    }],
    'a text_token_variance of 1' => [function (array $p) {
        $p['tokens']['text_token_variance'] = 1;

        return $p;
    }],
]);

it('reads text_token_variance as basis points through its decimal string', function (mixed $variance, int $basisPoints) {
    fakePricing(Http::sequence()->push(pricingWith(function (array $pricing) use ($variance) {
        $pricing['tokens']['text_token_variance'] = $variance;

        return $pricing;
    })));

    $priceList = catalog()->current();

    expect($priceList->source)->toBe(PriceSource::Fresh)
        ->and($priceList->textTokenVarianceBasisPoints)->toBe($basisPoints);
})->with([
    'the number 0.15' => [0.15, 1500],
    'the string "0.15"' => ['0.15', 1500],
    'the string "0.1500"' => ['0.1500', 1500],
    'the number 0.1' => [0.1, 1000],
    'the number 0.0001' => [0.0001, 1],
    'the string "0.0001"' => ['0.0001', 1],
    'the number 0.9999' => [0.9999, 9999],
    'the number 0.29' => [0.29, 2900],
    'the number 0.57' => [0.57, 5700],
    'the number 0' => [0, 0],
    'the number 0.0' => [0.0, 0],
    'the string "0"' => ['0', 0],
]);

it('counts a text_token_variance out of range or with more than 4 places as a failed fetch', function (mixed $variance) {
    $log = Log::spy();
    fakePricing(Http::sequence()->push(pricingWith(function (array $pricing) use ($variance) {
        $pricing['tokens']['text_token_variance'] = $variance;

        return $pricing;
    })));

    expect(catalog()->current()->source)->toBe(PriceSource::Fallback);
    expectWarning($log, PriceSource::Fallback);
})->with([
    'the number 0.12345' => [0.12345],
    'the string "0.12345"' => ['0.12345'],
    'the number 0.00001' => [0.00001],
    'the number -0.15' => [-0.15],
    'the string "-0.15"' => ['-0.15'],
    'the number 1' => [1],
    'the number 1.0' => [1.0],
    'the string "1"' => ['1'],
    'the number 1.5' => [1.5],
    'the string ".15"' => ['.15'],
    'the string "abc"' => ['abc'],
    'null' => [null],
    'true' => [true],
]);

it('counts a text_token_variance too large for a float as a failed fetch, not an error', function () {
    // 1e999 decodes to INF; an array body cannot carry it, so the body is the raw fixture text.
    $body = str_replace('"text_token_variance": 0.15', '"text_token_variance": 1e999', (string) file_get_contents(base_path('tests/Fixtures/pixelforge/pricing.json')));
    $log = Log::spy();
    fakePricing(Http::sequence()->push($body));

    expect(catalog()->current()->source)->toBe(PriceSource::Fallback);
    expectWarning($log, PriceSource::Fallback);
});

/** 2026-12-01T09:00:00Z, the time of each test: an entry of this time would be fresh. */
const NOW_TIMESTAMP = 1_796_115_600;

dataset('cached entries that do not parse', [
    'a string' => [fn () => 'garbage'],
    'a list' => [fn () => [pixelforgeFixture('pricing'), NOW_TIMESTAMP]],
    'no response' => [fn () => ['fetched_at' => NOW_TIMESTAMP]],
    'a response that is not an array' => [fn () => ['response' => json_encode(pixelforgeFixture('pricing')), 'fetched_at' => NOW_TIMESTAMP]],
    'no fetched_at' => [fn () => ['response' => pixelforgeFixture('pricing')]],
    'a string fetched_at' => [fn () => ['response' => pixelforgeFixture('pricing'), 'fetched_at' => (string) NOW_TIMESTAMP]],
    'a float fetched_at' => [fn () => ['response' => pixelforgeFixture('pricing'), 'fetched_at' => (float) NOW_TIMESTAMP]],
    'a response in eur' => [fn () => ['response' => pricingWith(function (array $p) {
        $p['currency'] = 'eur';

        return $p;
    }), 'fetched_at' => NOW_TIMESTAMP]],
    'a response with a refused rate' => [fn () => ['response' => pricingWith(function (array $p) {
        $p['rates']['output_tokens'] = '-40.00';

        return $p;
    }), 'fetched_at' => NOW_TIMESTAMP]],
]);

it('counts a cached entry that does not parse as none, and falls back when the fetch fails', function (mixed $entry) {
    Cache::forever('pixelforge.pricing.last_good', $entry);
    fakePricing(Http::sequence()->pushStatus(503));

    expect(catalog()->current()->source)->toBe(PriceSource::Fallback);
    Http::assertSentCount(1);
})->with('cached entries that do not parse');

it('counts a cached entry that does not parse as none, and replaces it with a fetch', function (mixed $entry) {
    Cache::forever('pixelforge.pricing.last_good', $entry);
    fakePricing(Http::sequence()->push(pixelforgeFixture('pricing')));

    $priceList = catalog()->current();

    expect($priceList->source)->toBe(PriceSource::Fresh)
        ->and(priceListValues($priceList))->toBe(fixtureValues());
    Http::assertSentCount(1);

    expect(catalog()->current()->source)->toBe(PriceSource::Fresh);
    Http::assertSentCount(1);
})->with('cached entries that do not parse');

it('bundles a fallback with the values of the pricing fixture', function () {
    $fallback = PriceList::fromArray(
        json_decode((string) file_get_contents(resource_path('pixelforge/pricing-fallback.json')), true, flags: JSON_THROW_ON_ERROR),
        PriceSource::Fallback,
        null,
    );
    $fixture = PriceList::fromArray(pixelforgeFixture('pricing'), PriceSource::Fresh, CarbonImmutable::now());

    expect(priceListValues($fallback))->toBe(priceListValues($fixture))
        ->and(priceListValues($fallback))->toBe(fixtureValues());
});

it('gives the cached copy for display, Fresh then Stale by its age, with no request and no lock', function () {
    // A second answer is ready, so a fetch from cached() would succeed and show as Fresh.
    fakePricing(Http::sequence()->push(pixelforgeFixture('pricing'))->push(pixelforgeFixture('pricing')));
    catalog()->current();

    expect(catalog()->cached()->source)->toBe(PriceSource::Fresh);

    $this->travel(2)->hours();

    // Another owner holds the fetch lock: cached() does not need it.
    $fetching = Cache::lock('pixelforge.pricing.fetch', 30, 'another-owner');
    expect($fetching->get())->toBeTrue();
    $whileLocked = catalog()->cached();
    $fetching->release();

    // The lock is free: cached() still does not fetch.
    $unlocked = catalog()->cached();

    expect($whileLocked->source)->toBe(PriceSource::Stale)
        ->and($unlocked->source)->toBe(PriceSource::Stale)
        ->and($unlocked->fetchedAt?->toIso8601String())->toBe('2026-12-01T09:00:00+00:00')
        ->and(priceListValues($unlocked))->toBe(fixtureValues());
    Http::assertSentCount(1);
});

it('gives the bundled copy for display when nothing is cached, with no request', function () {
    fakePricing(Http::sequence()->push(pixelforgeFixture('pricing')));

    expect(catalog()->cached()->source)->toBe(PriceSource::Fallback);
    Http::assertNothingSent();
});
