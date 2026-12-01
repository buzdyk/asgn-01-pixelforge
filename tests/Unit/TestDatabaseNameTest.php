<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use Tests\TestDatabase;

class TestDatabaseNameTest extends TestCase
{
    private string $envFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->envFile = tempnam(sys_get_temp_dir(), 'env');
    }

    protected function tearDown(): void
    {
        // The "no .env" case deletes it already; Pest counts an @-suppressed unlink warning anyway.
        if (is_file($this->envFile)) {
            unlink($this->envFile);
        }

        parent::tearDown();
    }

    /** @return array<string, array{?string, array<string, string>, string}> */
    public static function cases(): array
    {
        return [
            'worktree .env' => ["DB_DATABASE=pixelforge_a\nDB_TEST_DATABASE=pixelforge_a_test\n", [], 'pixelforge_a_test'],
            'no DB_TEST_DATABASE' => ["DB_DATABASE=pixelforge\n", [], 'pixelforge_testing'],
            'empty DB_TEST_DATABASE' => ["DB_TEST_DATABASE=\n", [], 'pixelforge_testing'],
            'no .env' => [null, [], 'pixelforge_testing'],
            'environment names another dev database' => ["DB_DATABASE=pixelforge_a_test\nDB_TEST_DATABASE=pixelforge_a_test\n", ['DB_DATABASE' => 'pixelforge_a'], 'pixelforge_a_test'],
        ];
    }

    /** @param array<string, string> $environment */
    #[DataProvider('cases')]
    public function test_name(?string $env, array $environment, string $expected): void
    {
        $env === null ? unlink($this->envFile) : file_put_contents($this->envFile, $env);

        $this->assertSame($expected, TestDatabase::name($this->envFile, $environment));
    }

    /** @return array<string, array{string, array<string, string>}> */
    public static function clashes(): array
    {
        return [
            'same in .env' => ["DB_DATABASE=pixelforge_a\nDB_TEST_DATABASE=pixelforge_a\n", []],
            'same as the environment' => ["DB_TEST_DATABASE=pixelforge_a\n", ['DB_DATABASE' => 'pixelforge_a']],
            'default dev database' => ["DB_TEST_DATABASE=pixelforge\n", []],
        ];
    }

    /** @param array<string, string> $environment */
    #[DataProvider('clashes')]
    public function test_a_test_database_equal_to_the_dev_database_stops_the_tests(string $env, array $environment): void
    {
        file_put_contents($this->envFile, $env);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('the dev database too');

        TestDatabase::name($this->envFile, $environment);
    }
}
