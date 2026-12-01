<?php

use App\Enums\Pricing\PriceSource;
use App\Http\Controllers\HistoryController;
use App\Models\Generation;
use App\Models\User;
use App\Pricing\CostEstimator;
use App\Pricing\PricingCatalog;
use Tests\Browser\HeldRequests;

/*
 * "Try again" from a row low in History: the server redirects to History, where the new pending
 * copy is the top row, so the page lands on the top and the user sees it (ui.md §4).
 */

beforeEach(function () {
    // Now, not a fixed date: the browser keeps its real clock (ADR 0017).
    $this->freezeSecond();
});

test('Try again on a row low in History lands on the top of History, on the new pending row', function () {
    $user = User::factory()->withCredits()->create();

    // The source is the oldest row of page 1, so the page must scroll to reach it. The other rows
    // are terminal and cannot retry, so the page does not poll and has one "Try again" button.
    $source = Generation::factory()->for($user)->failed()->create(['prompt' => 'The source, at the bottom', 'created_at' => now()->subHour()]);
    Generation::factory()->for($user)->rejected()->count(HistoryController::PER_PAGE - 1)->create(['created_at' => now()->subMinutes(30)]);

    // The cost of "Try again" at the current prices; current() also caches them as fresh.
    $cost = app(CostEstimator::class)->estimate(app(PricingCatalog::class)->current(), $source->prompt, $source->size, $source->quality, count($source->reference_images));

    $this->actingAs($user);

    $page = visit(route('history'));

    // The cost of "Try again" shows next to the button before the click, with its own label (ui.md §1).
    $page->assertSee('The source, at the bottom')
        ->assertSeeIn('[data-test=retry-estimate] dt', 'Try again, estimate')
        ->assertSeeIn('[data-test=retry-estimate] dd', "{$cost->userMin->format()} – {$cost->userMax->format()}")
        ->assertDontSee('Prices may be out of date.')
        ->script('window.scrollTo(0, document.body.scrollHeight)');

    $page->assertScript('window.scrollY > 0');

    $page->click('[data-test=retry-button]');

    // Each frame until the top row is the pending copy, then one more frame for the scroll reset;
    // returns scrollY.
    $page->assertScript(<<<'JS'
        function () {
            const topRow = () => document.querySelector('[role=status]')?.closest('li');
            const isCopy = (row) => row?.querySelector('[role=status]')?.textContent.trim() === 'Waiting'
                && row.textContent.includes('The source, at the bottom');

            return new Promise((resolve) => {
                const check = () => isCopy(topRow())
                    ? requestAnimationFrame(() => resolve(window.scrollY))
                    : requestAnimationFrame(check);
                check();
            });
        }
        JS, 0);

    $page->assertNoJavaScriptErrors();

    expect(Generation::query()->whereNotNull('retry_of_id')->count())->toBe(1);
});

test('the cost of Try again says that the prices may be out of date when no fetch has cached them', function () {
    $user = User::factory()->withCredits()->create();
    $source = Generation::factory()->for($user)->failed()->create(['prompt' => 'The source, with no cached prices']);
    // The cache holds no price list, so the page shows the cost at the bundled copy (ADR 0006).
    $cost = app(CostEstimator::class)->estimate(app(PricingCatalog::class)->cached(), $source->prompt, $source->size, $source->quality, count($source->reference_images));

    expect($cost->source)->toBe(PriceSource::Fallback);

    $this->actingAs($user);

    visit(route('history'))
        ->assertSeeIn('[data-test=retry-estimate] dd', "{$cost->userMin->format()} – {$cost->userMax->format()}")
        ->assertSeeIn('[data-test=retry-estimate-out-of-date]', 'Prices may be out of date.')
        // In the failure note of the row, next to its "Try again" button.
        ->assertScript("document.querySelector('[data-test=retry-estimate-out-of-date]')?.closest('li')?.querySelector('[data-test=retry-button]') !== null")
        ->assertNoJavaScriptErrors();
});

test('on a phone the cost of Try again keeps its range on one line, below the button', function () {
    $user = User::factory()->withCredits()->create();
    // The widest range: a large image at high quality.
    Generation::factory()->for($user)->failed()->create(['size' => '1536x1024', 'quality' => 'high']);

    $this->actingAs($user);

    // The column of amounts of the row leaves too little width for the label and the range side by side.
    visit(route('history'))
        ->resize(390, 844)
        ->assertVisible('[data-test=retry-estimate]')
        ->assertScript(<<<'JS'
            function () {
                // An inline box has one client rect for each line that it spans.
                const lines = (text) => {
                    const range = document.createRange();
                    range.selectNodeContents(text);

                    return range.getClientRects().length;
                };
                const button = document.querySelector('[data-test=retry-button]').getBoundingClientRect();
                const estimate = document.querySelector('[data-test=retry-estimate]');

                return JSON.stringify({
                    amount: estimate.querySelector('dd > span').getClientRects().length,
                    label: lines(estimate.querySelector('dt').firstChild),
                    belowButton: estimate.getBoundingClientRect().top >= button.bottom,
                });
            }
            JS, json_encode(['amount' => 1, 'label' => 1, 'belowButton' => true]))
        ->assertNoJavaScriptErrors();
});

test('the cost of Try again stays in place while the request runs', function () {
    $user = User::factory()->withCredits()->create();
    Generation::factory()->for($user)->failed()->create(['size' => '1536x1024', 'quality' => 'high']);

    $this->actingAs($user);

    $page = visit(route('history'));
    $page->resize(1280, 720);

    // The left edge of the amount and the width of the button; the idle ones stay in the window.
    // The web font swaps in after the load (font-display: swap) and widens the text, so the idle
    // read waits for it and for the frame that lays it out.
    $page->script(<<<'JS'
        async () => {
            window.edges = () => ({
                amountLeft: document.querySelector('[data-test=retry-estimate] dd > span').getBoundingClientRect().left,
                buttonWidth: document.querySelector('[data-test=retry-button]').getBoundingClientRect().width,
            });
            await document.fonts.ready;
            await new Promise((resolve) => requestAnimationFrame(resolve));
            window.idleEdges = window.edges();
        }
        JS);

    // The page sends no other Inertia request: the only row is terminal, so nothing polls.
    $retry = HeldRequests::withHeader($page, 'X-Inertia', 'true');

    $page->click('[data-test=retry-button]');
    $retry->assertHeld(1);

    // The amount does not move when the spinner shows.
    $page->assertAttribute('[data-test=retry-button]', 'aria-busy', 'true')
        ->assertScript(<<<'JS'
            function () {
                const busy = window.edges();

                return JSON.stringify({
                    moved: busy.amountLeft - window.idleEdges.amountLeft,
                    buttonGrew: busy.buttonWidth - window.idleEdges.buttonWidth,
                });
            }
            JS, json_encode(['moved' => 0, 'buttonGrew' => 0]));

    $retry->release();

    $page->assertNoJavaScriptErrors();
});

test('Try again with too few credits is off and says why before the click, and a pack bought from the note turns it on', function () {
    $user = User::factory()->create();
    $source = Generation::factory()->for($user)->failed()->create(['prompt' => 'The source, with no credits']);

    $this->actingAs($user);

    $page = visit(route('generations.show', $source));

    // The refusal of the submit after a click is a feature test (Feature/Generations/RetryGenerationTest).
    $page->assertSeeIn('[data-test=not-enough-credits][role=alert]', 'Not enough credits.')
        ->assertSeeIn('[data-test=available-balance]', '$0.00')
        ->assertDisabled('@retry-button');

    expect(Generation::query()->whereNotNull('retry_of_id')->count())->toBe(0);

    $page->click('@buy-credits-inline-button')
        ->click('@buy-pack-usd_5')
        ->assertSeeIn('[data-slot=balance]', '$5.00')
        ->assertMissing('[data-test=not-enough-credits]')
        ->assertEnabled('@retry-button');

    $page->click('@retry-button')
        ->assertPathIs('/history')
        ->assertNoJavaScriptErrors();

    expect(Generation::query()->where('retry_of_id', $source->id)->count())->toBe(1);
});
