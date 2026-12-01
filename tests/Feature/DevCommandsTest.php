<?php

use Illuminate\Support\Facades\Artisan;

test('php artisan dev runs the queue worker and the scheduler', function () {
    Artisan::call('dev:list', ['--json' => true]);

    /** @var array<int, array{name: string, command: string}> $processes */
    $processes = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $commands = collect($processes)->pluck('command', 'name');

    expect($commands->get('server'))->toBe('php artisan serve')
        ->and($commands->get('queue'))->toBe('php artisan queue:listen --tries=1 --timeout=0')
        ->and($commands->get('scheduler'))->toBe('php artisan schedule:work')
        ->and($commands->get('vite'))->toEndWith(' dev');
});
