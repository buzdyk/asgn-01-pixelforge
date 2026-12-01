<?php

use App\Credits\CreditLedger;
use App\Enums\CreditEntryType;
use App\Models\CreditEntry;
use App\Models\User;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function purchaseForm(array $overrides = []): array
{
    return ['pack' => 'usd_10', 'idempotency_key' => (string) Str::uuid(), ...$overrides];
}

test('a valid pack with a new key posts one purchase, raises the balance and flashes the amount', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from(route('history'))
        ->post(route('credits.purchase'), purchaseForm())
        ->assertStatus(303)
        ->assertRedirect(route('history'))
        ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Added $10.00 to your balance.']);

    $entry = CreditEntry::query()->sole();
    expect($entry->user_id)->toBe($user->id)
        ->and($entry->type)->toBe(CreditEntryType::Purchase)
        ->and($entry->amount->nanos())->toBe(10_000_000_000)
        ->and(app(CreditLedger::class)->balance($user)->format())->toBe('$10.00');
});

test('the page after the redirect has the new balance', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from(route('generate'))
        ->followingRedirects()
        ->post(route('credits.purchase'), purchaseForm(['pack' => 'usd_25']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('auth.balance', '$25.00'));
});

test('the same form sent twice buys once, with the same redirect and flash', function () {
    $user = User::factory()->create();
    $form = purchaseForm();

    foreach ([1, 2] as $_) {
        $this->actingAs($user)
            ->from(route('generate'))
            ->post(route('credits.purchase'), $form)
            ->assertStatus(303)
            ->assertRedirect(route('generate'))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', 'Added $10.00 to your balance.');
    }

    expect(CreditEntry::query()->where('type', CreditEntryType::Purchase)->count())->toBe(1)
        ->and(app(CreditLedger::class)->balance($user)->nanos())->toBe(10_000_000_000);
});

test('the same key with another pack writes nothing: the first purchase stands', function () {
    $user = User::factory()->create();
    $key = (string) Str::uuid();

    $this->actingAs($user)->post(route('credits.purchase'), purchaseForm(['pack' => 'usd_5', 'idempotency_key' => $key]));
    $this->actingAs($user)->post(route('credits.purchase'), purchaseForm(['pack' => 'usd_25', 'idempotency_key' => $key]))
        ->assertStatus(303)
        ->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Added $5.00 to your balance.']);

    expect(CreditEntry::query()->count())->toBe(1)
        ->and(app(CreditLedger::class)->balance($user)->format())->toBe('$5.00');
});

test('the key of another user is a 422 on idempotency_key and writes nothing for the second user', function () {
    $first = User::factory()->create();
    $second = User::factory()->create();
    $key = (string) Str::uuid();

    $this->actingAs($first)->post(route('credits.purchase'), purchaseForm(['pack' => 'usd_5', 'idempotency_key' => $key]));
    $this->actingAs($second)
        ->postJson(route('credits.purchase'), purchaseForm(['pack' => 'usd_25', 'idempotency_key' => $key]))
        ->assertUnprocessable()
        ->assertOnlyJsonValidationErrors(['idempotency_key'])
        ->assertJsonValidationErrors(['idempotency_key' => 'Close the dialog and open it again.']);

    expect(CreditEntry::query()->where('user_id', $second->id)->count())->toBe(0)
        ->and(CreditEntry::query()->count())->toBe(1)
        ->and(app(CreditLedger::class)->balance($second)->format())->toBe('$0.00');
});

test('an unknown pack, or an amount in the body, is a 422 on pack and writes nothing', function (array $form) {
    $this->actingAs(User::factory()->create())
        ->postJson(route('credits.purchase'), $form)
        ->assertUnprocessable()
        ->assertOnlyJsonValidationErrors(['pack']);

    expect(CreditEntry::query()->count())->toBe(0);
})->with([
    'unknown pack' => [fn () => purchaseForm(['pack' => 'usd_1000'])],
    'no pack' => [fn () => purchaseForm(['pack' => null])],
    'an amount with a pack' => [fn () => purchaseForm(['amount' => 1_000_000_000_000])],
    'an amount and no pack' => [fn () => purchaseForm(['pack' => null, 'amount' => 1_000_000_000_000])],
]);

test('a missing or non-uuid key is a 422 on idempotency_key and writes nothing', function (mixed $key) {
    $this->actingAs(User::factory()->create())
        ->postJson(route('credits.purchase'), purchaseForm(['idempotency_key' => $key]))
        ->assertUnprocessable()
        ->assertOnlyJsonValidationErrors(['idempotency_key']);

    expect(CreditEntry::query()->count())->toBe(0);
})->with([
    'missing' => [null],
    'not a uuid' => ['double-click-1'],
    'an array' => [[(string) Str::uuid()]],
]);

test('a guest is sent to login and nothing is written', function () {
    $this->post(route('credits.purchase'), purchaseForm())
        ->assertRedirect(route('login'));

    expect(CreditEntry::query()->count())->toBe(0);
});

test('a new user has a balance of $0.00, no entry, and the packs of the dialog', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('generate'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('auth.balance', '$0.00')
            ->where('creditPacks', [
                ['key' => 'usd_5', 'label' => '$5.00'],
                ['key' => 'usd_10', 'label' => '$10.00'],
                ['key' => 'usd_25', 'label' => '$25.00'],
            ]));

    expect(CreditEntry::query()->count())->toBe(0);
});

test('sign-up writes no credit entry', function () {
    $this->post(route('register.store'), [
        'name' => 'New User',
        'email' => 'new@example.test',
        'password' => 'password-long-enough-123',
        'password_confirmation' => 'password-long-enough-123',
    ])->assertSessionHasNoErrors();

    $this->assertAuthenticated();
    expect(CreditEntry::query()->count())->toBe(0)
        ->and(app(CreditLedger::class)->balance(User::query()->sole())->format())->toBe('$0.00');
});
