<?php

namespace Tests\Feature\Pixelforge\Fake;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * An HTTP kernel for the fake webhook sender that answers each request with the next word of its
 * script, e.g. "500 throw 200": a status, or a throw for "throw". It records the requests with
 * the time each came.
 */
final class ScriptedKernel implements Kernel
{
    /** @var list<array{body: string, event_id: ?string, attempt: ?string, signature: ?string, at: int}> */
    public array $requests = [];

    /** @var list<string> */
    private array $answers;

    public function __construct(string $script)
    {
        $this->answers = explode(' ', $script);
    }

    public function bootstrap(): void {}

    /**
     * @param  Request  $request
     */
    public function handle($request): Response
    {
        $this->requests[] = [
            'body' => $request->getContent(),
            'event_id' => $request->headers->get('Pixelforge-Event-Id'),
            'attempt' => $request->headers->get('Pixelforge-Delivery-Attempt'),
            'signature' => $request->headers->get('Pixelforge-Signature'),
            'at' => now()->getTimestamp(),
        ];

        $answer = array_shift($this->answers) ?? throw new LogicException('The script has no more answers.');

        return $answer === 'throw'
            ? throw new RuntimeException('The kernel threw.')
            : new Response('', (int) $answer);
    }

    public function terminate($request, $response): void {}

    public function getApplication(): Application
    {
        return app();
    }
}
