<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)
    ->in('Unit');

pest()->extend(TestCase::class)
    ->in('Arch');

// The browser tests (ADR 0017): the plugin serves the app in this process and starts no worker,
// so each test is its own worker, on the database queue (workQueueAt()).
pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function () {
        config([
            'queue.default' => 'database',
            'services.pixelforge.webhook_secret' => 'whsec_browser_test',
            'services.pixelforge.fake.random_failures' => false,
        ]);
    })
    ->in('Browser');

// An assertion waits for the 2 s poll of the History page (ADR 0010) and its request, with room
// for a slow CI runner.
pest()->browser()->timeout(10_000);

/**
 * Run the queue worker once at the given time, in the test's process: move the clock there, then
 * work the next due job of the database queue. Fails when no job is due at that time, or when the
 * job throws.
 */
function workQueueAt(TestCase $test, DateTimeInterface $at): void
{
    $test->travelTo($at);

    expect(DB::table('jobs')->where('available_at', '<=', now()->getTimestamp())->exists())
        ->toBeTrue('No job of the queue is due at '.now()->toIso8601String().'.');

    // The worker catches the exception of a job and exits 0: the event is the one place to see it.
    $thrown = null;
    Event::listen(function (JobExceptionOccurred $event) use (&$thrown) {
        $thrown ??= $event;
    });

    // --sleep=0: the worker sleeps for real when it finds no job.
    Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);

    if ($thrown !== null) {
        $test->fail($thrown->job->resolveName().' threw '.get_class($thrown->exception).': '.$thrown->exception->getMessage());
    }
}

/**
 * A recorded example payload of the Pixelforge docs, from tests/Fixtures/pixelforge.
 *
 * @return array<string, mixed>
 */
function pixelforgeFixture(string $name): array
{
    return json_decode((string) file_get_contents(__DIR__."/Fixtures/pixelforge/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The v1 of a Pixelforge-Signature: hex(HMAC-SHA256("<t>.<payload>", secret)).
 */
function pixelforgeSignature(string $payload, string $secret, int $t): string
{
    return hash_hmac('sha256', $t.'.'.$payload, $secret);
}

/**
 * A Pixelforge-Signature header, t=<t>,v1=<hex>, with t = now() by default.
 */
function pixelforgeSignatureHeader(string $payload, string $secret, ?int $t = null): string
{
    $t ??= now()->getTimestamp();

    return 't='.$t.',v1='.pixelforgeSignature($payload, $secret, $t);
}

/**
 * POST a raw body to the Pixelforge webhook route, from the running test.
 *
 * @param  array<string, string>  $headers
 * @return TestResponse<Response>
 */
function postPixelforgeWebhook(TestCase $test, string $body, array $headers): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/json'];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return $test->call('POST', route('webhooks.pixelforge'), server: $server, content: $body);
}
