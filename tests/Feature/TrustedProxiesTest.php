<?php

use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;

// Laravel Cloud ends TLS at its edge and forwards plain http with X-Forwarded-Proto: https. The app
// trusts that header (ADR 0001), so the URLs it builds are https behind the edge.

/**
 * The http URLs of a page body: in the HTML (http://) and in the Inertia page JSON, which
 * json_encode writes with escaped slashes (http:\/\/). scripts/prod-check greps the same pattern.
 *
 * @return list<string>
 */
function httpUrls(string $body): array
{
    preg_match_all('#http:(//|\\\\/\\\\/)[^"]*#', $body, $matches);

    return $matches[0];
}

test('the login page builds https asset URLs behind the proxy', function () {
    $response = $this->get('/login', ['X-Forwarded-Proto' => 'https'])
        ->assertOk();
    $body = (string) $response->getContent();

    expect(httpUrls($body))->toBe([]);

    expect($body)->toMatch('#<script type="module" src="https://[^"]+/build/assets/app-[^"]+\.js"#');
    expect($body)->toMatch('#<link rel="stylesheet" href="https://[^"]+/build/assets/app-[^"]+\.css"#');
});

test('login.store is a relative path, and /login renders the login page behind the proxy', function () {
    // resources/js/pages/auth/Login.test.ts pins the form action of the page: the Wayfinder path of
    // login.store, which the browser resolves against the https URL of the page.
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

test('an absolute URL in the page props is https behind the proxy', function () {
    Inertia::share('probe', fn () => url('/x'));

    $https = (string) $this->get('/login', ['X-Forwarded-Proto' => 'https'])->assertOk()->getContent();
    // A full http URI: the test client builds a relative one with url(), which still holds the
    // https root of the request before.
    $plainUri = preg_replace('#^https?://#', 'http://', config()->string('app.url')).'/login';
    $plain = (string) $this->get($plainUri)->assertOk()->getContent();

    // The page JSON escapes the slashes, so only the escaped form of the check sees the prop.
    $probe = preg_match('#"probe":"(http:[^"]*)"#', $plain, $match) ? $match[1] : null;
    expect($probe)->toStartWith('http:\\/\\/')->toEndWith('\\/x')
        ->and(httpUrls($plain))->toContain($probe)
        ->and(httpUrls($https))->toBe([])
        ->and($https)->toContain('"probe":"https:\\/\\/');
});
