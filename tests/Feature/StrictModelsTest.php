<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Tests\TestCase;

class StrictModelsTest extends TestCase
{
    public function test_models_are_strict_outside_production(): void
    {
        $this->assertTrue(Model::preventsLazyLoading());
        $this->assertTrue(Model::preventsSilentlyDiscardingAttributes());
        $this->assertTrue(Model::preventsAccessingMissingAttributes());
    }

    public function test_models_are_not_strict_in_production(): void
    {
        $this->app['env'] = 'production';

        try {
            (new AppServiceProvider($this->app))->boot();

            $this->assertFalse(Model::preventsLazyLoading());
            $this->assertFalse(Model::preventsSilentlyDiscardingAttributes());
            $this->assertFalse(Model::preventsAccessingMissingAttributes());
        } finally {
            $this->app['env'] = 'testing';
            (new AppServiceProvider($this->app))->boot();
        }
    }
}
