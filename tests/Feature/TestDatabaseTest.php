<?php

namespace Tests\Feature;

use Tests\TestCase;

class TestDatabaseTest extends TestCase
{
    // The devcontainer sets DB_CONNECTION=pgsql and the DB_* of its postgres service in the
    // environment. phpunit.xml sets them as <server> variables, which win over the environment, so
    // the tests never refresh the dev database.
    public function test_tests_use_the_in_memory_sqlite_database(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }
}
