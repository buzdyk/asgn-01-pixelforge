<?php

use App\Models\Generation;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The generations prop of the History page as the browser gets it.
 *
 * @return array<string, mixed>
 */
function historyProps(TestCase $test, User $user, string $query = ''): array
{
    $page = $test->actingAs($user)->get(route('history').$query)->assertOk()->viewData('page');

    return $page['props']['generations'];
}

/**
 * The one row of the history of a user with one generation.
 *
 * @return array<string, mixed>
 */
function historyRow(TestCase $test, Generation $generation): array
{
    $rows = historyProps($test, $generation->user)['data'];
    expect($rows)->toHaveCount(1);

    return $rows[0];
}

/**
 * Each key of a nested array, at any depth.
 *
 * @param  array<mixed>  $array
 * @return list<string|int>
 */
function historyKeys(array $array): array
{
    $keys = array_keys($array);

    foreach ($array as $value) {
        if (is_array($value)) {
            $keys = [...$keys, ...historyKeys($value)];
        }
    }

    return $keys;
}

test('a guest is redirected to the login page', function () {
    $this->get(route('history'))->assertRedirect(route('login'));
});

test('the page lists only the generations of the user', function () {
    $user = User::factory()->create();
    $mine = Generation::factory()->for($user)->create();
    Generation::factory()->count(2)->create();

    $this->actingAs($user)
        ->get(route('history'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('History')
            ->has('generations.data', 1)
            ->where('generations.data.0.id', $mine->id));
});

test('a user with no generations gets an empty list', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('history'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('generations.data', 0)
            ->where('generations.meta.total', 0));
});

test('the rows are newest first, then by id, 20 per page', function () {
    $user = User::factory()->create();
    $tied = now()->subHour();
    $generations = collect(range(1, 23))->map(fn (int $minutes) => Generation::factory()->for($user)->create([
        'created_at' => $minutes <= 3 ? $tied : now()->subMinutes($minutes + 60),
    ]));
    $expected = $generations
        ->sort(fn (Generation $a, Generation $b) => [$b->created_at, $b->id] <=> [$a->created_at, $a->id])
        ->pluck('id')
        ->values();

    $first = historyProps($this, $user);
    $second = historyProps($this, $user, '?page=2');

    expect(array_column($first['data'], 'id'))->toBe($expected->take(20)->all())
        ->and(array_column($second['data'], 'id'))->toBe($expected->slice(20)->values()->all())
        ->and($first['meta']['per_page'])->toBe(20)
        ->and($first['meta']['total'])->toBe(23)
        ->and($first['links']['next'])->toContain('page=2')
        ->and($second['links']['prev'])->toContain('page=1');
});

test('a page past the end redirects to the last page', function () {
    $user = User::factory()->create();
    Generation::factory()->count(3)->for($user)->create();

    $this->actingAs($user)
        ->get(route('history', ['page' => 5]))
        ->assertRedirect(route('history', ['page' => 1]));
});

test('a user with no generations past page 1 gets the empty list, not a redirect', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('history', ['page' => 2]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('generations.data', 0)
            ->where('generations.meta.total', 0));
});

test('a row has the fields of the contract', function () {
    $generation = Generation::factory()->succeeded()->create();

    $row = historyRow($this, $generation);

    expect(array_keys($row))->toBe(['id', 'prompt', 'size', 'quality', 'status', 'is_terminal', 'waiting_for_slot', 'image', 'estimate', 'charge', 'failure', 'created_at'])
        ->and($row['prompt'])->toBe($generation->prompt)
        ->and($row['size'])->toBe($generation->size->value)
        ->and($row['quality'])->toBe($generation->quality->value)
        ->and($row['estimate'])->toBe([
            'min' => $generation->estimate_min->format(),
            'max' => $generation->estimate_max->format(),
            'min_exact' => $generation->estimate_min->formatFull(),
            'max_exact' => $generation->estimate_max->formatFull(),
        ])
        ->and($row['created_at'])->toBe($generation->created_at->utc()->toIso8601ZuluString());
});

test('the props never hold the provider cost, the usage or the rates', function () {
    $user = User::factory()->create();
    Generation::factory()->for($user)->succeeded()->create();
    $props = historyProps($this, $user);

    $keys = historyKeys($props);

    expect($keys)->not->toContain('provider_cost')
        ->and($keys)->not->toContain('usage')
        ->and($keys)->not->toContain('rates');
});

test('the terminal flag and the charge follow the status', function (string $state, string $status, bool $terminal, ?string $kind) {
    $generation = Generation::factory()->{$state}()->create();

    $row = historyRow($this, $generation);

    expect($row['status'])->toBe($status)
        ->and($row['is_terminal'])->toBe($terminal)
        ->and($row['charge']['kind'] ?? null)->toBe($kind);
})->with([
    'pending' => ['pending', 'pending', false, null],
    'queued' => ['queued', 'queued', false, null],
    'processing' => ['processing', 'processing', false, null],
    'succeeded' => ['succeeded', 'succeeded', true, 'charged'],
    'failed' => ['failed', 'failed', true, 'free'],
    'rejected' => ['rejected', 'rejected', true, 'free'],
]);

test('a succeeded generation shows its user charge', function () {
    $generation = Generation::factory()->succeeded()->create();

    expect(historyRow($this, $generation)['charge'])->toBe([
        'kind' => 'charged',
        'amount' => $generation->user_charge->format(),
        'exact' => $generation->user_charge->formatFull(),
    ]);
});

test('failed work is free', function (string $state) {
    $generation = Generation::factory()->{$state}()->create();

    expect(historyRow($this, $generation)['charge'])->toBe([
        'kind' => 'free',
        'amount' => '$0.00',
        'exact' => '$0.000000000',
    ]);
})->with(['failed', 'rejected']);

test('an image before its expiry has its url', function () {
    $generation = Generation::factory()->succeeded()->create();

    $this->travelTo($generation->image_url_expires_at->subSecond());

    expect(historyRow($this, $generation)['image'])->toBe(['url' => $generation->image_url, 'expired' => false]);
});

test('an image at or after its expiry has no url and is expired', function (int $seconds) {
    $generation = Generation::factory()->succeeded()->create();

    $this->travelTo($generation->image_url_expires_at->addSeconds($seconds));

    expect(historyRow($this, $generation)['image'])->toBe(['url' => null, 'expired' => true]);
})->with(['at the expiry' => 0, 'after the expiry' => 60]);

test('a generation with no image has no url and is not expired', function (string $state) {
    $generation = Generation::factory()->{$state}()->create();

    expect(historyRow($this, $generation)['image'])->toBe(['url' => null, 'expired' => false]);
})->with(['pending', 'queued', 'processing', 'failed', 'rejected']);

test('a partial reload of generations returns generations only', function () {
    $user = User::factory()->create();
    Generation::factory()->for($user)->queued()->create();
    $version = $this->actingAs($user)->get(route('history'))->viewData('page')['version'];

    $response = $this->actingAs($user)->get(route('history'), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) $version,
        'X-Inertia-Partial-Component' => 'History',
        'X-Inertia-Partial-Data' => 'generations',
    ]);

    // errors is the one prop that Inertia always sends; the shared name and auth stay out.
    $response->assertOk()->assertHeader('X-Inertia', 'true');
    expect(array_keys($response->json('props')))->toEqualCanonicalizing(['errors', 'generations'])
        ->and($response->json('props.generations.data'))->toHaveCount(1);
});

test('a pending row that waits for a free slot says so', function (string $state, bool $waiting, bool $expected) {
    $generation = Generation::factory()->{$state}()->create(['waiting_since' => $waiting ? now()->subMinute() : null]);

    expect(historyRow($this, $generation)['waiting_for_slot'])->toBe($expected);
})->with([
    'pending, waiting' => ['pending', true, true],
    'pending, not waiting' => ['pending', false, false],
    // The wait start stays as a record after the row moves on.
    'queued after a wait' => ['queued', true, false],
    'succeeded after a wait' => ['succeeded', true, false],
    'rejected after a wait' => ['rejected', true, false],
]);

test('the History page gets the slot wait of a waiting row', function () {
    $generation = Generation::factory()->create(['waiting_since' => now()->subMinute()]);

    $this->actingAs($generation->user)
        ->get(route('history'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('History')
            ->where('generations.data.0.status', 'pending')
            ->where('generations.data.0.waiting_for_slot', true));
});
