<?php

// Money is an integer count of nanodollars (ADR 0002): the money code has no float in any form.
// A PHP token scan, so a comment or a string that names a float does not count.

use Symfony\Component\Finder\Finder;

/**
 * The PHP files of the money code: app/Money/, app/Pricing/ and the money cast, plus the enums and
 * exceptions of the two, which the laravel() preset keeps in app/Enums/ and app/Exceptions/.
 *
 * @return list<string>
 */
function moneyFiles(): array
{
    $app = dirname(__DIR__, 2).'/app';
    $files = [$app.'/Casts/MoneyCast.php'];

    foreach (Finder::create()->files()->name('*.php')->in([$app.'/Money', $app.'/Pricing', $app.'/Enums/Pricing', $app.'/Exceptions/Money', $app.'/Exceptions/Pricing'])->sortByName() as $file) {
        $files[] = $file->getPathname();
    }

    return $files;
}

/**
 * Each float of a PHP source, as "line N: what".
 *
 * @return list<string>
 */
function floatsIn(string $source): array
{
    $found = [];

    foreach (PhpToken::tokenize($source) as $token) {
        $what = match (true) {
            $token->is(T_DOUBLE_CAST) => "the cast {$token->text}",
            $token->is(T_DNUMBER) => "the float literal {$token->text}",
            $token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && strtolower(ltrim($token->text, '\\')) === 'float' => 'the float type',
            $token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && strtolower(ltrim($token->text, '\\')) === 'floatval' => 'floatval',
            default => null,
        };

        if ($what !== null) {
            $found[] = "line {$token->line}: {$what}";
        }
    }

    return $found;
}

it('finds each float in a PHP source', function (string $source, array $expected) {
    expect(floatsIn("<?php\n".$source))->toBe($expected);
})->with([
    'a float parameter' => ['function f(float $a) {}', ['line 2: the float type']],
    'a nullable float return' => ['function f(): ?FLOAT {}', ['line 2: the float type']],
    'a (float) cast' => ['$a = (float) $b;', ['line 2: the cast (float)']],
    'a (double) cast' => ['$a = (double) $b;', ['line 2: the cast (double)']],
    'floatval' => ['$a = floatval($b);', ['line 2: floatval']],
    'a qualified floatval' => ['$a = \floatval($b);', ['line 2: floatval']],
    'a float literal' => ['$a = 0.5;', ['line 2: the float literal 0.5']],
    'an exponent literal' => ['$a = 1e3;', ['line 2: the float literal 1e3']],
    'a comment and a string' => ["// a float\n\$a = 'float 0.5';", []],
    'is_float and an int' => ['$a = is_float($b) ? 1 : 2;', []],
]);

it('uses no float in the money code', function () {
    $root = dirname(__DIR__, 2).'/';
    $found = [];

    foreach (moneyFiles() as $file) {
        foreach (floatsIn((string) file_get_contents($file)) as $float) {
            $found[] = str_replace($root, '', $file).' '.$float;
        }
    }

    expect($found)->toBe([], 'Money is an integer (ADR 0002), but the money code has a float.');
});
