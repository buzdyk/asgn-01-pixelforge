<?php

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;

test('a guest on /admin is redirected to the login page', function () {
    $this->get(route('admin.index'))->assertRedirect(route('login'));
});

test('a non-admin on /admin gets 403', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('admin.index'))
        ->assertForbidden();
});

test('an admin on /admin gets the stub page', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->get(route('admin.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/Index'));
});

test('the admin gate follows is_admin', function () {
    expect(Gate::forUser(User::factory()->admin()->create())->allows('admin'))->toBeTrue()
        ->and(Gate::forUser(User::factory()->create())->allows('admin'))->toBeFalse();
});

test('a new user is not an admin', function () {
    $user = User::factory()->create();

    expect($user->is_admin)->toBeFalse()
        ->and($user->fresh()?->is_admin)->toBeFalse();
});

test('the shared auth.user.is_admin is true for an admin', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->get(route('generate'))
        ->assertInertia(fn (Assert $page) => $page->where('auth.user.is_admin', true));
});

test('the shared auth.user.is_admin is false for a non-admin', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('generate'))
        ->assertInertia(fn (Assert $page) => $page->where('auth.user.is_admin', false));
});
