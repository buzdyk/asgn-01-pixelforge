<?php

use Dotenv\Dotenv;
use Illuminate\Support\Facades\DB;

// phpunit.xml sets DB_CONNECTION=pgsql as an <env> that the environment can override, so a
// run that falls back to another driver (DB_CONNECTION=sqlite) fails here instead of passing
// on a database without the unique indexes, row locks and transactions of production.
test('the default connection runs on postgres', function () {
    expect(DB::connection()->getDriverName())->toBe('pgsql');
});

// tests/bootstrap.php sets DB_DATABASE to DB_TEST_DATABASE of .env as a server variable, which
// wins over .env and the environment, so the tests never refresh the dev database of the checkout.
test('tests use the test database of the checkout', function () {
    $env = is_file(base_path('.env')) ? Dotenv::parse((string) file_get_contents(base_path('.env'))) : [];
    $expected = ($env['DB_TEST_DATABASE'] ?? '') ?: 'pixelforge_testing';

    expect(DB::connection()->getDatabaseName())->toBe($expected);
    expect(DB::scalar('select current_database()'))->toBe($expected);
    expect($expected)->not->toBe(($env['DB_DATABASE'] ?? '') ?: 'pixelforge');
});
