<?php

use Symfony\Component\Process\Process;

// A run with DB_CONNECTION=sqlite makes an sqlite file at the root, named after the test database.
test('git ignores a stray sqlite file of the test database at the root', function () {
    $process = new Process(['git', 'check-ignore', '--quiet', 'pixelforge_x_test'], dirname(__DIR__, 2));
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
});

// The proof skill writes .walkthrough/<branch>/output.md at the root. vp check (pnpm lint) follows
// .gitignore, so composer ci:check fails while the file is there and not ignored.
test('git ignores the proof output in .walkthrough/ at the root', function () {
    $process = new Process(['git', 'check-ignore', '--quiet', '.walkthrough/some-branch/output.md'], dirname(__DIR__, 2));
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
});

// A failed browser test saves a screenshot of the page in tests/Browser/Screenshots/.
test('git ignores the screenshots of a failed browser test', function () {
    $process = new Process(['git', 'check-ignore', '--quiet', 'tests/Browser/Screenshots/some_test.png'], dirname(__DIR__, 2));
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
});
