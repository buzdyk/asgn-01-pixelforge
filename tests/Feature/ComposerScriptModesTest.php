<?php

use Symfony\Component\Process\Process;

// composer.json runs these scripts by path, so git must store them executable (100755); a checkout
// of a 100644 file fails with "Permission denied" (exit 126). The working tree mode can differ from
// the mode git stores, so the test reads the index.
test('git stores the scripts of composer.json as executable', function (string $script) {
    $process = new Process(['git', 'ls-files', '--stage', '--', $script], base_path());
    $process->mustRun();

    expect($process->getOutput())->toStartWith('100755 ');
})->with(['scripts/test', 'scripts/ci-check', 'scripts/prod-check']);
