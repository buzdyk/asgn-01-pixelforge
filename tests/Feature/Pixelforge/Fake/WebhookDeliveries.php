<?php

namespace Tests\Feature\Pixelforge\Fake;

use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;

/**
 * The requests that reached the webhook route through the HTTP kernel, with the status of the
 * answer, for the tests of the fake webhooks.
 */
final class WebhookDeliveries
{
    /** @var list<array{body: string, event_id: ?string, type: ?string, attempt: ?string, signature: ?string, status: int}> */
    public array $all = [];

    public static function record(): self
    {
        $deliveries = new self;

        Event::listen(function (RequestHandled $handled) use ($deliveries): void {
            if (! $handled->request->routeIs('webhooks.pixelforge')) {
                return;
            }

            $deliveries->all[] = [
                'body' => $handled->request->getContent(),
                'event_id' => $handled->request->header('Pixelforge-Event-Id'),
                'type' => $handled->request->header('Pixelforge-Event-Type'),
                'attempt' => $handled->request->header('Pixelforge-Delivery-Attempt'),
                'signature' => $handled->request->header('Pixelforge-Signature'),
                'status' => $handled->response->getStatusCode(),
            ];
        });

        return $deliveries;
    }

    /** @return list<?string> */
    public function types(): array
    {
        return array_column($this->all, 'type');
    }

    /**
     * The decoded body of the delivery at $index.
     *
     * @return array<string, mixed>
     */
    public function event(int $index): array
    {
        /** @var array<string, mixed> */
        return json_decode($this->all[$index]['body'], true, flags: JSON_THROW_ON_ERROR);
    }
}
