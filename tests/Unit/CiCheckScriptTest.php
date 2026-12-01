<?php

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// Runs scripts/ci-check in a scratch directory. A fake `composer` and `pnpm` on PATH log each
// call and fail when the scratch directory has a file fail-<tool>-<script>.

const CI_CHECK_FAKE_TOOL = <<<'SH'
    #!/bin/sh
    tool=$(basename "$0")
    echo "$tool $*" >>"$CI_CHECK_CALLS"
    if [ -e "$CI_CHECK_DIR/fail-$tool-$1" ]; then echo "$tool $1: 1 finding" >&2; exit 1; fi
    SH;

const CI_CHECK_ORDER = [
    'composer lint',
    'composer analyse',
    'pnpm lint',
    'pnpm typecheck',
    'pnpm test',
    'composer test',
    'composer audit',
    'pnpm audit --prod',
];

/**
 * The scratch directories of this test; afterEach deletes them.
 *
 * @return list<string>
 */
function ciCheckScratchDirs(?string $add = null, bool $clear = false): array
{
    static $dirs = [];
    if ($add !== null) {
        $dirs[] = $add;
    }
    $current = $dirs;
    if ($clear) {
        $dirs = [];
    }

    return $current;
}

/**
 * A scratch directory with a copy of scripts/ci-check and the fake tools in bin/.
 */
function ciCheckScratch(): string
{
    $dir = sys_get_temp_dir().'/ci-check-test-'.bin2hex(random_bytes(6));
    ciCheckScratchDirs($dir);
    $root = dirname(__DIR__, 2);

    mkdir("{$dir}/scripts", 0777, true);
    mkdir("{$dir}/bin");
    copy("{$root}/scripts/ci-check", "{$dir}/scripts/ci-check");
    // Keep the mode of the checkout: the test runs the script by its path.
    chmod("{$dir}/scripts/ci-check", fileperms("{$root}/scripts/ci-check") & 0777);
    foreach (['composer', 'pnpm'] as $tool) {
        file_put_contents("{$dir}/bin/{$tool}", CI_CHECK_FAKE_TOOL);
        chmod("{$dir}/bin/{$tool}", 0755);
    }

    return $dir;
}

/**
 * @param  list<string>  $args
 */
function runCiCheck(string $dir, array $args = []): Process
{
    $process = new Process(["{$dir}/scripts/ci-check", ...$args], $dir, [
        'PATH' => "{$dir}/bin:".getenv('PATH'),
        'CI_CHECK_DIR' => $dir,
        'CI_CHECK_CALLS' => "{$dir}/calls",
    ]);
    $process->run();

    return $process;
}

/**
 * @return list<string>
 */
function ciCheckCalls(string $dir): array
{
    return is_file("{$dir}/calls") ? file("{$dir}/calls", FILE_IGNORE_NEW_LINES) ?: [] : [];
}

afterEach(function () {
    foreach (ciCheckScratchDirs(clear: true) as $dir) {
        (new Filesystem)->deleteDirectory($dir);
    }
});

it('runs the eight checks in order and exits 0 when each passes', function () {
    $dir = ciCheckScratch();
    $process = runCiCheck($dir);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(ciCheckCalls($dir))->toBe(CI_CHECK_ORDER);
    foreach (CI_CHECK_ORDER as $check) {
        expect($process->getOutput())->toMatch('/^  passed  '.preg_quote($check, '/').'$/m');
    }
    expect($process->getOutput())->toContain('All 8 checks passed.')
        ->and(str_contains($process->getOutput(), 'FAILED'))->toBeFalse();
});

it('runs every check when some fail, names each failed one and exits non-zero', function (array $failing) {
    $dir = ciCheckScratch();
    foreach ($failing as $check) {
        // The fake tool fails on its tool and first argument: `pnpm audit --prod` is fail-pnpm-audit.
        [$tool, $script] = explode(' ', $check);
        touch("{$dir}/fail-{$tool}-{$script}");
    }

    $process = runCiCheck($dir);

    expect($process->getExitCode())->not->toBe(0)
        ->and(ciCheckCalls($dir))->toBe(CI_CHECK_ORDER);
    foreach (CI_CHECK_ORDER as $check) {
        $status = in_array($check, $failing, true) ? 'FAILED' : 'passed';
        expect($process->getOutput())->toMatch('/^  '.$status.'  '.preg_quote($check, '/').'$/m');
    }
    expect($process->getOutput())->toContain(count($failing).' of 8 checks failed:')
        ->and(str_contains($process->getOutput(), 'All 8 checks passed.'))->toBeFalse();
})->with([
    'the first' => [['composer lint']],
    'the last' => [['pnpm audit --prod']],
    'an audit' => [['composer audit']],
    'two' => [['composer analyse', 'pnpm typecheck']],
    'all' => [CI_CHECK_ORDER],
]);

it('refuses an argument and runs no check', function () {
    $dir = ciCheckScratch();
    $process = runCiCheck($dir, ['--fast']);

    expect($process->getExitCode())->toBe(2)
        ->and($process->getErrorOutput())->toContain('usage: scripts/ci-check')
        ->and(ciCheckCalls($dir))->toBe([]);
});
