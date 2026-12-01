<?php

use App\Models\Charge;
use App\Models\Generation;
use App\Models\User;
use App\Reports\ChargeReport;
use App\Reports\ReportLine;
use App\Reports\ReportRange;
use App\Reports\UserReportLine;
use Carbon\CarbonImmutable;

function reportRange(string $from, string $to): ReportRange
{
    return ReportRange::of($from, $to);
}

/**
 * @param  array<string, ReportLine>  $days
 * @return array<string, int>
 */
function generationsPerDay(array $days): array
{
    return array_map(fn (ReportLine $line): int => $line->generations, $days);
}

test('the default range is the 30 UTC days up to today', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 23:30:00', 'UTC'));

    expect(ReportRange::of(null, null)->toArray())->toBe(['from' => '2026-11-02', 'to' => '2026-12-01'])
        ->and(ReportRange::of(null, null)->days())->toBe(30);
});

test('a missing end of the range comes from the default', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 08:00:00', 'UTC'));

    expect(ReportRange::of('2026-11-20', null)->toArray())->toBe(['from' => '2026-11-20', 'to' => '2026-12-01'])
        ->and(ReportRange::of(null, '2026-11-30')->toArray())->toBe(['from' => '2026-11-02', 'to' => '2026-11-30']);
});

test('a charge at 23:59:59 UTC counts on its day, one at 00:00:00 on the next', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC'));

    Charge::factory()->completedAt('2026-11-10 23:59:59')->create();
    $generation = Generation::factory()->succeeded()->create(['created_at' => CarbonImmutable::parse('2026-11-10 23:58:00', 'UTC')]);
    Charge::factory()->completedAt('2026-11-11 00:00:00')->create(['generation_id' => $generation->id]);

    $days = app(ChargeReport::class)->days(reportRange('2026-11-10', '2026-11-11'));

    expect(generationsPerDay($days))->toBe(['2026-11-10' => 1, '2026-11-11' => 1]);
});

test('each day of the range is a row, oldest first, a day with no charge at zero', function () {
    Charge::factory()->onDay('2026-11-02')->amounts(4_000_000, 5_000_000)->create();

    $days = app(ChargeReport::class)->days(reportRange('2026-11-01', '2026-11-03'));

    expect(array_keys($days))->toBe(['2026-11-01', '2026-11-02', '2026-11-03'])
        ->and($days['2026-11-01']->toArray())->toBe([
            'generations' => 0,
            'charged' => '$0.000000000',
            'providerCost' => '$0.000000000',
            'profit' => '$0.000000000',
        ])
        ->and($days['2026-11-02']->toArray())->toBe([
            'generations' => 1,
            'charged' => '$0.005000000',
            'providerCost' => '$0.004000000',
            'profit' => '$0.001000000',
        ]);
});

test('charges outside the range are not counted', function () {
    Charge::factory()->completedAt('2026-10-31 23:59:59')->create();
    Charge::factory()->completedAt('2026-11-03 00:00:00')->create();

    $report = app(ChargeReport::class);
    $range = reportRange('2026-11-01', '2026-11-02');

    expect($report->totals($range)->generations)->toBe(0)
        ->and($report->users($range))->toBe([]);
});

test('a failed, rejected or pending generation is in no table', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-02 12:00:00', 'UTC'));
    Generation::factory()->failed()->create();
    Generation::factory()->rejected()->create();
    Generation::factory()->create();
    $charged = Charge::factory()->create();

    $report = app(ChargeReport::class);
    $range = reportRange('2026-11-02', '2026-11-02');

    expect($report->days($range)['2026-11-02']->generations)->toBe(1)
        ->and(array_map(fn (UserReportLine $line) => $line->id, $report->users($range)))->toBe([$charged->user_id])
        ->and($report->totals($range)->generations)->toBe(1);
});

test('the users are those with a charge in the range, by charged descending, then by id', function () {
    [$small, $tieA, $tieB, $outside] = User::factory()->count(4)->create()->all();
    Charge::factory()->ownedBy($small)->onDay('2026-11-01')->amounts(1, 2)->create();
    Charge::factory()->ownedBy($tieB)->onDay('2026-11-01')->amounts(4, 5)->create();
    Charge::factory()->ownedBy($tieA)->onDay('2026-11-02')->amounts(3, 5)->create();
    Charge::factory()->ownedBy($outside)->onDay('2026-11-05')->amounts(100, 125)->create();

    $users = app(ChargeReport::class)->users(reportRange('2026-11-01', '2026-11-02'));

    expect(array_map(fn (UserReportLine $line) => $line->id, $users))->toBe([$tieA->id, $tieB->id, $small->id])
        ->and($users[0]->toArray())->toBe([
            'id' => $tieA->id,
            'name' => $tieA->name,
            'email' => $tieA->email,
            'anonymized' => false,
            'generations' => 1,
            'charged' => '$0.000000005',
            'providerCost' => '$0.000000003',
            'profit' => '$0.000000002',
        ]);
});

test('an anonymized user is listed with its placeholder and its sums', function () {
    $user = User::factory()->create();
    Charge::factory()->ownedBy($user)->onDay('2026-11-01')->amounts(8, 10)->create();
    $user->forceFill(['name' => 'Deleted user', 'email' => "deleted-{$user->id}@invalid", 'anonymized_at' => now()])->save();

    $users = app(ChargeReport::class)->users(reportRange('2026-11-01', '2026-11-01'));

    expect($users)->toHaveCount(1)
        ->and($users[0]->toArray())->toMatchArray([
            'id' => $user->id,
            'name' => 'Deleted user',
            'email' => "deleted-{$user->id}@invalid",
            'anonymized' => true,
            'generations' => 1,
            'charged' => '$0.000000010',
        ]);
});

test('the totals equal the sum of the days and the sum of the users', function () {
    [$a, $b] = User::factory()->count(2)->create()->all();
    Charge::factory()->ownedBy($a)->onDay('2026-11-01')->amounts(40_000_001, 50_000_001)->create();
    Charge::factory()->ownedBy($a)->onDay('2026-11-03')->amounts(7, 9)->create();
    Charge::factory()->ownedBy($b)->onDay('2026-11-03')->amounts(123_456_789, 154_320_986)->create();

    $report = app(ChargeReport::class);
    $range = reportRange('2026-11-01', '2026-11-03');
    $sum = fn (array $lines) => array_reduce($lines, fn (ReportLine $total, ReportLine $line) => $total->add($line), ReportLine::empty());

    $totals = $report->totals($range);

    expect($totals->toArray())->toBe([
        'generations' => 3,
        'charged' => '$0.204320996',
        'providerCost' => '$0.163456797',
        'profit' => '$0.040864199',
    ])
        ->and($sum($report->days($range))->toArray())->toBe($totals->toArray())
        ->and($sum(array_map(fn (UserReportLine $line) => $line->line, $report->users($range)))->toArray())->toBe($totals->toArray())
        ->and($report->totals($range, $a)->toArray())->toBe($report->users($range)[1]->line->toArray());
});

test('a day sum above 2^53 nanodollars is the exact integer', function () {
    $big = 2 ** 53 + 1;
    Charge::factory()->onDay('2026-11-01')->amounts($big, $big + 2)->create();
    Charge::factory()->onDay('2026-11-01')->amounts($big, $big + 4)->create();

    $report = app(ChargeReport::class);
    $range = reportRange('2026-11-01', '2026-11-01');
    $day = $report->days($range)['2026-11-01'];

    expect($day->providerCost->nanos())->toBe(18_014_398_509_481_986)
        ->and($day->charged->nanos())->toBe(18_014_398_509_481_992)
        ->and($day->profit()->nanos())->toBe(6)
        ->and($day->charged->formatFull())->toBe('$18014398.509481992')
        ->and($report->users($range)[0]->line->charged->nanos())->toBe($big + 4)
        ->and($report->totals($range)->charged->nanos())->toBe(18_014_398_509_481_992);
});

test('the charges of a user are the ones in the range, newest completed_at first', function () {
    $user = User::factory()->create();
    $old = Charge::factory()->ownedBy($user)->completedAt('2026-11-01 08:00:00')->create();
    $new = Charge::factory()->ownedBy($user)->completedAt('2026-11-02 23:59:59')->create();
    Charge::factory()->ownedBy($user)->completedAt('2026-11-03 00:00:00')->create();
    Charge::factory()->onDay('2026-11-01')->create();

    $page = app(ChargeReport::class)->chargesOf($user, reportRange('2026-11-01', '2026-11-02'), 20);

    expect($page->total())->toBe(2)
        ->and(array_map(fn (Charge $charge) => $charge->id, $page->items()))->toBe([$new->id, $old->id]);
});
