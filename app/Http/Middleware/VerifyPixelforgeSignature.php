<?php

namespace App\Http\Middleware;

use App\Pixelforge\Webhooks\SignatureVerifier;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifyPixelforgeSignature
{
    public function __construct(private readonly SignatureVerifier $verifier) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $secret = config('services.pixelforge.webhook_secret');

        if (! is_string($secret) || $secret === '') {
            Log::error('Pixelforge webhook rejected: services.pixelforge.webhook_secret is not set.');

            return response('Webhook secret is not configured.', 500)
                ->header('Content-Type', 'text/plain');
        }

        $header = $request->header('Pixelforge-Signature');

        if (! is_string($header)
            || ! $this->verifier->verify($header, $request->getContent(), $secret, now()->getTimestamp())) {
            Log::warning('Pixelforge webhook rejected: invalid signature.', [
                'event_id' => $request->header('Pixelforge-Event-Id'),
            ]);

            return response('Invalid signature.', 400)
                ->header('Content-Type', 'text/plain');
        }

        return $next($request);
    }
}
