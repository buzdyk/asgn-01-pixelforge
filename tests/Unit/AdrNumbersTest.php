<?php

// Two branches that each add an ADR can both take the next number; the merge keeps both files.
test('each ADR in docs/adrs/ has its own number', function () {
    $numbers = array_map(
        fn (string $path) => explode('-', basename($path))[0],
        glob(dirname(__DIR__, 2).'/docs/adrs/*.md') ?: [],
    );

    $duplicates = array_keys(array_filter(array_count_values($numbers), fn (int $count) => $count > 1));

    expect($duplicates)->toBe([], 'Duplicate ADR numbers: '.implode(', ', $duplicates));
});
