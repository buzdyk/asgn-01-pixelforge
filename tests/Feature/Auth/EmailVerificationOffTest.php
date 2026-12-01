<?php

use App\Models\User;
use Illuminate\Support\Facades\Route;

test('an unverified user can visit the page', function (string $route) {
    $this->actingAs(User::factory()->unverified()->create());

    $this->get(route($route))->assertOk();
})->with(['generate', 'history', 'profile.edit', 'appearance.edit']);

test('the email verification prompt is gone', function () {
    $this->actingAs(User::factory()->unverified()->create());

    $this->get('/email/verify')->assertNotFound();
});

test('no email verification route is registered', function (string $name) {
    expect(Route::has($name))->toBeFalse();
})->with(['verification.notice', 'verification.verify', 'verification.send']);
