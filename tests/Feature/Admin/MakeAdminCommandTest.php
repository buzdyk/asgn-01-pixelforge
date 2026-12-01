<?php

use App\Actions\Account\AnonymizeUser;
use App\Models\User;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * app:admin with the given arguments, as $this->artisan() runs it, typed for its assertions.
 *
 * @param  array<string, mixed>  $parameters
 */
function appAdmin(TestCase $test, array $parameters): PendingCommand
{
    return new PendingCommand($test, app(), 'app:admin', $parameters);
}

test('app:admin makes an active user an admin', function () {
    $user = User::factory()->create(['email' => 'ops@example.com']);

    appAdmin($this, ['email' => 'ops@example.com'])
        ->expectsOutputToContain('ops@example.com is an admin.')
        ->assertExitCode(0);

    expect($user->fresh()?->is_admin)->toBeTrue();
});

test('app:admin finds the user whatever the case of the email', function () {
    $user = User::factory()->create(['email' => 'ops@example.com']);

    appAdmin($this, ['email' => 'Ops@Example.COM'])->assertExitCode(0);

    expect($user->fresh()?->is_admin)->toBeTrue();
});

test('app:admin on an admin keeps the admin and exits 0', function () {
    $user = User::factory()->admin()->create(['email' => 'ops@example.com']);

    appAdmin($this, ['email' => 'ops@example.com'])
        ->expectsOutputToContain('ops@example.com is an admin.')
        ->assertExitCode(0);

    expect($user->fresh()?->is_admin)->toBeTrue();
});

test('app:admin --revoke removes the admin', function () {
    $user = User::factory()->admin()->create(['email' => 'ops@example.com']);

    appAdmin($this, ['email' => 'ops@example.com', '--revoke' => true])
        ->expectsOutputToContain('ops@example.com is no longer an admin.')
        ->assertExitCode(0);

    expect($user->fresh()?->is_admin)->toBeFalse();
});

test('app:admin with an unknown email changes nothing and exits 1', function () {
    $user = User::factory()->create(['email' => 'ops@example.com']);

    appAdmin($this, ['email' => 'nobody@example.com'])
        ->expectsOutputToContain('No active user has the email nobody@example.com. Nothing changed.')
        ->assertExitCode(1);

    expect($user->fresh()?->is_admin)->toBeFalse()
        ->and(User::query()->where('is_admin', true)->exists())->toBeFalse();
});

test('app:admin on an anonymized user changes nothing and exits 1', function () {
    $user = User::factory()->create();
    app(AnonymizeUser::class)->handle($user);
    $email = (string) $user->fresh()?->email;

    appAdmin($this, ['email' => $email])
        ->expectsOutputToContain('Nothing changed.')
        ->assertExitCode(1);

    expect($user->fresh()?->is_admin)->toBeFalse();
});

test('app:admin works on production with no --force', function () {
    $this->app->detectEnvironment(fn () => 'production');
    $user = User::factory()->create(['email' => 'ops@example.com']);

    appAdmin($this, ['email' => 'ops@example.com'])->assertExitCode(0);

    expect(app()->isProduction())->toBeTrue()
        ->and($user->fresh()?->is_admin)->toBeTrue();
});
