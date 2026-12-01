<?php

use Illuminate\Support\Facades\DB;

// phpunit.xml sets DB_CONNECTION=pgsql as an <env> that the environment can override, so a
// run that falls back to another driver (DB_CONNECTION=sqlite) fails here instead of passing
// on a database without the unique indexes, row locks and transactions of production.
test('the default connection runs on postgres', function () {
    expect(DB::connection()->getDriverName())->toBe('pgsql');
});

// The devcontainer sets DB_DATABASE to the dev database in the environment. phpunit.xml sets
// DB_DATABASE as a <server> variable, which wins over the environment, so the tests never
// refresh the dev database pixelforge.
test('tests use the postgres test database', function () {
    expect(DB::connection()->getDatabaseName())->toBe('pixelforge_testing');
    expect(DB::scalar('select current_database()'))->toBe('pixelforge_testing');
});
