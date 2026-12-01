<?php

use App\Models\User;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Browser\HeldRequests;
use Tests\TestCase;

/*
 * The error handling of the Generate form (ASGN-25): each error stays on its field and row when a
 * row goes, focus moves to the first error, and the rows are locked while a submit is in flight.
 */

const BAD_URL_ERROR = 'Enter an http or https URL, or remove this row.';

/** Open Generate as a new user, with one reference image row for each URL. */
function generateWithRows(TestCase $test, string ...$urls): PendingAwaitablePage
{
    $test->actingAs(User::factory()->withCredits()->create());

    $page = visit(route('generate'));

    foreach ($urls as $index => $url) {
        $page->click('#reference-images-add')
            ->fill("#reference-image-{$index}", $url);
    }

    return $page;
}

/** A JS expression: the URL and the error text of each row, in order, as JSON. */
function rowsScript(): string
{
    return "JSON.stringify([...document.querySelectorAll('#reference-images li')].map((li) => [li.querySelector('input').value, li.querySelector('[id\$=\"-error\"]').textContent.trim()]))";
}

/** @param list<array{string, string}> $rows */
function rowsJson(array $rows): string
{
    return json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

beforeEach(function () {
    // Now, not a fixed date: the browser keeps its real clock (ADR 0017).
    $this->freezeSecond();
});

test('the prompt error stays when a row is removed', function () {
    $page = generateWithRows($this, 'https://example.com/one.png');

    $page->press('@generate-button')
        ->assertSeeIn('#prompt-error', 'Enter a prompt.');

    $page->click('[aria-label="Remove reference image 1"]')
        ->assertScript("document.querySelectorAll('#reference-images li').length", 0)
        ->assertSeeIn('#prompt-error', 'Enter a prompt.')
        ->assertNoJavaScriptErrors();
});

test('row 1 keeps its error when row 3 is removed', function () {
    $page = generateWithRows($this, 'not a url', 'https://example.com/two.png', 'also not a url');

    $page->fill('prompt', 'A lighthouse on a cliff at dawn')
        ->press('@generate-button')
        ->assertScript(rowsScript(), rowsJson([
            ['not a url', BAD_URL_ERROR],
            ['https://example.com/two.png', ''],
            ['also not a url', BAD_URL_ERROR],
        ]));

    $page->click('[aria-label="Remove reference image 3"]')
        ->assertScript(rowsScript(), rowsJson([
            ['not a url', BAD_URL_ERROR],
            ['https://example.com/two.png', ''],
        ]))
        ->assertNoJavaScriptErrors();
});

test('the error of row 3 moves to row 2 when row 1 is removed', function () {
    $page = generateWithRows($this, 'not a url', 'https://example.com/two.png', 'also not a url');

    $page->fill('prompt', 'A lighthouse on a cliff at dawn')
        ->press('@generate-button')
        ->assertSeeIn('#reference-image-2-error', BAD_URL_ERROR);

    $page->click('[aria-label="Remove reference image 1"]')
        ->assertScript(rowsScript(), rowsJson([
            ['https://example.com/two.png', ''],
            ['also not a url', BAD_URL_ERROR],
        ]))
        ->assertNoJavaScriptErrors();
});

test('a whitespace prompt moves focus to the prompt', function () {
    $page = generateWithRows($this);

    $page->fill('prompt', '   ')
        ->press('@generate-button')
        ->assertSeeIn('#prompt-error', 'Enter a prompt.')
        ->assertScript('document.activeElement?.id ?? null', 'prompt')
        ->assertNoJavaScriptErrors();
});

test('the row controls are disabled while a submit is in flight', function () {
    // An empty prompt: the submit fails, so the page stays on Generate after the release.
    $page = generateWithRows($this, 'https://example.com/one.png', 'https://example.com/two.png');

    $submit = HeldRequests::withHeader($page, 'X-Inertia', 'true');

    $page->press('@generate-button');
    $submit->assertHeld(1);

    $page->assertDisabled('[aria-label="Remove reference image 1"]')
        ->assertDisabled('[aria-label="Remove reference image 2"]')
        ->assertDisabled('#reference-images-add');

    $submit->release();

    $page->assertSeeIn('#prompt-error', 'Enter a prompt.')
        ->assertEnabled('[aria-label="Remove reference image 1"]')
        ->assertEnabled('[aria-label="Remove reference image 2"]')
        ->assertEnabled('#reference-images-add')
        ->assertNoJavaScriptErrors();
});
