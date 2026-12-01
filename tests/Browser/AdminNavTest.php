<?php

use App\Models\User;

/*
 * The Admin item of the nav (ASGN-35): an admin sees it in the desktop nav and in the mobile menu,
 * and a non-admin sees it in neither.
 */

const ADMIN_LINK = 'a[href$="/admin"]';

const MENU_ADMIN_LINK = '[role=dialog] a[href$="/admin"]';

test('an admin sees Admin in the desktop nav and it opens the admin page', function () {
    $this->actingAs(User::factory()->admin()->create());

    visit(route('generate'))
        ->resize(1280, 720)
        ->assertVisible(ADMIN_LINK)
        ->assertSeeIn(ADMIN_LINK, 'Admin')
        ->click(ADMIN_LINK)
        ->assertPathIs('/admin')
        ->assertSee('Only admins see them.')
        ->assertNoJavaScriptErrors();
});

test('an admin sees Admin in the mobile menu', function () {
    $this->actingAs(User::factory()->admin()->create());

    visit(route('generate'))
        ->resize(390, 844)
        ->assertMissing(ADMIN_LINK)
        ->click('Open menu')
        ->assertVisible(MENU_ADMIN_LINK)
        ->assertSeeIn(MENU_ADMIN_LINK, 'Admin')
        ->assertNoJavaScriptErrors();
});

test('a non-admin sees no Admin in the desktop nav', function () {
    $this->actingAs(User::factory()->create());

    visit(route('generate'))
        ->resize(1280, 720)
        ->assertVisible('a[href$="/history"]')
        ->assertCount(ADMIN_LINK, 0)
        ->assertNoJavaScriptErrors();
});

test('a non-admin sees no Admin in the mobile menu', function () {
    $this->actingAs(User::factory()->create());

    visit(route('generate'))
        ->resize(390, 844)
        ->click('Open menu')
        ->assertVisible('[role=dialog] a[href$="/history"]')
        ->assertCount(ADMIN_LINK, 0)
        ->assertNoJavaScriptErrors();
});
