<?php

namespace Tests\Feature;

use Dotenv\Dotenv;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TestDatabaseTest extends TestCase
{
    // tests/bootstrap.php sets DB_DATABASE to DB_TEST_DATABASE of .env as a server variable, which
    // wins over .env and the environment, so the tests never refresh the dev database of the checkout.
    public function test_tests_use_the_test_database_of_the_checkout(): void
    {
        $env = is_file(base_path('.env')) ? Dotenv::parse(file_get_contents(base_path('.env'))) : [];
        $expected = ($env['DB_TEST_DATABASE'] ?? '') ?: 'pixelforge_testing';

        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame($expected, DB::connection()->getDatabaseName());
        $this->assertSame($expected, DB::scalar('select current_database()'));
        $this->assertNotSame(($env['DB_DATABASE'] ?? '') ?: 'pixelforge', $expected);
    }
}
