<?php

use App\Models\Charge;
use App\Models\User;
use App\Reports\DayComparison;
use App\Reports\ReportRange;
use App\Reports\UsageComparison;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Pixelforge\Fake\FakeQueue;

const USAGE_BASE = 'https://pixelforge.test/v1';
const USAGE_KEY = 'pf_test_3e5a7c9b1d2f4a6c';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 15:00:00', 'UTC'));

    config([
        'services.pixelforge.driver' => 'http',
        'services.pixelforge.base_url' => USAGE_BASE,
        'services.pixelforge.api_key' => USAGE_KEY,
    ]);

    Http::preventStrayRequests();
});

/**
 * A GET /v1/usage body in the shape of tests/Fixtures/pixelforge/usage.json, with the given days.
 *
 * @param  array<string, array{0: int, 1: string}>  $days  [generations, cost_usd] by date.
 * @return array<string, mixed>
 */
function usageBody(string $start, string $end, array $days): array
{
    $fixture = pixelforgeFixture('usage');
    $entry = $fixture['data'][0];

    return [
        ...$fixture,
        'start_date' => $start,
        'end_date' => $end,
        'data' => array_map(
            fn (string $date, array $day): array => [...$entry, 'date' => $date, 'generations' => $day[0], 'cost_usd' => $day[1]],
            array_keys($days),
            array_values($days),
        ),
    ];
}

/**
 * Each date of the range with no usage.
 *
 * @return array<string, array{0: int, 1: string}>
 */
function noUsage(string $from, string $to): array
{
    return array_fill_keys(ReportRange::of($from, $to)->dates(), [0, '0.000000000']);
}

/**
 * @return list<DayComparison>
 */
function compareUsage(string $from, string $to): array
{
    return app(UsageComparison::class)->compare(ReportRange::date($from), ReportRange::date($to));
}

/**
 * @param  array<string, array{0: int, 1: string}>  $days  [generations, cost_usd] by date.
 */
function fakeUsage(string $from, string $to, array $days): void
{
    Http::fake([USAGE_BASE.'/usage*' => Http::response(usageBody($from, $to, $days))]);
}

function usageAdmin(): User
{
    return User::factory()->admin()->create();
}

test('the same count and the same cost is a match', function () {
    Charge::factory()->onDay('2026-11-01')->amounts(100_000_000, 150_000_000)->create();
    Charge::factory()->onDay('2026-11-01')->amounts(69_080_000, 90_000_000)->create();
    fakeUsage('2026-11-01', '2026-11-02', ['2026-11-01' => [2, '0.169080000'], '2026-11-02' => [0, '0.000000000']]);

    $days = compareUsage('2026-11-01', '2026-11-02');

    expect(array_map(fn (DayComparison $day) => $day->toArray(), $days))->toBe([
        [
            'date' => '2026-11-01',
            'matches' => true,
            'ours' => ['generations' => 2, 'cost' => '$0.169080000'],
            'theirs' => ['generations' => 2, 'cost' => '$0.169080000'],
            'diff' => ['generations' => 0, 'cost' => '$0.000000000'],
        ],
        [
            'date' => '2026-11-02',
            'matches' => true,
            'ours' => ['generations' => 0, 'cost' => '$0.000000000'],
            'theirs' => ['generations' => 0, 'cost' => '$0.000000000'],
            'diff' => ['generations' => 0, 'cost' => '$0.000000000'],
        ],
    ]);

    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request->url() === USAGE_BASE.'/usage?start_date=2026-11-01&end_date=2026-11-02');
});

test('a day with no usage on either side matches at zero', function () {
    fakeUsage('2026-11-05', '2026-11-05', noUsage('2026-11-05', '2026-11-05'));

    [$day] = compareUsage('2026-11-05', '2026-11-05');

    expect($day->matches)->toBeTrue()
        ->and($day->ourGenerations)->toBe(0)
        ->and($day->theirGenerations)->toBe(0)
        ->and($day->ourCost->isZero())->toBeTrue()
        ->and($day->theirCost->isZero())->toBeTrue();
});

test('a different count is a mismatch, with the signed difference ours minus theirs', function () {
    Charge::factory()->onDay('2026-11-01')->amounts(169_080_000, 200_000_000)->create();
    fakeUsage('2026-11-01', '2026-11-01', ['2026-11-01' => [3, '0.169080000']]);

    [$day] = compareUsage('2026-11-01', '2026-11-01');

    expect($day->matches)->toBeFalse()
        ->and($day->toArray()['diff'])->toBe(['generations' => -2, 'cost' => '$0.000000000']);
});

test('a cost that differs by one nanodollar is a mismatch', function () {
    Charge::factory()->onDay('2026-11-01')->amounts(169_080_001, 200_000_000)->create();
    fakeUsage('2026-11-01', '2026-11-01', ['2026-11-01' => [1, '0.169080000']]);

    [$day] = compareUsage('2026-11-01', '2026-11-01');

    expect($day->matches)->toBeFalse()
        ->and($day->toArray())->toMatchArray([
            'ours' => ['generations' => 1, 'cost' => '$0.169080001'],
            'theirs' => ['generations' => 1, 'cost' => '$0.169080000'],
            'diff' => ['generations' => 0, 'cost' => '+$0.000000001'],
        ]);
});

test('a range over 92 days is split into calls of at most 92 days, joined by date', function () {
    Charge::factory()->onDay('2026-04-03')->amounts(5_000_000, 6_000_000)->create();
    Charge::factory()->onDay('2026-07-04')->amounts(7_000_000, 8_000_000)->create();

    // 2026-01-01 to 2026-07-04 is 185 days: 92 + 92 + 1.
    $chunks = [
        ['2026-01-01', '2026-04-02'],
        ['2026-04-03', '2026-07-03'],
        ['2026-07-04', '2026-07-04'],
    ];
    $fakes = [];

    foreach ($chunks as [$from, $to]) {
        $days = noUsage($from, $to);
        $days['2026-04-03'] = $from === '2026-04-03' ? [1, '0.005000000'] : ($days['2026-04-03'] ?? null);
        $days['2026-07-04'] = $from === '2026-07-04' ? [1, '0.007000000'] : ($days['2026-07-04'] ?? null);
        $fakes[USAGE_BASE."/usage?start_date={$from}&end_date={$to}"] = Http::response(usageBody($from, $to, array_filter($days)));
    }

    Http::fake($fakes);

    $days = compareUsage('2026-01-01', '2026-07-04');

    expect($days)->toHaveCount(185)
        ->and($days[0]->date)->toBe('2026-01-01')
        ->and($days[184]->date)->toBe('2026-07-04')
        ->and(array_filter($days, fn (DayComparison $day) => ! $day->matches))->toBe([])
        ->and($days[92]->date)->toBe('2026-04-03')
        ->and($days[92]->theirGenerations)->toBe(1)
        ->and($days[184]->theirCost->nanos())->toBe(7_000_000);

    Http::assertSentCount(3);
});

test('a day missing from the answer is an error, never a zero', function () {
    fakeUsage('2026-11-01', '2026-11-02', ['2026-11-01' => [0, '0.000000000']]);

    compareUsage('2026-11-01', '2026-11-02');
})->throws(UnexpectedValueException::class, 'no entry for 2026-11-02');

test('a date outside the range is an error', function () {
    fakeUsage('2026-11-01', '2026-11-01', ['2026-11-01' => [0, '0.000000000'], '2026-11-03' => [0, '0.000000000']]);

    compareUsage('2026-11-01', '2026-11-01');
})->throws(UnexpectedValueException::class, '2026-11-03, outside');

test('a date that comes back twice is an error', function () {
    Http::fake([USAGE_BASE.'/usage*' => Http::response([
        ...usageBody('2026-11-01', '2026-11-01', ['2026-11-01' => [0, '0.000000000']]),
        'data' => [
            ...usageBody('2026-11-01', '2026-11-01', ['2026-11-01' => [0, '0.000000000']])['data'],
            ...usageBody('2026-11-01', '2026-11-01', ['2026-11-01' => [1, '0.005000000']])['data'],
        ],
    ])]);

    compareUsage('2026-11-01', '2026-11-01');
})->throws(UnexpectedValueException::class, '2026-11-01 twice');

test('an entry with no date is an error', function () {
    $body = usageBody('2026-11-01', '2026-11-01', ['2026-11-01' => [0, '0.000000000']]);
    $body['data'][0]['date'] = null;
    Http::fake([USAGE_BASE.'/usage*' => Http::response($body)]);

    compareUsage('2026-11-01', '2026-11-01');
})->throws(UnexpectedValueException::class, 'no date');

test('a cost that is not an exact amount is an error', function () {
    fakeUsage('2026-11-01', '2026-11-01', ['2026-11-01' => [0, '0.1e-3']]);

    compareUsage('2026-11-01', '2026-11-01');
})->throws(UnexpectedValueException::class, 'not an exact amount');

test('a failed call or a bad answer is an error of the prop, logged with its code and no key', function (Closure $fake, string $error, ?string $code) {
    $fake();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event;
    });

    expect(app(UsageComparison::class)->forReport(ReportRange::of('2026-11-01', '2026-11-02')))->toBe(['error' => $error]);

    $lines = array_values(array_filter($logged, fn (MessageLogged $event) => str_contains($event->message, 'usage could not load')));
    expect($lines)->toHaveCount(1)
        ->and($lines[0]->level)->toBe('warning')
        ->and(json_encode($lines[0]->context))->not->toContain(USAGE_KEY);

    if ($code !== null) {
        expect($lines[0]->context['code'])->toBe($code);
    }
})->with([
    'a final error' => [
        fn () => Http::fake([USAGE_BASE.'/usage*' => Http::response(pixelforgeFixture('error-date-range-too-long'), 400)]),
        "Pixelforge's usage could not load.",
        'date_range_too_long',
    ],
    'an invalid key' => [
        fn () => Http::fake([USAGE_BASE.'/usage*' => Http::response(pixelforgeFixture('error-invalid-api-key'), 401)]),
        "Pixelforge's usage could not load.",
        'invalid_api_key',
    ],
    'a body the client cannot map' => [
        fn () => Http::fake([USAGE_BASE.'/usage*' => Http::response(['object' => 'usage'])]),
        "Pixelforge's usage could not load.",
        null,
    ],
    'a missing day' => [
        fn () => fakeUsage('2026-11-01', '2026-11-02', ['2026-11-01' => [0, '0.000000000']]),
        "Pixelforge's usage could not load.",
        null,
    ],
    'a rate limit' => [
        fn () => Http::fake([USAGE_BASE.'/usage*' => Http::response(pixelforgeFixture('error-rate-limit-exceeded'), 429, ['Retry-After' => '12'])]),
        'Pixelforge is busy, try again.',
        'rate_limit_exceeded',
    ],
    'an overload' => [
        fn () => Http::fake([USAGE_BASE.'/usage*' => Http::response(pixelforgeFixture('error-overloaded'), 503)]),
        'Pixelforge is busy, try again.',
        'overloaded',
    ],
]);

test('a missing Pixelforge config is an error of the prop, logged at error level with its reason', function () {
    config(['services.pixelforge.api_key' => '']);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event;
    });

    expect(app(UsageComparison::class)->forReport(ReportRange::of('2026-11-01', '2026-11-02')))->toBe(['error' => UsageComparison::FAILED]);

    $lines = array_values(array_filter($logged, fn (MessageLogged $event) => str_contains($event->message, 'usage could not load')));
    expect($lines)->toHaveCount(1)
        ->and($lines[0]->level)->toBe('error')
        ->and($lines[0]->context['reason'])->toContain('PIXELFORGE_API_KEY is not set');
    Http::assertNothingSent();
});

test('the report defers the comparison and renders it on the deferred load', function () {
    Charge::factory()->onDay('2026-11-30')->amounts(169_080_000, 200_000_000)->create();
    Charge::factory()->onDay('2026-12-01')->amounts(5_000_000, 6_000_000)->create();
    $days = noUsage('2026-11-30', '2026-12-01');
    $days['2026-11-30'] = [1, '0.169080000'];
    $days['2026-12-01'] = [2, '0.005000000'];
    fakeUsage('2026-11-30', '2026-12-01', $days);

    $this->actingAs(usageAdmin())
        ->get(route('admin.report', ['from' => '2026-11-30', 'to' => '2026-12-01']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/Report')
            ->has('days', 2)
            ->missing('usageComparison')
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->has('usageComparison.days', 2)
                ->where('usageComparison.days.0', [
                    'date' => '2026-11-30',
                    'matches' => true,
                    'ours' => ['generations' => 1, 'cost' => '$0.169080000'],
                    'theirs' => ['generations' => 1, 'cost' => '$0.169080000'],
                    'diff' => ['generations' => 0, 'cost' => '$0.000000000'],
                ])
                ->where('usageComparison.days.1.matches', false)
                ->where('usageComparison.days.1.diff', ['generations' => -1, 'cost' => '$0.000000000'])));

    Http::assertSent(fn (Request $request) => $request->url() === USAGE_BASE.'/usage?start_date=2026-11-30&end_date=2026-12-01');
});

test('a failed call shows its error in the prop and the rest of the report as usual', function () {
    Http::fake([USAGE_BASE.'/usage*' => Http::response(pixelforgeFixture('error-rate-limit-exceeded'), 429)]);

    $this->actingAs(usageAdmin())
        ->get(route('admin.report'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('days', 30)
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->where('usageComparison', ['error' => 'Pixelforge is busy, try again.'])));
});

test('on the fake driver every day of the default range matches after a few generations succeed', function () {
    config([
        'services.pixelforge.driver' => 'fake',
        'services.pixelforge.webhook_secret' => 'whsec_usage_comparison_test',
        'services.pixelforge.fake.random_failures' => false,
        'services.pixelforge.fake.webhooks' => true,
    ]);
    Queue::fake();
    $user = User::factory()->withCredits()->create();

    foreach (['2026-11-20 10:00:00', '2026-11-20 23:59:58', '2026-11-28 09:00:00'] as $at) {
        $this->travelTo(CarbonImmutable::parse($at, 'UTC'));
        $this->actingAs($user)->post(route('generations.store'), [
            'prompt' => 'A lighthouse',
            'size' => '1024x1024',
            'quality' => 'low',
        ])->assertRedirect(route('history'));
        FakeQueue::runUntilEmpty();
    }

    $this->travelTo(CarbonImmutable::parse('2026-12-01 15:00:00', 'UTC'));

    expect(Charge::query()->count())->toBe(3);

    $this->actingAs(usageAdmin())
        ->get(route('admin.report'))
        ->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->has('usageComparison.days', 30)
                ->where('usageComparison.days', fn (Collection $days) => $days->every(fn (array $day) => $day['matches'] === true)
                    && $days->sum(fn (array $day) => $day['theirs']['generations']) === 3
                    && $days->firstWhere('date', '2026-11-21')['ours']['generations'] === 1)));
});
