<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The cadence of the poll (ADR 0015): each minute by default, a sub-minute value for a local run
// with no webhooks. Any other value fails every artisan command at boot.
$pollEverySeconds = config()->integer('services.pixelforge.poll.every_seconds');
$poll = Schedule::command('pixelforge:poll');

match ($pollEverySeconds) {
    60 => $poll->everyMinute(),
    1 => $poll->everySecond(),
    2 => $poll->everyTwoSeconds(),
    5 => $poll->everyFiveSeconds(),
    10 => $poll->everyTenSeconds(),
    15 => $poll->everyFifteenSeconds(),
    20 => $poll->everyTwentySeconds(),
    30 => $poll->everyThirtySeconds(),
    default => throw new InvalidArgumentException(
        "services.pixelforge.poll.every_seconds must be one of 60, 1, 2, 5, 10, 15, 20 or 30, got {$pollEverySeconds}."
    ),
};

$poll->withoutOverlapping(5)->onOneServer();
