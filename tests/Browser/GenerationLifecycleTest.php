<?php

use App\Enums\GenerationStatus;
use App\Models\Charge;
use App\Models\FakeGeneration;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Pixelforge\FailureMessage;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\TestCase;

/*
 * Register, Generate, submit, then History, on the fake driver (ADR 0009). The test is the worker
 * and moves the clock past each delay of the fake (ADR 0017); the poll of the page (ADR 0010)
 * shows each status.
 */

/**
 * Register a new user, buy a pack, submit the prompt on Generate, and land on History. A new
 * account has no credits: the submit holds its estimate max (ADR 0011).
 */
function submitFromNewAccount(string $prompt): PendingAwaitablePage
{
    $page = visit(route('register'));

    $page->fill('name', 'Ada Lovelace')
        ->fill('email', 'ada@example.com')
        ->fill('password', 'correct-horse-battery-staple')
        ->fill('password_confirmation', 'correct-horse-battery-staple')
        ->press('@register-user-button')
        ->assertPathIs('/generate')
        ->click('@buy-credits-button')
        ->click('@buy-pack-usd_10')
        ->assertSeeIn('[data-slot=balance]', '$10.00')
        ->fill('prompt', $prompt)
        ->press('@generate-button')
        ->assertPathIs('/history')
        ->assertSeeIn('[role=status]', 'Waiting');

    return $page;
}

/**
 * Work the submit, then each move of the fake: to processing at most 3 s after the create, to the
 * end at most 30 s after that (33 s after the create). History shows each status in turn.
 * $beforeEnd runs while the row is processing.
 */
function runFakeLifecycle(TestCase $test, PendingAwaitablePage $page, string $end, ?Closure $beforeEnd = null): void
{
    workQueueAt($test, now());
    $page->assertSeeIn('[role=status]', 'Queued');

    $createdAt = FakeGeneration::query()->sole()->created_at;

    workQueueAt($test, $createdAt->addSeconds(3));
    $page->assertSeeIn('[role=status]', 'Processing');

    if ($beforeEnd !== null) {
        $beforeEnd();
    }

    workQueueAt($test, $createdAt->addSeconds(3 + 30));
    $page->assertSeeIn('[role=status]', $end);
}

/** A JS expression: the text of the amount after the "Charged" label, or null when there is none. */
function chargedAmountScript(): string
{
    return "[...document.querySelectorAll('dt')].find((dt) => dt.textContent.trim() === 'Charged')?.nextElementSibling?.textContent.trim() ?? null";
}

beforeEach(function () {
    // Now, not a fixed date: the browser keeps its real clock, and a session cookie set at a past
    // time would expire at once.
    $this->freezeSecond();
});

test('a plain prompt shows queued, processing, then succeeded with the image and the charge', function () {
    // The session outlives the jump of a day below, so History can load again after it.
    config(['session.lifetime' => 2 * 24 * 60]);

    $page = submitFromNewAccount('A lighthouse on a cliff at dawn, oil painting');

    runFakeLifecycle($this, $page, 'Succeeded');

    $generation = Generation::query()->sole();
    $charge = Charge::query()->where('generation_id', $generation->id)->sole();

    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->image_url)->toStartWith(route('fake-pixelforge.image', $generation->pixelforge_id).'?expires=');

    // The image of the fake at the size of the generation, through its signed URL, and loaded.
    $page->assertScript("document.querySelector('li img')?.getAttribute('src') ?? null", $generation->image_url)
        ->assertScript("document.querySelector('li img').complete && document.querySelector('li img').naturalWidth + 'x' + document.querySelector('li img').naturalHeight", $generation->size->value)
        ->assertScript(chargedAmountScript(), $charge->user_charge->format())
        ->assertNoJavaScriptErrors();

    // A day later the signed URL answers 403, and History shows the image as expired.
    $this->travel(25)->hours();

    $page->assertScript("fetch(document.querySelector('li img').src, { cache: 'no-store' }).then((response) => response.status)", 403)
        ->navigate(route('history'))
        ->assertSee('Image expired')
        ->assertScript("document.querySelector('li img')", null)
        ->assertNoJavaScriptErrors();
});

test('a [fail] prompt shows failed and no charge', function () {
    $page = submitFromNewAccount('[fail] A lighthouse on a cliff at dawn');

    // A screen reader announces a change to a region already on the page, not a new one: the poll
    // that fails the row must change the text of the region it had while processing.
    runFakeLifecycle($this, $page, 'Failed', function () use ($page) {
        $page->script("window.statusRegion = document.querySelector('li [role=status]')");
    });

    $page->assertScript('window.statusRegion.isConnected', true)
        ->assertScript("document.querySelector('li [role=status]') === window.statusRegion", true)
        ->assertScript("window.statusRegion.textContent.includes('Failed')", true)
        ->assertScript('window.statusRegion.textContent.includes('.json_encode(FailureMessage::GENERATION_FAILED).')', true)
        ->assertScript('window.statusRegion.textContent.includes('.json_encode(FailureMessage::NOTE).')', true);

    $generation = Generation::query()->sole();

    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and(Charge::query()->where('generation_id', $generation->id)->count())->toBe(0);

    $page->assertScript(chargedAmountScript(), null)
        ->assertNoJavaScriptErrors();
});

test('a [duplicate] prompt shows succeeded and one charge', function () {
    $page = submitFromNewAccount('[duplicate] A lighthouse on a cliff at dawn');

    runFakeLifecycle($this, $page, 'Succeeded');

    $generation = Generation::query()->sole();
    $charge = Charge::query()->where('generation_id', $generation->id)->sole();

    // The fake delivered each of its two events (processing, succeeded) twice.
    $events = WebhookEvent::query()->where('pixelforge_id', $generation->pixelforge_id)->pluck('event_id');

    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($events)->toHaveCount(2)
        ->and($events->unique())->toHaveCount(2);

    $page->assertScript(chargedAmountScript(), $charge->user_charge->format())
        ->assertNoJavaScriptErrors();
});
