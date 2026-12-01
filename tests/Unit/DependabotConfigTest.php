<?php

use Symfony\Component\Yaml\Yaml;

// Dependabot updates each ecosystem weekly, after a 5-day cooldown, in one grouped PR.
test('dependabot updates each ecosystem weekly with a 5-day cooldown and one group', function () {
    /** @var array{version: int, updates: list<array<string, mixed>>} $config */
    $config = Yaml::parseFile(dirname(__DIR__, 2).'/.github/dependabot.yml');

    expect($config['version'])->toBe(2)
        ->and(array_column($config['updates'], 'package-ecosystem'))
        ->toBe(['github-actions', 'composer', 'npm']);

    foreach ($config['updates'] as $update) {
        expect($update['directory'])->toBe('/')
            ->and($update['schedule'])->toBe(['interval' => 'weekly'])
            ->and($update['cooldown'])->toBe(['default-days' => 5])
            ->and($update['groups'])->toHaveCount(1)
            ->and(array_values($update['groups'])[0])->toBe(['patterns' => ['*']]);
    }
});
