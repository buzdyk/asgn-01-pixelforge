<?php

use App\Models\User;

/**
 * A JS expression: whether the column of the From field is as wide as its input. An error under
 * the field must wrap inside the column, not widen it and push the To field aside.
 */
function fromColumnFitsItsInputScript(): string
{
    return "(() => { const input = document.getElementById('report-from'); return Math.round(input.parentElement.getBoundingClientRect().width) === Math.round(input.getBoundingClientRect().width); })()";
}

test('an error under From wraps inside its column on a desktop', function () {
    $this->actingAs(User::factory()->admin()->create());

    visit(route('admin.report', ['from' => '2026-11-10', 'to' => '2026-11-09']))
        ->resize(1280, 720)
        ->assertSee('The range of the link cannot be shown.')
        ->assertScript(fromColumnFitsItsInputScript(), true)
        ->assertNoJavaScriptErrors();
});
