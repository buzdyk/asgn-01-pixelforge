<?php

use Inertia\Testing\AssertableInertia as Assert;

// Laravel Cloud ends TLS at its edge and forwards plain http with X-Forwarded-Proto: https. The app
// trusts that header (ADR 0001), so the URLs it builds are https behind the edge.

test('the login page builds https asset URLs behind the proxy', function () {
    $response = $this->get('/login', ['X-Forwarded-Proto' => 'https'])
        ->assertOk()
        ->assertDontSee('http://', escape: false);
    $body = (string) $response->getContent();

    expect($body)->toMatch('#<script type="module" src="https://[^"]+/build/assets/app-[^"]+\.js"#');
    expect($body)->toMatch('#<link rel="stylesheet" href="https://[^"]+/build/assets/app-[^"]+\.css"#');
});

test('the login form posts to a path, so it keeps the https of the page', function () {
    // The page renders in the browser: the form action is the Wayfinder path of login.store, which
    // resolves against the https URL of the page.
    expect(route('login.store', absolute: false))->toBe('/login');

    $this->get('/login', ['X-Forwarded-Proto' => 'https'])
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('auth/Login')->url('/login'));
});

test('a redirect behind the proxy is https', function () {
    $location = $this->get('/generate', ['X-Forwarded-Proto' => 'https'])
        ->assertRedirect()
        ->headers->get('Location');

    expect($location)->toStartWith('https://')->toEndWith('/login');
});

test('without the header the URLs stay http', function () {
    $body = (string) $this->get('/login')->assertOk()->getContent();

    expect($body)->toMatch('#<script type="module" src="http://[^"]+/build/assets/app-[^"]+\.js"#');
});
