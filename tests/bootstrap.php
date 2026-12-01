<?php

// The bootstrap of phpunit.xml. Sets the database of the tests as a server variable, which wins
// over .env and the real environment, before Laravel boots.

use Tests\TestDatabase;

require __DIR__.'/../vendor/autoload.php';

$_SERVER['DB_DATABASE'] = TestDatabase::name(__DIR__.'/../.env', [...$_ENV, ...getenv(), ...$_SERVER]);
