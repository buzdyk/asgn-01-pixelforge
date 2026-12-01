<?php

use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

test('the password reset feature is off', function () {
    expect(Features::enabled(Features::resetPasswords()))->toBeFalse();
});

test('no password reset route is registered', function (string $name) {
    expect(Route::has($name))->toBeFalse();
})->with(['password.request', 'password.email', 'password.reset', 'password.update']);

test('the password reset urls are gone', function (string $method, string $uri) {
    $status = $this->call($method, $uri)->status();

    expect($status)->toBeIn([404, 405]);
})->with([
    ['GET', '/forgot-password'],
    ['POST', '/forgot-password'],
    ['GET', '/reset-password/some-token'],
    ['POST', '/reset-password'],
]);

test('the login page sends canResetPassword as false', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/Login')
            ->where('canResetPassword', false),
        );
});
