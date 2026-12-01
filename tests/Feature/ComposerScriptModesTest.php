<?php

use Symfony\Component\Process\Process;

// composer.json runs some scripts by path, so git must store them executable (100755); a checkout
// of a 100644 file fails with "Permission denied" (exit 126). The working tree mode can differ from
// the mode git stores, so the test reads the index.

/**
 * The paths of the scripts/ files that composer.json runs: the first token of each script entry
 * that starts with scripts/.
 *
 * @return list<string>
 */
function composerScriptPaths(): array
{
    /** @var array{scripts: array<string, string|list<string>>} $composer */
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    return array_values(collect($composer['scripts'])
        ->flatten()
        ->filter(fn (string $entry) => str_starts_with($entry, 'scripts/'))
        ->map(fn (string $entry) => strtok($entry, ' '))
        ->unique()
        ->all());
}

test('composer.json runs scripts by path', function () {
    expect(composerScriptPaths())->toContain('scripts/test', 'scripts/ci-check', 'scripts/prod-check');
});

test('git stores the scripts of composer.json as executable', function (string $script) {
    $process = new Process(['git', 'ls-files', '--stage', '--', $script], base_path());
    $process->mustRun();

    expect($process->getOutput())->toStartWith('100755 ');
})->with(composerScriptPaths());
