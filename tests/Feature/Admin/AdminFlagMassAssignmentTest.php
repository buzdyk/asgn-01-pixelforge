<?php

use App\Models\User;
use Laravel\Fortify\Features;

test('registration with is_admin in the request makes a non-admin', function () {
    $this->skipUnlessFortifyHas(Features::registration());

    $this->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'is_admin' => true,
    ]);

    $this->assertAuthenticated();
    expect(User::query()->where('email', 'test@example.com')->sole()->is_admin)->toBeFalse();
});

test('a profile update with is_admin in the request keeps the user a non-admin', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'is_admin' => true,
        ])
        ->assertSessionHasNoErrors();

    expect($user->fresh()?->is_admin)->toBeFalse()
        ->and($user->fresh()?->name)->toBe('Test User');
});
