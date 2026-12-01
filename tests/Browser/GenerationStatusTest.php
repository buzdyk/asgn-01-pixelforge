<?php

use App\Models\Generation;

/*
 * What the History row and the detail page show of a status. The props are pinned by the feature
 * tests; these fail when a page does not pass a prop to its component.
 */

/**
 * A JS expression: how many status regions hold the reason, and how many of them also hold the
 * badge's "Failed". The one region that holds the reason must be the badge's region.
 */
function reasonRegionsScript(): string
{
    return "(() => { const regions = [...document.querySelectorAll('[role=status]')].filter((region) => region.textContent.includes('Provider error.')); return [regions.length, regions.filter((region) => region.textContent.includes('Failed')).length]; })()";
}

beforeEach(function () {
    // Now, not a fixed date: the browser keeps its real clock (ADR 0017).
    $this->freezeSecond();
});

test('the detail page of a pending row that waits for a slot shows the wait', function () {
    $generation = Generation::factory()->create(['waiting_since' => now()->subMinute()]);

    $this->actingAs($generation->user);

    visit(route('generations.show', $generation))
        ->assertSeeIn('[role=status]', 'Waiting for a free slot')
        ->assertNoJavaScriptErrors();
});

test('a failed row shows the message of its code and the note in a status region, on History and the detail page', function () {
    $generation = Generation::factory()->failed()->create();

    $this->actingAs($generation->user);

    visit(route('history'))
        ->assertSeeIn('[role=status]', 'Provider error. Retrying usually works.')
        ->assertSeeIn('[role=status]', 'You were not charged.')
        ->assertScript(reasonRegionsScript(), [1, 1])
        ->assertDontSee('please retry')
        ->assertNoJavaScriptErrors();

    visit(route('generations.show', $generation))
        ->assertSeeIn('[role=status]', 'Provider error. Retrying usually works.')
        ->assertSeeIn('[role=status]', 'You were not charged.')
        ->assertScript(reasonRegionsScript(), [1, 1])
        ->assertDontSee('please retry')
        ->assertNoJavaScriptErrors();
});
