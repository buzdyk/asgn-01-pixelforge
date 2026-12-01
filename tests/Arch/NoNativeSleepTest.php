<?php

// A native sleep blocks for real, also in a test. The Sleep facade sleeps the same in the app,
// and Tests\TestCase fakes it (ASGN-55).
arch('no native sleep in app')
    ->expect('App')
    ->not->toUse(['sleep', 'usleep', 'time_nanosleep', 'time_sleep_until']);
