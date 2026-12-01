<?php

use Symfony\Component\Process\Process;

// A run with DB_CONNECTION=sqlite makes an sqlite file at the root, named after the test database.
test('git ignores a stray sqlite file of the test database at the root', function () {
    $process = new Process(['git', 'check-ignore', '--quiet', 'pixelforge_x_test'], dirname(__DIR__, 2));
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
});
