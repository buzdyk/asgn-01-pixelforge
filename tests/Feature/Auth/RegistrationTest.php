<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::registration());
});

test('registration screen can be rendered', function () {
    $response = $this->get(route('register'));

    $response->assertOk();
});

test('new users can register', function () {
    $response = $this->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('generate', absolute: false));
});

test('a new user reaches the app with no verify prompt', function () {
    $this->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->get(route('generate'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Generate'));
});

test('an unverified user can visit the page', function (string $route) {
    $this->actingAs(User::factory()->unverified()->create());

    $this->get(route($route))->assertOk();
})->with(['generate', 'history', 'profile.edit', 'appearance.edit']);

test('an unverified user can change the password', function () {
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('security.edit'));

    expect(Hash::check('new-password', $user->refresh()->password))->toBeTrue();
});

test('the email verification prompt is gone', function () {
    $this->actingAs(User::factory()->unverified()->create());

    $this->get('/email/verify')->assertNotFound();
});

test('no email verification route is registered', function (string $name) {
    expect(Route::has($name))->toBeFalse();
})->with(['verification.notice', 'verification.verify', 'verification.send']);
