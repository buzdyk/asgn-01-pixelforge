<?php

namespace App\Pixelforge\Fake;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A retry of a fake webhook event whose last attempt failed (FakeWebhookSender::attempt): the raw
 * body of the first attempt and the number of this attempt. A failure of this attempt queues the
 * next one, so the job itself is not retried by the queue.
 */
final class RetryFakeWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly string $body,
        public readonly int $attempt,
    ) {}

    public function handle(FakeWebhookSender $sender): void
    {
        // Webhooks turned off since the first attempt: deliver no more.
        if (config()->boolean('services.pixelforge.fake.webhooks')) {
            $sender->attempt($this->body, $this->attempt);
        }
    }
}
