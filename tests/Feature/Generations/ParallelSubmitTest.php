<?php

use App\Credits\CreditLedger;
use App\Enums\CreditEntryType;
use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Models\CreditEntry;
use App\Models\Generation;
use App\Models\User;
use App\Money\Money;
use App\Pricing\CostEstimator;
use App\Pricing\PricingCatalog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * A real race on the row lock of the submit (ADR 0011), by the method of ADR 0023: forked
 * children, each on its own connection, wait at an advisory lock that the parent holds, then
 * submit at once. No RefreshDatabase (tests/Pest.php): the children see only committed data, so
 * the test commits it and truncates it afterwards.
 */

const RACE_PIXELFORGE_BASE = 'https://pixelforge.test/v1';

const RACE_CHILDREN = 10;

const RACE_AFFORDABLE = 3;

/** The key of the start gate; small, so pg_locks shows it in objid with classid 0. */
const RACE_GATE_KEY = 41_0011;

/** The exit codes of a child. */
const RACE_ACCEPTED = 0;

const RACE_ERROR = 1;

const RACE_REFUSED = 3;

beforeEach(function () {
    config([
        'services.pixelforge.driver' => 'http',
        'services.pixelforge.base_url' => RACE_PIXELFORGE_BASE,
        'services.pixelforge.api_key' => 'pf_test_5b8e2d1c7a9f3e4b',
        'database.connections.race_gate' => config('database.connections.'.config('database.default')),
    ]);

    // The children inherit the fakes: no child calls Pixelforge or a queue.
    Queue::fake();
    Http::fake([RACE_PIXELFORGE_BASE.'/pricing' => Http::response(pixelforgeFixture('pricing'))]);

    Artisan::call('migrate', ['--force' => true]);
    raceTruncate();
});

afterEach(function () {
    DB::purge('race_gate');
    raceTruncate();
});

/** Each committed row of the test: the users and, by cascade, their generations and entries. */
function raceTruncate(): void
{
    DB::statement('truncate table users restart identity cascade');
}

/** @return array<string, mixed> */
function raceInput(): array
{
    return [
        'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
        'size' => '1536x1024',
        'quality' => 'high',
        'reference_images' => ['https://example.com/style.png'],
    ];
}

function raceMax(): Money
{
    return app(CostEstimator::class)->estimate(
        app(PricingCatalog::class)->current(),
        'A lighthouse on a cliff at dawn, oil painting',
        GenerationSize::Landscape,
        GenerationQuality::High,
        1,
    )->userMax;
}

/**
 * A child: wait at the gate on a connection of its own, submit, and end with the exit code of the
 * outcome. It ends by an exec, with no PHP shutdown: a destructor of an inherited connection would
 * send a Terminate on the socket that it shares with the parent, and end the gate early.
 */
function raceChild(TestCase $test, User $user): never
{
    $code = RACE_ERROR;

    try {
        DB::select('select pg_advisory_lock_shared(?)', [RACE_GATE_KEY]);

        $response = $test->actingAs($user)->post(route('generations.store'), raceInput());

        if ($response->isRedirect(route('history'))) {
            $code = RACE_ACCEPTED;
        } else {
            $response->assertSessionHasErrors(['credits' => 'Not enough credits.']);
            $code = RACE_REFUSED;
        }
    } catch (Throwable) {
        // RACE_ERROR, also for a failed assertion: the parent fails on the exit code.
    }

    pcntl_exec('/bin/sh', ['-c', 'exit '.$code]);
    posix_kill(posix_getpid(), SIGKILL);

    exit(RACE_ERROR);
}

/** Spin, with no sleep, until each child waits at the gate, or fail at the deadline. */
function raceAwaitChildren(int $children): void
{
    $deadline = hrtime(true) + 30_000_000_000;

    do {
        $waiting = (int) DB::connection('race_gate')->scalar(
            "select count(*) from pg_locks where locktype = 'advisory' and classid = 0 and objid = ? and objsubid = 1 and not granted
                and database = (select oid from pg_database where datname = current_database())",
            [RACE_GATE_KEY],
        );
    } while ($waiting < $children && hrtime(true) < $deadline);

    expect($waiting)->toBe($children, 'Not every child reached the start gate.');
}

test('10 parallel submits with credit for 3 make exactly 3 rows and 3 holds, and 7 refusals', function () {
    $max = raceMax()->nanos();
    $user = User::factory()->create();
    // One nanodollar short of a fourth submit.
    app(CreditLedger::class)->postPurchase($user, Money::ofNanos($max * (RACE_AFFORDABLE + 1) - 1), (string) Str::uuid());

    // The children open their own connections; only the gate is open at the fork.
    DB::disconnect();
    DB::connection('race_gate')->select('select pg_advisory_lock(?)', [RACE_GATE_KEY]);

    $pids = [];

    for ($i = 0; $i < RACE_CHILDREN; $i++) {
        $pid = pcntl_fork();

        expect($pid)->not->toBe(-1, 'The fork failed.');

        if ($pid === 0) {
            raceChild($this, $user);
        }

        $pids[] = $pid;
    }

    raceAwaitChildren(RACE_CHILDREN);
    DB::connection('race_gate')->select('select pg_advisory_unlock(?)', [RACE_GATE_KEY]);

    $codes = [];

    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
        $codes[] = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
    }

    sort($codes);

    expect($codes)->toBe([
        ...array_fill(0, RACE_AFFORDABLE, RACE_ACCEPTED),
        ...array_fill(0, RACE_CHILDREN - RACE_AFFORDABLE, RACE_REFUSED),
    ])
        ->and(Generation::query()->count())->toBe(RACE_AFFORDABLE)
        ->and(CreditEntry::query()->where('type', CreditEntryType::Hold)->count())->toBe(RACE_AFFORDABLE)
        ->and((int) CreditEntry::query()->where('type', CreditEntryType::Hold)->sum('amount'))->toBe(-$max * RACE_AFFORDABLE)
        ->and(app(CreditLedger::class)->balance($user)->nanos())->toBe($max - 1);
});
