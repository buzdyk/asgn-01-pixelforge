<?php

use App\Models\User;

test('db:seed creates admin@example.com as an admin', function () {
    $this->seed();

    expect(User::query()->where('email', 'admin@example.com')->sole()->is_admin)->toBeTrue()
        ->and(User::query()->where('email', 'test@example.com')->sole()->is_admin)->toBeFalse();
});
