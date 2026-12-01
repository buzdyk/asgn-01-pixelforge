<?php

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

test('a unit closure test runs on the app test case', function () {
    expect($this)->toBeInstanceOf(TestCase::class);
});

test('a unit closure test blocks an unfaked http call', function () {
    Http::get('https://example.com/stray');
})->throws(StrayRequestException::class);

test('a unit closure test fakes sleeps', function () {
    Sleep::for(5)->seconds();

    Sleep::assertSleptTimes(1);
});
