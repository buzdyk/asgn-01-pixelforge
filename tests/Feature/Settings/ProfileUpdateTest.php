<?php

use App\Actions\Account\AnonymizeUser;
use App\Enums\GenerationStatus;
use App\Models\Charge;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\Data\Generation as Snapshot;
use App\Pixelforge\GenerationSync;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('profile.edit'));

    $response->assertOk();
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $user->refresh();

    expect($user->name)->toBe('Test User');
    expect($user->email)->toBe('test@example.com');
    expect($user->email_verified_at)->toBeNull();
});

test('email is stored in lowercase so the user can still log in', function () {
    $user = User::factory()->create();

    $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => 'Test@Example.com',
        ])
        ->assertSessionHasNoErrors();

    expect($user->refresh()->email)->toBe('test@example.com');

    $this->post(route('logout'));

    $this->post(route('login.store'), [
        'email' => 'Test@Example.com',
        'password' => 'password',
    ]);

    $this->assertAuthenticatedAs($user);
});

test('email must be unique regardless of case', function () {
    User::factory()->create(['email' => 'taken@example.com']);

    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('profile.edit'))
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => 'Taken@Example.com',
        ]);

    $response
        ->assertSessionHasErrors('email')
        ->assertRedirect(route('profile.edit'));
});

test('email verification status is unchanged when the email address is unchanged', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

/**
 * The stored columns of each generation and charge, to compare the rows before and after a call.
 *
 * @return array{generations: array<int, array<string, mixed>>, charges: array<int, array<string, mixed>>}
 */
function historyRows(): array
{
    return [
        'generations' => Generation::query()->orderBy('id')->get()->map->getAttributes()->all(),
        'charges' => Charge::query()->orderBy('id')->get()->map->getAttributes()->all(),
    ];
}

/**
 * A user with one passkey, one row in sessions and one password reset token.
 */
function userWithSignIns(): User
{
    $user = User::factory()->withTwoFactor()->create(['remember_token' => 'remember-me']);

    $user->passkeys()->create([
        'name' => 'Laptop',
        'credential_id' => 'credential-'.$user->id,
        'credential' => ['public_key' => 'key'],
    ]);

    DB::table('sessions')->insert([
        'id' => 'session-'.$user->id,
        'user_id' => $user->id,
        'payload' => '',
        'last_activity' => now()->getTimestamp(),
    ]);

    DB::table('password_reset_tokens')->insert([
        'email' => $user->email,
        'token' => 'reset-token',
        'created_at' => now(),
    ]);

    return $user;
}

function expectAnonymized(User $user): void
{
    $row = User::query()->whereKey($user->id)->firstOrFail();

    expect($row->name)->toBe(AnonymizeUser::NAME)
        ->and($row->email)->toBe("deleted-{$user->id}@invalid")
        ->and($row->email_verified_at)->toBeNull()
        ->and($row->password)->not->toBe($user->password)
        ->and(Hash::check('password', $row->password))->toBeFalse()
        ->and($row->two_factor_secret)->toBeNull()
        ->and($row->two_factor_recovery_codes)->toBeNull()
        ->and($row->two_factor_confirmed_at)->toBeNull()
        ->and($row->remember_token)->toBeNull()
        ->and($row->anonymized_at?->toIso8601String())->toBe(now()->toIso8601String());

    expect($row->passkeys()->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $user->id)->count())->toBe(0)
        ->and(DB::table('password_reset_tokens')->where('email', $user->email)->count())->toBe(0);
}

test('a user with generations and charges deletes the account and the history stays', function () {
    $this->travelTo('2026-12-01 10:00:00');

    $user = userWithSignIns();
    Generation::factory()->failed()->for($user)->create();
    Charge::factory()->count(2)->create([
        'generation_id' => fn () => Generation::factory()->succeeded()->for($user),
    ]);
    $other = Charge::factory()->create();
    $before = historyRows();

    $response = $this
        ->actingAs($user)
        ->delete(route('profile.destroy'), [
            'password' => 'password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home'));

    $this->assertGuest();
    expectAnonymized($user);
    expect(historyRows())->toBe($before)
        ->and(Generation::query()->where('user_id', $user->id)->count())->toBe(3)
        ->and(Charge::query()->where('user_id', $user->id)->count())->toBe(2)
        ->and($other->user->fresh()?->anonymized_at)->toBeNull();

    $this->post(route('register.store'), [
        'name' => 'New User',
        'email' => $user->email,
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertSessionHasNoErrors();

    $this->assertAuthenticated();
    expect(User::query()->where('email', $user->email)->sole()->id)->not->toBe($user->id);
});

test('a user with no history deletes the account and the row stays, anonymized', function () {
    $this->travelTo('2026-12-01 10:00:00');

    $user = userWithSignIns();

    $this
        ->actingAs($user)
        ->delete(route('profile.destroy'), [
            'password' => 'password',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home'));

    $this->assertGuest();
    expectAnonymized($user);
});

test('correct password must be provided to delete account', function () {
    $user = userWithSignIns();
    $before = $user->fresh()?->getAttributes();

    $response = $this
        ->actingAs($user)
        ->from(route('profile.edit'))
        ->delete(route('profile.destroy'), [
            'password' => 'wrong-password',
        ]);

    $response
        ->assertSessionHasErrors('password')
        ->assertRedirect(route('profile.edit'));

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()?->getAttributes())->toBe($before)
        ->and($user->passkeys()->count())->toBe(1)
        ->and(DB::table('sessions')->where('user_id', $user->id)->count())->toBe(1)
        ->and(DB::table('password_reset_tokens')->where('email', $user->email)->count())->toBe(1);
});

test('a generation pending at delete settles later on the kept row', function () {
    $user = User::factory()->create();
    $generation = Generation::factory()->pending()->for($user)->create();

    $this
        ->actingAs($user)
        ->delete(route('profile.destroy'), [
            'password' => 'password',
        ])
        ->assertRedirect(route('home'));

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Pending);

    $data = pixelforgeFixture('generation-succeeded');
    $data['metadata'] = ['local_id' => $generation->id];
    app(GenerationSync::class)->apply(Snapshot::fromArray($data));

    expect($generation->fresh()?->status)->toBe(GenerationStatus::Succeeded)
        ->and(Charge::query()->where('generation_id', $generation->id)->sole()->user_id)->toBe($user->id);
});

test('the old email and password cannot log in after delete', function () {
    $user = User::factory()->create();

    $this
        ->actingAs($user)
        ->delete(route('profile.destroy'), [
            'password' => 'password',
        ]);

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertSessionHasErrors('email');
    $this->assertGuest();

    $this->post(route('login.store'), [
        'email' => "deleted-{$user->id}@invalid",
        'password' => 'password',
    ])->assertSessionHasErrors('email');
    $this->assertGuest();
});

test('a remember cookie of the user signs in before delete and not after', function () {
    $user = User::factory()->create(['remember_token' => 'remember-me']);
    $recaller = Auth::guard('web')->getRecallerName();
    $cookie = "{$user->id}|remember-me|{$user->password}";

    $this->withCookie($recaller, $cookie)->get(route('profile.edit'))->assertOk();
    $this->assertAuthenticatedAs($user);

    $this
        ->delete(route('profile.destroy'), [
            'password' => 'password',
        ])
        ->assertRedirect(route('home'));
    Auth::forgetGuards();

    $this->withCookie($recaller, $cookie)->get(route('profile.edit'))->assertRedirect(route('login'));
    $this->assertGuest();
});

test('email cannot be changed to an address of the reserved .invalid TLD', function (string $email) {
    $user = User::factory()->create();

    $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => $email,
        ])
        ->assertSessionHasErrors('email');

    expect($user->refresh()->email)->not->toBe(strtolower($email));
})->with(['deleted-1@invalid', 'DELETED-1@INVALID', 'someone@mail.invalid']);
