<?php

declare(strict_types=1);

namespace Tests;

use Amyla\Insights\InsightsServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\PendingCommand;
use Orchestra\Testbench\TestCase as Orchestra;
use Tests\Fixtures\CountryDatabase;

/** @phpstan-import-type LegacyPayload from \Amyla\Insights\DailyReports */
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

    /** @return int-mask-of<Request::HEADER_*> */
    protected function trustedHeaderSet(): int
    {
        // Symfony initially uses -1 for all headers. Its setter takes only defined bits.
        return Request::getTrustedHeaderSet() & (Request::HEADER_FORWARDED | Request::HEADER_X_FORWARDED_TRAEFIK);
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

    /** @return LegacyPayload */
    protected function sample(): array
    {
        $data = json_decode(File::get(__DIR__.'/Fixtures/daily.json'), true, flags: JSON_THROW_ON_ERROR);
        $data['date'] = Date::today('UTC')->toDateString();

        return $data;
    }
}
