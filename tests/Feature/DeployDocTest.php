<?php

use Illuminate\Support\Facades\File;

test('the env list of docs/deploy.md matches the keys that config reads', function () {
    $doc = File::get(base_path('docs/deploy.md'));

    expect(deployDocKeys($doc)['set'])->not->toBeEmpty()
        ->and(deployDocKeys($doc)['kept'])->not->toBeEmpty()
        ->and(deployDocProblems($doc, keysReadByConfig()))->toBe([]);
});

test('docs/deploy.md has the nine steps in order', function () {
    preg_match_all('/^## (\d+)\. /m', File::get(base_path('docs/deploy.md')), $matches);

    expect($matches[1])->toBe(['1', '2', '3', '4', '5', '6', '7', '8', '9']);
});

test('a key that config reads and the doc lacks is named', function () {
    $doc = deployDoc(set: ['APP_ENV=production', 'APP_KEY'], kept: ['LOG_LEVEL']);

    expect(deployDocProblems($doc, ['APP_ENV', 'APP_KEY', 'LOG_LEVEL', 'PIXELFORGE_API_KEY']))
        ->toBe(['PIXELFORGE_API_KEY is read by config but not in docs/deploy.md']);
});

test('a key in the doc that no config reads is named', function () {
    $doc = deployDoc(set: ['APP_ENV=production', 'GONE_KEY'], kept: ['LOG_LEVEL', 'OLD_KEY']);

    expect(deployDocProblems($doc, ['APP_ENV', 'LOG_LEVEL']))->toBe([
        'GONE_KEY is in docs/deploy.md but no config reads it',
        'OLD_KEY is in docs/deploy.md but no config reads it',
    ]);
});

test('a key in both the table and the list is named', function () {
    $doc = deployDoc(set: ['APP_ENV=production', 'APP_DEBUG=false'], kept: ['APP_DEBUG', 'LOG_LEVEL']);

    expect(deployDocProblems($doc, ['APP_ENV', 'APP_DEBUG', 'LOG_LEVEL']))
        ->toBe(['APP_DEBUG is in both "Set in Cloud" and "Defaults kept"']);
});

/**
 * The keys of the "Set in Cloud" table and of the "Defaults kept" list of docs/deploy.md.
 *
 * @return array{set: list<string>, kept: list<string>}
 */
function deployDocKeys(string $doc): array
{
    // The table runs from its heading to the collapsed list; a row starts with `KEY` or `KEY=literal`.
    $table = preg_match('/^### Set in Cloud$(.*?)^<details>/ms', $doc, $section) === 1 ? $section[1] : '';
    preg_match_all('/^\| `([A-Z0-9_]+)(?:=[^`]*)?` \|/m', $table, $set);

    $list = preg_match('/^<details>$(.*?)^<\/details>$/ms', $doc, $section) === 1 ? $section[1] : '';
    preg_match_all('/^- `([A-Z0-9_]+)`$/m', $list, $kept);

    return ['set' => $set[1], 'kept' => $kept[1]];
}

/**
 * @param  list<string>  $keysRead
 * @return list<string>
 */
function deployDocProblems(string $doc, array $keysRead): array
{
    ['set' => $set, 'kept' => $kept] = deployDocKeys($doc);
    $documented = [...$set, ...$kept];

    $problems = [];
    foreach (array_diff($keysRead, $documented) as $key) {
        $problems[] = "{$key} is read by config but not in docs/deploy.md";
    }
    foreach (array_unique(array_diff($documented, $keysRead)) as $key) {
        $problems[] = "{$key} is in docs/deploy.md but no config reads it";
    }
    foreach (array_intersect($set, $kept) as $key) {
        $problems[] = "{$key} is in both \"Set in Cloud\" and \"Defaults kept\"";
    }

    return $problems;
}

/**
 * A docs/deploy.md with the given rows and list items, in the shape of the real one.
 *
 * @param  list<string>  $set
 * @param  list<string>  $kept
 */
function deployDoc(array $set, array $kept): string
{
    $rows = implode('', array_map(fn (string $key) => "| `{$key}` | What. | Where. |\n", $set));
    $items = implode('', array_map(fn (string $key) => "- `{$key}`\n", $kept));

    return "## 6. Env vars\n\n### Set in Cloud\n\n| Key | What it is | Where its value comes from |\n| -- | -- | -- |\n{$rows}\n"
        ."<details>\n<summary>Defaults kept</summary>\n\n{$items}\n</details>\n\n## 7. First deploy\n";
}
