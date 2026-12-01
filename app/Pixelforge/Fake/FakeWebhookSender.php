<?php

namespace App\Pixelforge\Fake;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Lottery;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends the webhooks of the fake Pixelforge (ADR 0009). An event is signed with
 * PIXELFORGE_WEBHOOK_SECRET as the docs say (https://pixelforge.promptedit.dev/docs#webhooks), and
 * passed to the HTTP kernel of the app at the webhook route, not over the network: the real
 * signature middleware and controller run for each delivery.
 *
 * Delivery is at least once, as the docs say: an attempt that gets a non-2xx answer, or whose
 * kernel call throws, is retried by a queued RetryFakeWebhook after the delay of the next attempt,
 * up to 6 attempts. With random failures on, about 1 event in 20 is delivered twice. [lost], and
 * services.pixelforge.fake.webhooks off, deliver nothing, so only the poll settles a generation
 * (ADR 0019).
 */
final class FakeWebhookSender
{
    public const PROCESSING = 'generation.processing';

    public const SUCCEEDED = 'generation.succeeded';

    public const FAILED = 'generation.failed';

    public const MAX_ATTEMPTS = 6;

    /** Seconds from a failed attempt to the next, by the number of the next attempt. */
    public const RETRY_DELAYS = [2 => 10, 3 => 30, 4 => 120, 5 => 600, 6 => 900];

    /** With random failures on, 1 event in 20 is delivered twice. */
    private const RANDOM_DUPLICATE_ODDS = 20;

    public function __construct(private readonly Kernel $kernel) {}

    /**
     * One event of the generation as it is now: delivered once, or twice with [duplicate] or a
     * random duplicate, and retried when the last of these fails. The generation.processing body
     * of a [reorder] generation is kept on the row, for resend().
     */
    public function send(FakeGeneration $generation, string $type): void
    {
        if (! self::delivers($generation)) {
            return;
        }

        $body = json_encode([
            'id' => 'evt_'.Str::ulid(),
            'object' => 'event',
            'type' => $type,
            'created_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'data' => ['object' => $generation->toApi()],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        if ($type === self::PROCESSING && $generation->hasKeyword(Keyword::Reorder)) {
            $generation->forceFill(['processing_event' => $body])->save();
        }

        $deliveries = self::deliveries($generation);

        for ($attempt = 1; $attempt < $deliveries; $attempt++) {
            $this->deliver($body, $attempt);
        }

        $this->attempt($body, $deliveries);
    }

    /**
     * Deliver a sent event again with its first body, as the next attempt after the deliveries of
     * send(): a late retry of the event.
     */
    public function resend(FakeGeneration $generation, string $body): void
    {
        if (self::delivers($generation)) {
            $this->attempt($body, self::deliveries($generation) + 1);
        }
    }

    /**
     * Attempt $attempt of an event. A failure queues the next attempt, or after the last one logs
     * a warning.
     */
    public function attempt(string $body, int $attempt): void
    {
        $status = $this->deliver($body, $attempt);

        if ($status !== null && $status >= 200 && $status < 300) {
            return;
        }

        if ($attempt < self::MAX_ATTEMPTS) {
            RetryFakeWebhook::dispatch($body, $attempt + 1)
                ->delay(now()->addSeconds(self::RETRY_DELAYS[$attempt + 1]));

            return;
        }

        /** @var array{id: string, type: string} $event */
        $event = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

        Log::warning('Fake Pixelforge webhook not delivered.', [
            'event_id' => $event['id'],
            'type' => $event['type'],
            'status' => $status,
            'attempts' => $attempt,
        ]);
    }

    /** No event of a [lost] generation is delivered, and none at all with the switch off. */
    private static function delivers(FakeGeneration $generation): bool
    {
        return config()->boolean('services.pixelforge.fake.webhooks')
            && ! $generation->hasKeyword(Keyword::Lost);
    }

    /**
     * The immediate deliveries of an event. A random duplicate is drawn once per event. A [reorder]
     * generation draws none: resend() counts its deliveries again.
     */
    private static function deliveries(FakeGeneration $generation): int
    {
        if ($generation->hasKeyword(Keyword::Duplicate)) {
            return 2;
        }

        $randomDuplicate = ! $generation->hasKeyword(Keyword::Reorder)
            && ! $generation->hasKeyword(Keyword::Succeed)
            && config()->boolean('services.pixelforge.fake.random_failures')
            && Lottery::odds(1, self::RANDOM_DUPLICATE_ODDS)->choose() === true;

        return $randomDuplicate ? 2 : 1;
    }

    /** One delivery, signed with a fresh timestamp: the status of the answer, or null when the kernel threw. */
    private function deliver(string $body, int $attempt): ?int
    {
        /** @var array{id: string, type: string} $event */
        $event = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $secret = config('services.pixelforge.webhook_secret') ?? '';
        $t = now()->getTimestamp();

        $request = Request::create(route('webhooks.pixelforge'), 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_USER_AGENT' => 'Pixelforge-Webhooks/1.0',
            'HTTP_PIXELFORGE_EVENT_ID' => $event['id'],
            'HTTP_PIXELFORGE_EVENT_TYPE' => $event['type'],
            'HTTP_PIXELFORGE_DELIVERY_ATTEMPT' => (string) $attempt,
            'HTTP_PIXELFORGE_SIGNATURE' => 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$body, $secret),
        ], content: $body);

        try {
            return $this->kernel->handle($request)->getStatusCode();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
