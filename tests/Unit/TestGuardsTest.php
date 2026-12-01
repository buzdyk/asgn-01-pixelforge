<?php

use Tests\TestCase;

test('a unit closure test runs on the app test case', function () {
    expect($this)->toBeInstanceOf(TestCase::class);
});
