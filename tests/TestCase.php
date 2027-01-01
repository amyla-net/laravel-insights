<?php

declare(strict_types=1);

namespace Tests;

use Amyla\Insights\InsightsServiceProvider;
use Illuminate\Support\Facades\Date;
use Illuminate\Testing\PendingCommand;
use Orchestra\Testbench\TestCase as Orchestra;
use Tests\Fixtures\CountryDatabase;

/** @phpstan-import-type Payload from \Amyla\Insights\DailyReports */
abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [InsightsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'insights.live_origin' => 'https://collector.example.org',
            'insights.project' => 'example-site',
            'insights.sites' => ['example.org', 'example.com'],
            'insights.hosts' => [
                'example.org' => 'example.org', 'www.example.org' => 'example.org',
                'example.com' => 'example.com', 'www.example.com' => 'example.com',
            ],
            'insights.pages' => ['home', 'products.index', 'posts.index', 'contact'],
            'insights.routes' => [
                'home' => 'home', 'products.index' => 'products.index',
                'posts.index' => 'posts.index', 'contact' => 'contact',
            ],
            'insights.contact_routes' => ['contact.submit'],
            'insights.referrers' => ['google.com', 'bing.com', 'github.com', 'linkedin.com'],
            'insights.countries' => ['DE', 'PH'],
        ]);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }

    protected function pendingCommand(string $command): PendingCommand
    {
        $pending = $this->artisan($command);
        $this->assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }

    protected function useCountryDatabase(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'insights-country-');
        $this->beforeApplicationDestroyed(static function () use ($path): void {
            // This test owns the file returned by tempnam() above.
            unlink($path); // nosemgrep: unlink-use
        });
        file_put_contents($path, CountryDatabase::bytes());
        config(['insights.country_database' => $path]);
    }

    /** @return Payload */
    protected function sample(): array
    {
        $data = json_decode(file_get_contents(__DIR__.'/Fixtures/daily.json'), true, flags: JSON_THROW_ON_ERROR);
        $data['date'] = Date::today('UTC')->toDateString();

        return $data;
    }
}
