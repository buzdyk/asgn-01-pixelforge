<?php

use App\Providers\AppServiceProvider;
use Illuminate\Database\Eloquent\Model;

test('models are strict outside production', function () {
    expect(Model::preventsLazyLoading())->toBeTrue();
    expect(Model::preventsSilentlyDiscardingAttributes())->toBeTrue();
    expect(Model::preventsAccessingMissingAttributes())->toBeTrue();
});

test('models are not strict in production', function () {
    $this->app['env'] = 'production';

    try {
        (new AppServiceProvider($this->app))->boot();

        expect(Model::preventsLazyLoading())->toBeFalse();
        expect(Model::preventsSilentlyDiscardingAttributes())->toBeFalse();
        expect(Model::preventsAccessingMissingAttributes())->toBeFalse();
    } finally {
        $this->app['env'] = 'testing';
        (new AppServiceProvider($this->app))->boot();
    }
});
