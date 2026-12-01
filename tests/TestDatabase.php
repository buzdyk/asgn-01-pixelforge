<?php

namespace Tests;

use Dotenv\Dotenv;
use RuntimeException;

// Picks the database of the tests before Laravel boots (tests/bootstrap.php): DB_TEST_DATABASE of
// .env, or pixelforge_testing. Each worktree names its own (scripts/worktree.sh).
final class TestDatabase
{
    /**
     * @param  string  $envFile  the .env of the checkout; it may be missing
     * @param  array<string, mixed>  $environment  the real environment, which wins over .env for DB_DATABASE
     */
    public static function name(string $envFile, array $environment): string
    {
        $values = is_file($envFile) ? Dotenv::parse((string) file_get_contents($envFile)) : [];

        $test = ($values['DB_TEST_DATABASE'] ?? '') ?: 'pixelforge_testing';
        $dev = ($environment['DB_DATABASE'] ?? '') ?: (($values['DB_DATABASE'] ?? '') ?: 'pixelforge');

        if ($test === $dev) {
            throw new RuntimeException("DB_TEST_DATABASE is {$test}, the dev database too: RefreshDatabase would wipe it. Set another DB_TEST_DATABASE in .env.");
        }

        return $test;
    }
}
