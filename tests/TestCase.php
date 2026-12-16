<?php

namespace Hyperlab\Dimona\Tests;

use Carbon\Carbon;
use Hyperlab\Dimona\DimonaServiceProvider;
use Hyperlab\Dimona\Tests\Models\Employment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        // The tests declare employments in October 2025: before them, so they are not in the past.
        Carbon::setTestNow('2025-09-01 12:00:00');

        Model::preventLazyLoading();

        Factory::guessFactoryNamesUsing(
            fn (string $modelName) => 'Hyperlab\\Dimona\\Database\\Factories\\'.class_basename($modelName).'Factory'
        );
    }

    protected function getPackageProviders($app)
    {
        return [
            DimonaServiceProvider::class,
        ];
    }

    public function getEnvironmentSetUp($app)
    {
        config()->set('database.default', 'testing');

        // Load package migrations
        foreach (File::allFiles(__DIR__.'/../database/migrations') as $migration) {
            (include $migration->getRealPath())->up();
        }

        // Load test migrations
        foreach (File::allFiles(__DIR__.'/database/migrations') as $migration) {
            (include $migration->getRealPath())->up();
        }

        // Configure the client
        config()->set('dimona.clients.test-client', [
            'client_id' => 'test-client-id',
            'private_key_path' => __DIR__.'/test-private-key.pem',
        ]);

        config()->set('dimona.default_client', 'test-client');

        // Configure the employment model for tests
        config()->set('dimona.employment_model', Employment::class);
    }
}
