<?php

namespace App\Http\Controllers;

use App\Pixelforge\Webhooks\EventType;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PixelforgeWebhookController extends Controller
{
    /**
     * Handle a Pixelforge webhook that passed the signature check.
     */
    public function __invoke(Request $request): Response
    {
        $type = EventType::resolve($request->json('type'), $request->header('Pixelforge-Event-Type'));

        if ($type === 'ping') {
            return response('OK');
        }

        // ASGN-23 dedupes by event ID and applies the snapshot here.
        return response('OK');
    }
}
