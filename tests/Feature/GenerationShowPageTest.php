<?php

use App\Enums\CreditPack;
use App\Models\Generation;
use App\Models\User;
use App\Money\Money;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The generation prop of the detail page as the browser gets it.
 *
 * @return array<string, mixed>
 */
function detailProps(TestCase $test, Generation $generation): array
{
    $page = $test->actingAs($generation->user)->get(route('generations.show', $generation))->assertOk()->viewData('page');

    return $page['props']['generation'];
}

/**
 * Each key of a nested array, at any depth.
 *
 * @param  array<mixed>  $array
 * @return list<string|int>
 */
function detailKeys(array $array): array
{
    $keys = array_keys($array);

    foreach ($array as $value) {
        if (is_array($value)) {
            $keys = [...$keys, ...detailKeys($value)];
        }
    }

    return $keys;
}

test('a guest is redirected to the login page', function () {
    $generation = Generation::factory()->create();

    $this->get(route('generations.show', $generation))->assertRedirect(route('login'));
});

test('the generation of another user is not found', function () {
    $generation = Generation::factory()->succeeded()->create();

    $this->actingAs(User::factory()->create())
        ->get(route('generations.show', $generation))
        ->assertNotFound();
});

test('an unknown ID is not found', function (string $id) {
    $this->actingAs(User::factory()->create())
        ->get(route('generations.show', $id))
        ->assertNotFound();
})->with([
    'a UUID with no row' => fn () => (string) Str::uuid7(),
    'not a UUID' => 'abc',
]);

test('the page renders the GenerationShow component with the fields of the contract', function () {
    $generation = Generation::factory()->succeeded()->create(['reference_images' => ['https://example.com/a.png']]);

    $this->actingAs($generation->user)
        ->get(route('generations.show', $generation))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('GenerationShow')
            ->where('generation.id', $generation->id)
            ->where('generation.prompt', $generation->prompt)
            ->where('generation.reference_images', ['https://example.com/a.png']));

    $props = detailProps($this, $generation);

    expect(array_keys($props))->toBe([
        'id', 'prompt', 'size', 'quality', 'status', 'is_terminal', 'waiting_for_slot', 'image', 'estimate', 'charge', 'failure', 'created_at',
        'reference_images', 'timeline', 'breakdown',
    ])
        ->and($props['timeline'])->toBe([
            'created_at' => $generation->created_at->utc()->toIso8601ZuluString(),
            'queued_at' => $generation->queued_at->utc()->toIso8601ZuluString(),
            'started_at' => $generation->started_at->utc()->toIso8601ZuluString(),
            'completed_at' => $generation->completed_at->utc()->toIso8601ZuluString(),
            'rejected_at' => null,
        ]);
});

test('an in-flight generation has a placeholder, the estimate only and no breakdown', function (string $state) {
    $generation = Generation::factory()->{$state}()->create();

    $props = detailProps($this, $generation);

    expect($props['status'])->toBe($state)
        ->and($props['is_terminal'])->toBeFalse()
        ->and($props['image'])->toBe(['url' => null, 'expired' => false])
        ->and($props['estimate'])->toBe([
            'min' => $generation->estimate_min->format(),
            'max' => $generation->estimate_max->format(),
            'min_exact' => $generation->estimate_min->formatFull(),
            'max_exact' => $generation->estimate_max->formatFull(),
        ])
        ->and($props['charge'])->toBeNull()
        ->and($props['breakdown'])->toBeNull();
})->with(['pending', 'queued', 'processing']);

test('a succeeded generation before its expiry has its image, its charge and 4 lines', function () {
    $generation = Generation::factory()->succeeded()->create();

    $this->travelTo($generation->image_url_expires_at->subSecond());
    $props = detailProps($this, $generation);

    expect($props['is_terminal'])->toBeTrue()
        ->and($props['image'])->toBe(['url' => $generation->image_url, 'expired' => false])
        ->and($props['charge'])->toBe([
            'kind' => 'charged',
            'amount' => $generation->user_charge->format(),
            'exact' => $generation->user_charge->formatFull(),
        ])
        ->and($props['breakdown']['lines'])->toBe([
            ['type' => 'input_text_tokens', 'tokens' => 12, 'rate' => '$6.25', 'amount' => '$0.0001', 'exact' => '$0.000075000'],
            ['type' => 'input_image_tokens', 'tokens' => 765, 'rate' => '$12.50', 'amount' => '$0.0096', 'exact' => '$0.009562500'],
            ['type' => 'output_tokens', 'tokens' => 6450, 'rate' => '$50.00', 'amount' => '$0.3225', 'exact' => '$0.322500000'],
            ['type' => 'reasoning_tokens', 'tokens' => 3184, 'rate' => '$15.625', 'amount' => '$0.0498', 'exact' => '$0.049750000'],
        ]);
});

test('the exact breakdown lines sum to the user charge', function () {
    $generation = Generation::factory()->succeeded()->create();

    $lines = detailProps($this, $generation)['breakdown']['lines'];
    $sum = array_sum(array_map(fn (array $line) => Money::parse(ltrim($line['exact'], '$'))->nanos(), $lines));

    expect($sum)->toBe($generation->user_charge->nanos());
});

test('a succeeded generation at or after its expiry has no url and is expired; the cost stays', function (int $seconds) {
    $generation = Generation::factory()->succeeded()->create();

    $this->travelTo($generation->image_url_expires_at->addSeconds($seconds));
    $props = detailProps($this, $generation);

    expect($props['image'])->toBe(['url' => null, 'expired' => true])
        ->and($props['charge']['kind'])->toBe('charged')
        ->and($props['breakdown']['lines'])->toHaveCount(4);
})->with(['at the expiry' => 0, 'after the expiry' => 60]);

test('a succeeded generation with no expiry is expired', function () {
    $generation = Generation::factory()->succeeded()->create(['image_url_expires_at' => null]);

    expect(detailProps($this, $generation)['image'])->toBe(['url' => null, 'expired' => true]);
});

test('failed work is free, with no breakdown and no image', function (string $state) {
    $generation = Generation::factory()->{$state}()->create();

    $props = detailProps($this, $generation);

    expect($props['is_terminal'])->toBeTrue()
        ->and($props['charge'])->toBe(['kind' => 'free', 'amount' => '$0.00', 'exact' => '$0.000000000'])
        ->and($props['breakdown'])->toBeNull()
        ->and($props['image'])->toBe(['url' => null, 'expired' => false]);
})->with(['failed', 'rejected']);

test('the timeline of a rejected generation has its rejected_at', function () {
    $generation = Generation::factory()->rejected()->create();

    expect(detailProps($this, $generation)['timeline'])->toBe([
        'created_at' => $generation->created_at->utc()->toIso8601ZuluString(),
        'queued_at' => null,
        'started_at' => null,
        'completed_at' => null,
        'rejected_at' => $generation->rejected_at->utc()->toIso8601ZuluString(),
    ]);
});

test('the props never hold the provider cost, a provider rate, the usage or the rates', function (string $state) {
    $generation = Generation::factory()->{$state}()->create();

    $response = $this->actingAs($generation->user)->get(route('generations.show', $generation))->assertOk();
    $props = $response->viewData('page')['props'];
    $keys = detailKeys($props);

    // The credit packs are a shared constant ($5.00, $10.00, $25.00) that equals provider rates
    // by chance. They are pinned to the constant, then left out of the search of the amounts.
    expect($props['creditPacks'])->toBe(CreditPack::options());
    unset($props['creditPacks']);
    $json = (string) json_encode($props);

    expect($keys)->not->toContain('provider_cost')
        ->and($keys)->not->toContain('usage')
        ->and($keys)->not->toContain('rates');

    // The provider rates as Pixelforge sends them, and as the screen would format them. $12.50
    // is also the user rate of image tokens, so the provider rates are checked as decimals.
    foreach (['5.00', '10.00', '40.00', '12.50'] as $rate) {
        expect($json)->not->toContain('"'.$rate.'"');
    }

    foreach (['$5.00', '$10.00', '$40.00'] as $rate) {
        expect($json)->not->toContain($rate);
    }

    if ($generation->provider_cost !== null) {
        expect($json)->not->toContain($generation->provider_cost->format())
            ->and($json)->not->toContain($generation->provider_cost->formatFull())
            ->and($json)->not->toContain($generation->provider_cost->toDecimal());
    }
})->with(['queued', 'succeeded', 'failed']);

test('a partial reload of generation returns generation only', function () {
    $generation = Generation::factory()->processing()->create();
    $url = route('generations.show', $generation);
    $version = $this->actingAs($generation->user)->get($url)->viewData('page')['version'];

    $response = $this->actingAs($generation->user)->get($url, [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) $version,
        'X-Inertia-Partial-Component' => 'GenerationShow',
        'X-Inertia-Partial-Data' => 'generation',
    ]);

    $response->assertOk()->assertHeader('X-Inertia', 'true');
    expect(array_keys($response->json('props')))->toEqualCanonicalizing(['errors', 'generation'])
        ->and($response->json('props.generation.id'))->toBe($generation->id)
        ->and($response->json('props.generation.status'))->toBe('processing');
});
