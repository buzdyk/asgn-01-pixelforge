<?php

use App\Actions\Account\AnonymizeUser;
use App\Http\Controllers\Admin\ReportUserController;
use App\Models\Charge;
use App\Models\Generation;
use App\Models\User;
use App\Reports\UsageComparison;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 15:00:00', 'UTC'));
});

function reportAdmin(): User
{
    return User::factory()->admin()->create();
}

/** The zero amount of each column, as the report sends it. */
const ZERO = '$0.000000000';

test('a guest on the report is redirected to the login page', function () {
    $this->get(route('admin.report'))->assertRedirect(route('login'));
    $this->get(route('admin.report.user', User::factory()->create()))->assertRedirect(route('login'));
});

test('a non-admin on the report gets 403', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('admin.report'))->assertForbidden();
    $this->actingAs($user)->get(route('admin.report.user', $user))->assertForbidden();
});

test('with no from and no to the report shows the 30 days up to today', function () {
    $this->actingAs(reportAdmin())
        ->get(route('admin.report'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/Report')
            ->where('range', ['from' => '2026-11-02', 'to' => '2026-12-01'])
            ->has('days', 30)
            ->where('days.0.date', '2026-11-02')
            ->where('days.29.date', '2026-12-01'));
});

test('only from: to is today', function () {
    $this->actingAs(reportAdmin())
        ->get(route('admin.report', ['from' => '2026-11-25']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('range', ['from' => '2026-11-25', 'to' => '2026-12-01'])
            ->has('days', 7));
});

test('only to: from is 29 days before today', function () {
    $this->actingAs(reportAdmin())
        ->get(route('admin.report', ['to' => '2026-11-10']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('range', ['from' => '2026-11-02', 'to' => '2026-11-10'])
            ->has('days', 9));
});

test('a bad range is a validation error next to the filter', function (array $query, string $field, string $message) {
    $this->actingAs(reportAdmin())
        ->get(route('admin.report', $query))
        ->assertRedirect(route('admin.report'))
        ->assertSessionHasErrors([$field => $message])
        ->assertSessionHasInput($query);
})->with([
    'from after to' => [['from' => '2026-11-10', 'to' => '2026-11-09'], 'from', 'The start date must be on or before the end date (2026-11-09).'],
    'a malformed from' => [['from' => '2026-11-1'], 'from', 'Enter a date as YYYY-MM-DD.'],
    'a date that does not exist' => [['to' => '2026-02-30'], 'to', 'Enter a date as YYYY-MM-DD.'],
    'more than 366 days' => [['from' => '2025-11-29', 'to' => '2026-11-30'], 'from', 'A range can have at most 366 days. This one has 367.'],
]);

test('a bad link loaded fresh lands on the report with its error in the props', function () {
    $this->actingAs(reportAdmin())
        ->followingRedirects()
        ->get(route('admin.report', ['from' => '2026-11-10', 'to' => '2026-11-09']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/Report')
            ->where('range', ['from' => '2026-11-02', 'to' => '2026-12-01'])
            ->where('errors.from', 'The start date must be on or before the end date (2026-11-09).'));
});

test('a bad range is a 422 for a JSON request', function () {
    $this->actingAs(reportAdmin())
        ->getJson(route('admin.report', ['from' => 'yesterday']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['from' => 'Enter a date as YYYY-MM-DD.']);
});

test('with no Pixelforge config the report and its validation work, and the deferred comparison shows its error', function () {
    // As in CI, where .env comes from .env.example: the fake driver throws with no secret.
    config(['services.pixelforge.driver' => 'fake', 'services.pixelforge.webhook_secret' => '']);

    $this->actingAs(reportAdmin())
        ->get(route('admin.report'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('days', 30)
            ->missing('usageComparison')
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->where('usageComparison', ['error' => UsageComparison::FAILED])));

    $this->actingAs(reportAdmin())
        ->get(route('admin.report', ['from' => '2026-11-1']))
        ->assertRedirect(route('admin.report'))
        ->assertSessionHasErrors(['from' => 'Enter a date as YYYY-MM-DD.']);
});

test('a range of 366 days is allowed', function () {
    $this->actingAs(reportAdmin())
        ->get(route('admin.report', ['from' => '2025-12-01', 'to' => '2026-12-01']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('days', 366));
});

test('a charge at 23:59:59 UTC counts on its day, one at 00:00:00 on the next, also when created the day before', function () {
    Charge::factory()->completedAt('2026-11-30 23:59:59')->create();
    $generation = Generation::factory()->succeeded()->create(['created_at' => CarbonImmutable::parse('2026-11-30 23:59:00', 'UTC')]);
    Charge::factory()->completedAt('2026-12-01 00:00:00')->create(['generation_id' => $generation->id]);

    $this->actingAs(reportAdmin())
        ->get(route('admin.report', ['from' => '2026-11-30', 'to' => '2026-12-01']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('days.0.date', '2026-11-30')
            ->where('days.0.generations', 1)
            ->where('days.1.date', '2026-12-01')
            ->where('days.1.generations', 1));
});

test('a day with no charges is a row of zeros', function () {
    $this->actingAs(reportAdmin())
        ->get(route('admin.report', ['from' => '2026-11-30', 'to' => '2026-11-30']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('days', [['date' => '2026-11-30', 'generations' => 0, 'charged' => ZERO, 'providerCost' => ZERO, 'profit' => ZERO]])
            ->where('users', [])
            ->where('totals', ['generations' => 0, 'charged' => ZERO, 'providerCost' => ZERO, 'profit' => ZERO]));
});

test('a failed, rejected or pending generation is in no table', function () {
    $user = User::factory()->create();
    Generation::factory()->failed()->for($user)->create();
    Generation::factory()->rejected()->for($user)->create();
    Generation::factory()->for($user)->create();

    $this->actingAs(reportAdmin())
        ->get(route('admin.report'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('users', [])
            ->where('totals.generations', 0));

    $this->actingAs(reportAdmin())
        ->get(route('admin.report.user', $user))
        ->assertInertia(fn (Assert $page) => $page
            ->has('charges.data', 0)
            ->where('totals.generations', 0));
});

test('the users table and the totals, an anonymized user included', function () {
    [$a, $b] = User::factory()->count(2)->create()->all();
    Charge::factory()->ownedBy($a)->onDay('2026-11-20')->amounts(40_000_000, 50_000_000)->create();
    Charge::factory()->ownedBy($b)->onDay('2026-11-21')->amounts(80_000_000, 100_000_000)->create();
    Charge::factory()->ownedBy($b)->onDay('2026-11-22')->amounts(1, 2)->create();
    app(AnonymizeUser::class)->handle($b);

    $this->actingAs(reportAdmin())
        ->get(route('admin.report'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('users', [
                [
                    'id' => $b->id, 'name' => AnonymizeUser::NAME, 'email' => "deleted-{$b->id}@invalid", 'anonymized' => true,
                    'generations' => 2, 'charged' => '$0.100000002', 'providerCost' => '$0.080000001', 'profit' => '$0.020000001',
                ],
                [
                    'id' => $a->id, 'name' => $a->name, 'email' => $a->email, 'anonymized' => false,
                    'generations' => 1, 'charged' => '$0.050000000', 'providerCost' => '$0.040000000', 'profit' => '$0.010000000',
                ],
            ])
            ->where('totals', ['generations' => 3, 'charged' => '$0.150000002', 'providerCost' => '$0.120000001', 'profit' => '$0.030000001']));
});

test('the drill-down lists the charges of the user in the range, newest first, and its totals equal its row', function () {
    $user = User::factory()->create();
    $old = Charge::factory()->ownedBy($user)->completedAt('2026-11-20 08:00:00')->amounts(4, 5)->create();
    $new = Charge::factory()->ownedBy($user)->completedAt('2026-11-21 23:59:59')->amounts(8, 10)->create();
    Charge::factory()->ownedBy($user)->completedAt('2026-11-22 00:00:00')->create();
    Charge::factory()->onDay('2026-11-20')->amounts(1, 1)->create();
    $query = ['from' => '2026-11-20', 'to' => '2026-11-21'];
    $sums = ['generations' => 2, 'charged' => '$0.000000015', 'providerCost' => '$0.000000012', 'profit' => '$0.000000003'];

    $this->actingAs(reportAdmin())
        ->get(route('admin.report', $query))
        ->assertInertia(fn (Assert $page) => $page
            ->where('users.0.id', $user->id)
            ->whereAll(array_combine(array_map(fn (string $key) => "users.0.{$key}", array_keys($sums)), $sums)));

    $this->actingAs(reportAdmin())
        ->get(route('admin.report.user', [$user, ...$query]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/ReportUser')
            ->where('range', $query)
            ->where('user', ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'anonymized' => false])
            ->where('totals', $sums)
            ->has('charges.data', 2)
            ->where('charges.data.0', [
                'generationId' => $new->generation_id,
                'completedAt' => '2026-11-21T23:59:59Z',
                'prompt' => $new->generation->prompt,
                'size' => $new->generation->size->value,
                'quality' => $new->generation->quality->value,
                'charged' => '$0.000000010',
                'providerCost' => '$0.000000008',
                'profit' => '$0.000000002',
            ])
            ->where('charges.data.1.generationId', $old->generation_id)
            ->where('charges.meta.total', 2));
});

test('the drill-down is paginated and keeps the range in its links', function () {
    $user = User::factory()->create();
    Charge::factory()->ownedBy($user)->onDay('2026-11-20')->count(ReportUserController::PER_PAGE + 1)->create();
    $query = ['from' => '2026-11-20', 'to' => '2026-11-20'];

    $this->actingAs(reportAdmin())
        ->get(route('admin.report.user', [$user, ...$query, 'page' => 2]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('charges.data', 1)
            ->where('charges.meta.last_page', 2)
            ->where('charges.links.prev', route('admin.report.user', [$user, ...$query, 'page' => 1])));

    $this->actingAs(reportAdmin())
        ->get(route('admin.report.user', [$user, ...$query, 'page' => 9]))
        ->assertRedirect(route('admin.report.user', [$user, ...$query, 'page' => 2]));
});

test('a bad range on the drill-down lands on it with its error in the props', function () {
    $user = User::factory()->create();

    $this->actingAs(reportAdmin())
        ->followingRedirects()
        ->get(route('admin.report.user', [$user, 'from' => '2026-11-10', 'to' => '2026-11-09']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/ReportUser')
            ->where('range', ['from' => '2026-11-02', 'to' => '2026-12-01'])
            ->where('errors.from', 'The start date must be on or before the end date (2026-11-09).'));
});

test('the drill-down of a user with no charges in the range is empty', function () {
    $user = User::factory()->create();
    Charge::factory()->ownedBy($user)->onDay('2026-10-01')->create();

    $this->actingAs(reportAdmin())
        ->get(route('admin.report.user', $user))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('charges.data', 0)
            ->where('totals', ['generations' => 0, 'charged' => ZERO, 'providerCost' => ZERO, 'profit' => ZERO]));
});

test('the props hold no number for money', function () {
    Charge::factory()->onDay('2026-11-20')->create();

    $this->actingAs(reportAdmin())
        ->get(route('admin.report'))
        ->assertInertia(fn (Assert $page) => $page
            ->whereType('days.0.charged', 'string')
            ->whereType('users.0.providerCost', 'string')
            ->whereType('totals.profit', 'string'));
});
