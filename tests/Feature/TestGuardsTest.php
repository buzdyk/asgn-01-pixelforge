<?php

namespace Tests\Feature;

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class TestGuardsTest extends TestCase
{
    public function test_an_unfaked_http_call_throws(): void
    {
        $this->expectException(StrayRequestException::class);

        Http::get('https://example.com/stray');
    }

    public function test_a_faked_http_call_returns_the_fake(): void
    {
        Http::fake(['example.com/*' => Http::response(['ok' => true])]);

        $this->assertTrue(Http::get('https://example.com/faked')->json('ok'));
    }

    public function test_a_sleep_returns_at_once_and_is_recorded(): void
    {
        $start = hrtime(true);

        Sleep::for(5)->seconds();

        $this->assertLessThan(1_000_000_000, hrtime(true) - $start);
        Sleep::assertSleptTimes(1);
        Sleep::assertSequence([Sleep::for(5)->seconds()]);
    }
}
