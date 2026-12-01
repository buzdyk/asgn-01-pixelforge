<?php

// Each test gets the guards of Tests\TestCase (ASGN-55): no stray HTTP request, no real sleep.
// Pest binds its test files in tests/Pest.php; this checks the PHPUnit classes. A class counts
// as a test by its Test suffix, so a helper class needs no list.

use Symfony\Component\Finder\Finder;
use Tests\Feature\TestGuardsTest;
use Tests\TestCase;

/**
 * Each class declared under tests/ whose name ends in Test, by its full name.
 *
 * @return list<class-string>
 */
function testClasses(): array
{
    $classes = [];

    foreach (Finder::create()->files()->name('*.php')->in(dirname(__DIR__))->sortByName() as $file) {
        $tokens = PhpToken::tokenize((string) file_get_contents($file->getPathname()));
        $namespace = '';

        foreach ($tokens as $i => $token) {
            if ($token->is(T_NAMESPACE)) {
                $namespace = (string) ($tokens[$i + 2] ?? null)?->text;
            }

            // The name after "class", not an anonymous class or Foo::class.
            if ($token->is(T_CLASS) && ($tokens[$i + 2] ?? null)?->is(T_STRING) && ($tokens[$i - 1] ?? null)?->is(T_DOUBLE_COLON) !== true) {
                $name = $tokens[$i + 2]->text;

                if (str_ends_with($name, 'Test')) {
                    /** @var class-string $class */
                    $class = ltrim($namespace.'\\'.$name, '\\');
                    $classes[] = $class;
                }
            }
        }
    }

    return $classes;
}

it('finds the test classes', function () {
    expect(testClasses())->toContain(TestGuardsTest::class);
});

it('has each test class extend Tests\TestCase', function () {
    $others = array_values(array_filter(
        testClasses(),
        fn (string $class): bool => ! is_subclass_of($class, TestCase::class),
    ));

    expect($others)->toBe([], 'These test classes do not extend Tests\TestCase.');
});
