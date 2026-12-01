<?php

namespace App\Pixelforge\Fake;

use App\Enums\Pixelforge\Fake\Keyword;
use App\Models\FakeGeneration;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sends the webhooks of the fake Pixelforge (ADR 0009). An event is signed with
 * PIXELFORGE_WEBHOOK_SECRET as the docs say (https://pixelforge.promptedit.dev/docs#webhooks), and
 * passed to the HTTP kernel of the app at the webhook route, not over the network: the real
 * signature middleware and controller run for each delivery.
 */
final class FakeWebhookSender
{
    public const PROCESSING = 'generation.processing';

    public const SUCCEEDED = 'generation.succeeded';

    public const FAILED = 'generation.failed';

    public function __construct(private readonly Kernel $kernel) {}

    /**
     * One event of the generation as it is now: delivered once, or twice with [duplicate]. The
     * generation.processing body of a [reorder] generation is kept on the row, for resend().
     */
    public function send(FakeGeneration $generation, string $type): void
    {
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

        foreach (range(1, self::deliveries($generation)) as $attempt) {
            $this->deliver($body, $attempt);
        }
    }

    /**
     * Deliver a sent event again with its first body, as the next attempt after the deliveries of
     * send(): a late retry of the event.
     */
    public function resend(FakeGeneration $generation, string $body): void
    {
        $this->deliver($body, self::deliveries($generation) + 1);
    }

    private static function deliveries(FakeGeneration $generation): int
    {
        return $generation->hasKeyword(Keyword::Duplicate) ? 2 : 1;
    }

    /** One delivery, signed with a fresh timestamp. A non-2xx answer is logged, not retried. */
    private function deliver(string $body, int $attempt): void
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

        $status = $this->kernel->handle($request)->getStatusCode();

        if ($status < 200 || $status >= 300) {
            Log::warning('Fake Pixelforge webhook not delivered.', [
                'event_id' => $event['id'],
                'type' => $event['type'],
                'status' => $status,
            ]);
        }
    }
}
