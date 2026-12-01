<?php

namespace Tests\Browser;

use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Api\PendingAwaitablePage;

/**
 * Holds the requests of the page that carry a given header until the test releases them. The
 * browser plugin has no request interception, so a small shim in the page patches
 * XMLHttpRequest, the one transport of Inertia 3: a matching send() waits in the page, and a
 * release sends it. An abort while held (Inertia cancels the requests of a page it leaves)
 * fires the abort of the request, and the release skips it.
 *
 * The shim lives in the window, so it holds across Inertia visits and is gone after a full load.
 */
final class HeldRequests
{
    private const SHIM = <<<'JS'
        () => {
            if (window.__heldRequests) {
                return;
            }

            const proto = XMLHttpRequest.prototype;
            const { open, setRequestHeader, send, abort } = proto;
            const headersOf = new WeakMap();
            const matchers = [];
            const held = [];
            const released = [];

            proto.open = function (...args) {
                headersOf.set(this, {});

                return open.apply(this, args);
            };

            proto.setRequestHeader = function (name, value) {
                headersOf.get(this)[name.toLowerCase()] = String(value);

                return setRequestHeader.call(this, name, value);
            };

            proto.send = function (body) {
                const headers = headersOf.get(this) ?? {};

                if (matchers.some(([name, value]) => headers[name] === value)) {
                    held.push({ xhr: this, body, aborted: false });

                    return;
                }

                return send.call(this, body);
            };

            // A held request was never sent, so the native abort fires no event: fire it here.
            proto.abort = function () {
                const entry = held.find((held) => held.xhr === this);

                if (entry && !entry.aborted) {
                    entry.aborted = true;
                    abort.call(this);
                    this.dispatchEvent(new ProgressEvent('abort'));
                    this.dispatchEvent(new ProgressEvent('loadend'));

                    return;
                }

                return abort.call(this);
            };

            window.__heldRequests = {
                hold(name, value) {
                    matchers.push([name.toLowerCase(), value]);
                },
                held() {
                    return held.filter((entry) => !entry.aborted).length;
                },
                aborted() {
                    return held.filter((entry) => entry.aborted).length;
                },
                release() {
                    const entries = held.splice(0).filter((entry) => !entry.aborted);

                    for (const { xhr, body } of entries) {
                        released.push(
                            new Promise((resolve) => xhr.addEventListener('loadend', resolve, { once: true })),
                        );
                        send.call(xhr, body);
                    }

                    return entries.length;
                },
                // Each released request has ended, and the page has handled it and rendered.
                async settled() {
                    await Promise.all(released);
                    await new Promise((resolve) => setTimeout(resolve));
                    await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));

                    return true;
                },
            };
        }
        JS;

    private function __construct(private readonly PendingAwaitablePage|AwaitableWebpage $page)
    {
        //
    }

    /** Put the shim in the page, and hold each later request with the header `$name: $value`. */
    public static function withHeader(PendingAwaitablePage|AwaitableWebpage $page, string $name, string $value): self
    {
        $page->script(self::SHIM);
        $page->script('() => window.__heldRequests.hold('.json_encode($name).', '.json_encode($value).')');

        return new self($page);
    }

    /** Wait until `$count` requests are held, not aborted. */
    public function assertHeld(int $count): self
    {
        $this->page->assertScript('window.__heldRequests.held() === '.$count);

        return $this;
    }

    /** Send each held request that was not aborted, and wait until the page has handled each answer. */
    public function release(): self
    {
        $this->page->script('() => window.__heldRequests.release()');
        $this->page->assertScript('() => window.__heldRequests.settled()');

        return $this;
    }
}
