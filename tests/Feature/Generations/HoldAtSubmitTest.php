<?php

use App\Credits\CreditLedger;
use App\Enums\CreditEntryType;
use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\Charge;
use App\Models\CreditEntry;
use App\Models\Generation;
use App\Models\User;
use App\Money\Money;
use App\Pixelforge\Data\Generation as Snapshot;
use App\Pixelforge\GenerationSync;
use App\Pricing\CostEstimator;
use App\Pricing\PricingCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * The hold at submit and its release at the terminal status (ADR 0011, ASGN-41): one test for
 * each row of the contract table, except the parallel submits (ParallelSubmitTest).
 */

const HOLD_PIXELFORGE_BASE = 'https://pixelforge.test/v1';

/** The user charge of the generation-succeeded fixture: 305,510,000 provider nanos * 5 / 4. */
const HOLD_FIXTURE_CHARGE = 381_887_500;

beforeEach(function () {
    config([
        'services.pixelforge.driver' => 'http',
        'services.pixelforge.base_url' => HOLD_PIXELFORGE_BASE,
        'services.pixelforge.api_key' => 'pf_test_5b8e2d1c7a9f3e4b',
    ]);

    $this->travelTo('2026-12-01 10:00:00');
    Queue::fake();
    Http::fake([HOLD_PIXELFORGE_BASE.'/pricing' => Http::response(pixelforgeFixture('pricing'))]);
});

/**
 * The fields of a submit.
 *
 * @return array<string, mixed>
 */
function holdInput(): array
{
    return [
        'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
        'size' => '1536x1024',
        'quality' => 'high',
        'reference_images' => ['https://example.com/style.png'],
    ];
}

/** The estimate_max that the submit of holdInput() holds. */
function holdMax(): Money
{
    return app(CostEstimator::class)->estimate(
        app(PricingCatalog::class)->current(),
        'A lighthouse on a cliff at dawn, oil painting',
        GenerationSize::Landscape,
        GenerationQuality::High,
        1,
    )->userMax;
}

/** A user with one purchase of the nanodollars, or none for zero. */
function holdUser(int $nanos): User
{
    $user = User::factory()->create();

    if ($nanos !== 0) {
        holdBuy($user, $nanos);
    }

    return $user;
}

function holdBuy(User $user, int $nanos): void
{
    app(CreditLedger::class)->postPurchase($user, Money::ofNanos($nanos), (string) Str::uuid());
}

function holdBalance(User $user): int
{
    return app(CreditLedger::class)->balance($user)->nanos();
}

/** A fixture snapshot of the row, found by its local_id. */
function holdSnapshot(string $fixture, Generation $generation): Snapshot
{
    $data = pixelforgeFixture($fixture);
    $data['metadata'] = ['local_id' => $generation->id];

    return Snapshot::fromArray($data);
}

/** @return list<array{string, int}> the type and the amount of each entry of the generation */
function holdEntries(Generation $generation): array
{
    return array_values(CreditEntry::query()
        ->where('generation_id', $generation->id)
        ->orderBy('id')
        ->get()
        ->map(fn (CreditEntry $entry): array => [$entry->type->value, $entry->amount->nanos()])
        ->all());
}

test('a submit that the balance covers saves a pending row and one hold of -estimate_max, and dispatches the job', function (int $extra) {
    $max = holdMax()->nanos();
    $user = holdUser($max + $extra);

    $this->actingAs($user)->post(route('generations.store'), holdInput())
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('history'));

    $generation = Generation::query()->sole();
    expect($generation->status)->toBe(GenerationStatus::Pending)
        ->and($generation->estimate_max->nanos())->toBe($max)
        ->and(holdEntries($generation))->toBe([['hold', -$max]])
        ->and(holdBalance($user))->toBe($extra);
    Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $generation->id);
})->with([
    'a balance of exactly the max' => [0],
    'a balance above the max' => [1],
]);

test('a submit below the max writes no row, no entry and no job, and gets the credits error', function (int $short) {
    $user = holdUser(holdMax()->nanos() - $short);

    $this->actingAs($user)
        ->from(route('generate'))
        ->post(route('generations.store'), holdInput())
        ->assertRedirect(route('generate'))
        ->assertSessionHasErrors(['credits' => 'Not enough credits.']);

    expect(Generation::query()->count())->toBe(0)
        ->and(CreditEntry::query()->where('type', '<>', CreditEntryType::Purchase)->count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'one nanodollar short' => [1],
    'no credits at all' => [fn () => holdMax()->nanos()],
]);

test('"Try again" below the max makes no copy and shows the refusal on the generation page', function () {
    $user = holdUser(holdMax()->nanos() - 1);
    $source = Generation::factory()->for($user)->failed()->create([
        'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
        'size' => GenerationSize::Landscape,
        'quality' => GenerationQuality::High,
        'reference_images' => ['https://example.com/style.png'],
    ]);

    $this->actingAs($user)
        ->from(route('generations.show', $source))
        ->post(route('generations.retry', $source))
        ->assertRedirect(route('generations.show', $source))
        ->assertSessionHasErrors(['credits' => 'Not enough credits.']);

    expect(Generation::query()->where('retry_of_id', $source->id)->exists())->toBeFalse()
        ->and(CreditEntry::query()->where('type', '<>', CreditEntryType::Purchase)->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('succeeded posts a release of the hold with the charges row and the charge entry', function () {
    $user = holdUser(1_000_000_000);
    $generation = Generation::factory()->for($user)->processing()->held()->create(['pixelforge_id' => null]);
    $max = $generation->estimate_max->nanos();

    app(GenerationSync::class)->apply(holdSnapshot('generation-succeeded', $generation));

    $charge = Charge::query()->sole();
    expect(holdEntries($generation))->toBe([['hold', -$max], ['charge', -HOLD_FIXTURE_CHARGE], ['release', $max]])
        ->and($charge->user_charge->nanos())->toBe(HOLD_FIXTURE_CHARGE)
        ->and(holdBalance($user))->toBe(1_000_000_000 - HOLD_FIXTURE_CHARGE);
});

test('a failed insert of the release rolls back the charge and the status', function () {
    $generation = Generation::factory()->processing()->held()->create(['pixelforge_id' => null]);
    DB::beforeExecuting(function (string $query, array $bindings) {
        if (str_starts_with($query, 'insert into "credit_entries"') && in_array('release', $bindings, true)) {
            throw new RuntimeException('The database went away.');
        }
    });

    expect(fn () => app(GenerationSync::class)->apply(holdSnapshot('generation-succeeded', $generation)))
        ->toThrow(RuntimeException::class);

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Processing)
        ->and(Charge::query()->count())->toBe(0)
        ->and(holdEntries($generation))->toBe([['hold', -$generation->estimate_max->nanos()]]);
});

test('failed and rejected post a release of the hold and no charge', function (string $outcome) {
    $user = holdUser(1_000_000_000);
    $state = $outcome === 'failed' ? 'processing' : 'pending';
    $generation = Generation::factory()->for($user)->{$state}()->held()->create(['pixelforge_id' => null]);
    $max = $generation->estimate_max->nanos();

    if ($outcome === 'failed') {
        app(GenerationSync::class)->apply(holdSnapshot('generation-failed', $generation));
    } else {
        app(GenerationSync::class)->reject($generation, 'The selected size is invalid.', 'validation_failed');
    }

    expect($generation->fresh()?->status->value)->toBe($outcome)
        ->and(holdEntries($generation))->toBe([['hold', -$max], ['release', $max]])
        ->and(Charge::query()->count())->toBe(0)
        ->and(holdBalance($user))->toBe(1_000_000_000);
})->with(['failed', 'rejected']);

test('a charge above its hold is posted in full, logged, and the balance below zero refuses the next submit until it covers the max', function () {
    $user = holdUser(200_000_000);
    $generation = Generation::factory()->for($user)->processing()->held()->create([
        'pixelforge_id' => null,
        'estimate_max' => Money::ofNanos(100_000_000),
    ]);
    $log = Log::spy();

    app(GenerationSync::class)->apply(holdSnapshot('generation-succeeded', $generation));

    expect(holdEntries($generation))->toBe([['hold', -100_000_000], ['charge', -HOLD_FIXTURE_CHARGE], ['release', 100_000_000]])
        ->and(holdBalance($user))->toBe(200_000_000 - HOLD_FIXTURE_CHARGE);
    $log->shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'above its hold')
        && $context === ['generation_id' => $generation->id, 'hold' => '$0.100000000', 'charge' => '$0.381887500']);

    // Below zero: the next submit is refused.
    $this->actingAs($user)->post(route('generations.store'), holdInput())
        ->assertSessionHasErrors(['credits' => 'Not enough credits.']);

    // Back above zero, one nanodollar short of the max: still refused.
    $max = holdMax()->nanos();
    holdBuy($user, -holdBalance($user) + $max - 1);
    $this->actingAs($user)->post(route('generations.store'), holdInput())
        ->assertSessionHasErrors(['credits' => 'Not enough credits.']);
    expect(Generation::query()->count())->toBe(1);

    // The max is covered: accepted.
    holdBuy($user, 1);
    $this->actingAs($user)->post(route('generations.store'), holdInput())
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('history'));
    expect(Generation::query()->count())->toBe(2)
        ->and(holdBalance($user))->toBe(0);
});

test('a duplicate succeeded event and a poll after the terminal status post no second release or charge', function () {
    $user = holdUser(1_000_000_000);
    $generation = Generation::factory()->for($user)->processing()->held()->create(['pixelforge_id' => null]);
    $sync = app(GenerationSync::class);

    $sync->apply(holdSnapshot('generation-succeeded', $generation));
    $sync->apply(holdSnapshot('generation-succeeded', $generation));
    $sync->apply(holdSnapshot('generation-failed', $generation));

    expect(CreditEntry::query()->where('type', CreditEntryType::Release)->count())->toBe(1)
        ->and(CreditEntry::query()->where('type', CreditEntryType::Charge)->count())->toBe(1)
        ->and(Charge::query()->count())->toBe(1)
        ->and(holdBalance($user))->toBe(1_000_000_000 - HOLD_FIXTURE_CHARGE);
});

test('a terminal row that has no hold gets no release', function (string $outcome) {
    $state = $outcome === 'rejected' ? 'pending' : 'processing';
    $generation = Generation::factory()->{$state}()->create(['pixelforge_id' => null]);
    $sync = app(GenerationSync::class);

    if ($outcome === 'rejected') {
        $sync->reject($generation, 'The selected size is invalid.');
    } else {
        $sync->apply(holdSnapshot("generation-{$outcome}", $generation));
    }

    expect($generation->fresh()?->status->value)->toBe($outcome)
        ->and(holdEntries($generation))->toBe($outcome === 'succeeded' ? [['charge', -HOLD_FIXTURE_CHARGE]] : []);
})->with(['succeeded', 'failed', 'rejected']);

test('the estimate says whether the balance covers its max', function (int $short, bool $affordable) {
    $user = holdUser(holdMax()->nanos() - $short);

    $this->actingAs($user)
        ->postJson(route('generations.estimate'), [
            'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_image_count' => 1,
        ])
        ->assertOk()
        ->assertJsonPath('affordable', $affordable)
        ->assertJsonPath('max_exact', holdMax()->formatFull());
})->with([
    'the balance is the max' => [0, true],
    'one nanodollar short' => [1, false],
]);

test('the Generate page has the available balance, with the holds subtracted', function () {
    $user = holdUser(1_000_000_000);
    Generation::factory()->for($user)->held()->create(['estimate_max' => Money::ofNanos(250_000_000)]);

    $this->actingAs($user)->get(route('generate'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Generate')->where('auth.balance', '$0.75'));
});

/** A failed internal_error row of the user whose copy holds holdMax(). */
function holdRetrySource(User $user): Generation
{
    return Generation::factory()->for($user)->failed()->create([
        'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
        'size' => GenerationSize::Landscape,
        'quality' => GenerationQuality::High,
        'reference_images' => ['https://example.com/style.png'],
    ]);
}

/**
 * The failure field of the source on History or on its detail page.
 *
 * @return array<string, mixed>
 */
function holdRetryFailure(TestCase $test, User $user, Generation $source, bool $detail): array
{
    $props = $test->actingAs($user)
        ->get($detail ? route('generations.show', $source) : route('history'))
        ->assertOk()
        ->viewData('page')['props'];

    $rows = $detail ? [$props['generation']] : $props['generations']['data'];
    $row = array_values(array_filter($rows, fn (array $row): bool => $row['id'] === $source->id))[0];

    return $row['failure'];
}

test('History and the detail page say before the click whether the balance, holds subtracted, covers the max of Try again', function (bool $detail, int $held, int $short, bool $affordable) {
    $user = holdUser(holdMax()->nanos() + $held - $short);

    if ($held !== 0) {
        Generation::factory()->for($user)->held()->create(['estimate_max' => Money::ofNanos($held)]);
    }

    $source = holdRetrySource($user);
    $failure = holdRetryFailure($this, $user, $source, $detail);

    expect($failure['retry_estimate']['max_exact'] ?? null)->toBe(holdMax()->formatFull())
        ->and($failure['retry_affordable'] ?? null)->toBe($affordable);
})->with([
    'History' => false,
    'detail page' => true,
])->with([
    'the balance is the max' => [0, 0, true],
    'one nanodollar short' => [0, 1, false],
    'the max after a hold' => [250_000_000, 0, true],
    'a hold leaves one nanodollar short' => [250_000_000, 1, false],
]);

test('a row that cannot retry has no retry_affordable', function () {
    $user = holdUser(0);
    $source = Generation::factory()->for($user)->failed()->create(['error_code' => 'generation_failed']);

    expect(holdRetryFailure($this, $user, $source, false))->toHaveKey('retry_estimate', null)->toHaveKey('retry_affordable', null);
});

test('a pack bought on the page turns Try again on: the purchase goes back to the page, which sends the flag again', function (bool $detail) {
    $user = holdUser(0);
    $source = holdRetrySource($user);
    $page = $detail ? route('generations.show', $source) : route('history');

    expect(holdRetryFailure($this, $user, $source, $detail)['retry_affordable'])->toBeFalse();

    $this->actingAs($user)->from($page)
        ->post(route('credits.purchase'), ['pack' => 'usd_5', 'idempotency_key' => (string) Str::uuid()])
        ->assertRedirect($page);

    expect(holdRetryFailure($this, $user, $source, $detail)['retry_affordable'])->toBeTrue();
})->with([
    'History' => false,
    'detail page' => true,
]);

test('History reads the balance once for the nav and all the rows that can retry, not once per row', function () {
    $user = holdUser(holdMax()->nanos());
    collect(range(1, 3))->each(fn () => holdRetrySource($user));
    $reads = 0;
    DB::listen(function ($query) use (&$reads): void {
        $reads += str_contains($query->sql, 'sum(amount)') ? 1 : 0;
    });

    $props = $this->actingAs($user)->get(route('history'))->assertOk()->viewData('page')['props'];

    expect($reads)->toBe(1)
        ->and($props['auth']['balance'])->toBe(holdMax()->format())
        ->and(array_map(fn (array $row) => $row['failure']['retry_affordable'], $props['generations']['data']))->toBe([true, true, true]);
});
