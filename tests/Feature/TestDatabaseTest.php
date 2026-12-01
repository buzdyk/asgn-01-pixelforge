<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TestDatabaseTest extends TestCase
{
    // The devcontainer sets DB_CONNECTION=pgsql and the DB_* of its postgres service in the
    // environment. phpunit.xml sets DB_DATABASE as a <server> variable, which wins over the
    // environment, so the tests never refresh the dev database pixelforge.
    public function test_tests_use_the_postgres_test_database(): void
    {
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('pixelforge_testing', DB::connection()->getDatabaseName());
        $this->assertSame('pixelforge_testing', DB::scalar('select current_database()'));
    }
}
