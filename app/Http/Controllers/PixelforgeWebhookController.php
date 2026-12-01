<?php

namespace App\Http\Controllers;

use App\Pixelforge\Webhooks\EventProcessor;
use App\Pixelforge\Webhooks\EventType;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

class PixelforgeWebhookController extends Controller
{
    public function __construct(private readonly EventProcessor $events) {}

    /**
     * Handle a Pixelforge webhook that passed the signature check.
     */
    public function __invoke(Request $request): Response
    {
        $type = EventType::resolve($request->json('type'), $request->header('Pixelforge-Event-Type'));

        if ($type === 'ping') {
            return response('OK');
        }

        // The id of the signed body only: the signature does not cover the Pixelforge-Event-Id header.
        $eventId = $request->json('id');

        if (! is_string($eventId) || $type === null) {
            return response('Invalid event.', 400)->header('Content-Type', 'text/plain');
        }

        try {
            $this->events->process($eventId, $type, $request->json()->all());
        } catch (Throwable $e) {
            // The message of a DB error holds its bindings, the payload among them.
            Log::error('Pixelforge webhook: the event was not processed and is rolled back.', [
                'event_id' => $eventId,
                'exception' => $e::class,
                'message' => $e instanceof PDOException ? null : $e->getMessage(),
            ]);

            return response('Event not processed.', 500)->header('Content-Type', 'text/plain');
        }

        return response('OK');
    }
}
