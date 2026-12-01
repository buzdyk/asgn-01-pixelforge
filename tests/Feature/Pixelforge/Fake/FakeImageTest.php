<?php

use App\Enums\GenerationSize;
use App\Enums\Pixelforge\GenerationStatus;
use App\Models\FakeGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\Data\CreateGenerationParams;
use App\Pixelforge\Fake\FakeWebhookSender;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Feature\Pixelforge\Fake\FakeQueue;
use Tests\Feature\Pixelforge\Fake\FakeRows;
use Tests\Feature\Pixelforge\Fake\WebhookDeliveries;

// The image of the fake (ADR 0009): a PNG of the size, behind a URL that toApi() signs on each
// read and that stops working at image_url_expires_at.
beforeEach(function () {
    config([
        'services.pixelforge.driver' => 'fake',
        'services.pixelforge.webhook_secret' => 'whsec_fake_image_test',
        'services.pixelforge.fake.random_failures' => false,
        'services.pixelforge.fake.webhooks' => true,
    ]);
    $this->travelTo(CarbonImmutable::parse('2026-11-04 14:03:11'));
    Queue::fake();
});

/** Create a generation on the fake and run its lifecycle to the end. */
function runFakeImage(string $prompt = 'A lighthouse', GenerationSize $size = GenerationSize::Square): FakeGeneration
{
    $created = FakeRows::pixelforge()->createGeneration(new CreateGenerationParams($prompt, $size), (string) Str::uuid());
    FakeQueue::runUntilEmpty();

    return FakeGeneration::query()->findOrFail($created->id);
}

/** The image URL that the fake answers for the generation now. */
function fakeImageUrl(FakeGeneration $generation): string
{
    $url = $generation->refresh()->toApi()['image_url'];

    return is_string($url) ? $url : throw new LogicException('The generation has no image.');
}

it('serves a PNG of the size of the generation through the signed URL, until 24 h after completed_at', function (GenerationSize $size) {
    $generation = runFakeImage(size: $size);
    $url = fakeImageUrl($generation);

    $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')->baseResponse;
    $image = $response instanceof BinaryFileResponse ? getimagesize($response->getFile()->getPathname()) : false;

    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($url)->toStartWith(route('fake-pixelforge.image', $generation->id).'?expires=')
        ->and($url)->toContain('&signature=')
        ->and($generation->image_url_expires_at?->equalTo($generation->completed_at?->addHours(24)))->toBeTrue()
        ->and($image === false ? null : $image[0].'x'.$image[1])->toBe($size->value)
        ->and($image === false ? null : $image['mime'])->toBe('image/png');
})->with([GenerationSize::Square, GenerationSize::Landscape, GenerationSize::Portrait]);

it('answers 403 to the image at or after image_url_expires_at, and 200 the second before', function () {
    $generation = runFakeImage();
    $url = fakeImageUrl($generation);
    $expiresAt = $generation->image_url_expires_at ?? throw new LogicException('No expiry.');

    $this->travelTo($expiresAt->subSecond());
    $this->get($url)->assertOk();

    $this->travelTo($expiresAt);
    $this->get($url)->assertForbidden();

    $this->travelTo($expiresAt->addMinute());
    $this->get($url)->assertForbidden();
});

it('answers 403 to a bad signature', function (Closure $tamper) {
    $generation = runFakeImage();

    $this->get($tamper(fakeImageUrl($generation), $generation))->assertForbidden();
})->with([
    'no signature' => fn (string $url, FakeGeneration $generation) => route('fake-pixelforge.image', $generation->id),
    'a changed signature' => fn (string $url) => preg_replace('/signature=[0-9a-f]/', 'signature=x', $url),
    'a later expiry' => fn (string $url) => preg_replace_callback('/expires=(\d+)/', fn (array $m) => 'expires='.((int) $m[1] + 3600), $url),
    'the signature of another generation' => fn (string $url, FakeGeneration $generation) => str_replace($generation->id, 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K', $url),
]);

it('answers 404 to a validly signed URL of a generation that is unknown or not succeeded', function (?GenerationStatus $status) {
    $id = $status === null ? 'gen_01JC2Z8Q4N6V0M3H7X5T9R2B1K' : FakeRows::store(['status' => $status])->id;

    $this->get(URL::temporarySignedRoute('fake-pixelforge.image', now()->addDay(), ['id' => $id]))->assertNotFound();
})->with([
    'unknown' => null,
    'queued' => GenerationStatus::Queued,
    'processing' => GenerationStatus::Processing,
    'failed' => GenerationStatus::Failed,
]);

it('answers 404 in production, like the fake driver', function () {
    $generation = runFakeImage();
    $url = fakeImageUrl($generation);

    $this->app->detectEnvironment(fn () => 'production');

    $this->get($url)->assertNotFound();
});

it('has no image URL before the generation succeeds, or when it fails', function (string $prompt, bool $run) {
    $created = FakeRows::pixelforge()->createGeneration(new CreateGenerationParams($prompt), (string) Str::uuid());

    if ($run) {
        FakeQueue::runUntilEmpty();
    }

    expect($created->imageUrl)->toBeNull()
        ->and(FakeGeneration::query()->findOrFail($created->id)->toApi()['image_url'])->toBeNull();
})->with([
    'queued' => ['A lighthouse', false],
    'failed' => ['A lighthouse [fail]', true],
]);

it('signs a URL that works on each get, list and webhook of a succeeded generation, with the same expiry', function () {
    $deliveries = WebhookDeliveries::record();
    $generation = runFakeImage();
    $expiresAt = $generation->image_url_expires_at;

    $this->travel(3)->hours();

    $got = FakeRows::pixelforge()->getGeneration($generation->id);
    $listed = FakeRows::pixelforge()->listGenerations()->data[0];
    app(FakeWebhookSender::class)->send($generation, FakeWebhookSender::SUCCEEDED);
    $sent = $deliveries->event(count($deliveries->all) - 1)['data']['object'];

    expect($deliveries->types())->toBe(['generation.processing', 'generation.succeeded', 'generation.succeeded'])
        ->and($listed->id)->toBe($generation->id)
        ->and($generation->refresh()->image_url_expires_at?->equalTo($expiresAt))->toBeTrue();

    foreach ([
        [$got->imageUrl, $got->imageUrlExpiresAt],
        [$listed->imageUrl, $listed->imageUrlExpiresAt],
        [$sent['image_url'], CarbonImmutable::parse($sent['image_url_expires_at'])],
    ] as [$url, $expiry]) {
        expect($expiry?->equalTo($expiresAt))->toBeTrue()
            ->and($url)->toBeString();
        $this->get((string) $url)->assertOk();
    }
});

it('shows the image on History until it expires, then "Image expired" while the URL answers 403', function () {
    $user = User::factory()->withCredits()->create();
    $this->actingAs($user)->post(route('generations.store'), [
        'prompt' => 'A lighthouse',
        'size' => '1536x1024',
        'quality' => 'low',
    ])->assertRedirect(route('history'));
    FakeQueue::runUntilEmpty();
    $generation = Generation::query()->sole();
    $url = $generation->image_url ?? throw new LogicException('The generation has no image.');

    expect($url)->toStartWith(route('fake-pixelforge.image', $generation->pixelforge_id).'?expires=');
    $this->get($url)->assertOk();
    $this->get(route('history'))->assertInertia(fn (Assert $page) => $page
        ->where('generations.data.0.image', ['url' => $url, 'expired' => false]));

    $this->travel(25)->hours();

    $this->get($url)->assertForbidden();
    $this->actingAs($user)->get(route('history'))->assertInertia(fn (Assert $page) => $page
        ->where('generations.data.0.image', ['url' => null, 'expired' => true]));
});
