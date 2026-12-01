<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('a guest gets the landing page at /', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Welcome'));
});

test('a signed in user is sent from / to generate', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('home'))->assertRedirect(route('generate'));
});
