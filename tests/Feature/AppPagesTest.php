<?php

use App\Models\User;
use Illuminate\Support\Facades\Vite;
use Inertia\Testing\AssertableInertia as Assert;

$pages = [
    'generate' => ['generate', 'Generate'],
    'history' => ['history', 'History'],
];

test('guests are redirected to the login page', function (string $route) {
    $response = $this->get(route($route));

    $response->assertRedirect(route('login'));
})->with($pages);

test('authenticated users can visit the page', function (string $route, string $component) {
    $this->actingAs(User::factory()->create());

    $response = $this->get(route($route));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page->component($component));
})->with($pages);

test('the dashboard is gone', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/dashboard')->assertNotFound();
});

test('the welcome page is still served to signed in users', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Welcome'));
});

test('the passkey redirect config is the generate path', function () {
    expect(config('passkeys.redirect'))->toBe(route('generate', absolute: false));
});

test('the pages share no sidebar state', function () {
    $this->actingAs(User::factory()->create());

    $this->withUnencryptedCookie('sidebar_state', 'false')
        ->get(route('generate'))
        ->assertInertia(fn (Assert $page) => $page->missing('sidebarOpen'));
});

test('a page renders while the vite dev server runs', function () {
    $hot = tempnam(sys_get_temp_dir(), 'hot');
    file_put_contents($hot, 'http://localhost:5173');
    Vite::useHotFile($hot);
    $this->actingAs(User::factory()->create());

    try {
        $this->get(route('generate'))->assertOk();
    } finally {
        unlink($hot);
    }
});
