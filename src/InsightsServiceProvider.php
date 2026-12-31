<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Amyla\Insights\Console\DispatchReports;
use Amyla\Insights\Console\Doctor;
use Amyla\Insights\Console\InstallInsights;
use Amyla\Insights\Console\PruneReports;
use Amyla\Insights\Console\ReportStatus;
use Amyla\Insights\Console\ReviewReport;
use Amyla\Insights\Console\SendReports;
use Amyla\IpLookup\CountryLookup;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

final class InsightsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/insights.php', 'insights');

        $this->app->singletonIf(CountryLookup::class, static function (): CountryLookup {
            $path = config('insights.country_database');
            if ($path === null) {
                return new CountryLookup(storage_path('app/private/ip-lookup/country.mmdb'));
            }
            if (! is_string($path) || $path === '') {
                return new CountryLookup('');
            }

            return new CountryLookup(preg_match('~^(?:[a-zA-Z]:)?[/\\\\]~', $path) ? $path : base_path($path));
        });

        $this->app->bind(DailyReports::class, static function (Container $app): DailyReports {
            $driver = Insights::reportDriver() ?? throw new InvalidArgumentException('Unsupported Amyla Insights driver. Set AMYLA_INSIGHTS_DRIVER=database.');

            return $app->make($driver);
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/insights.php' => config_path('insights.php')], 'amyla-insights-config');
            // Keep the optional visitor tables independent of the two published legacy migrations.
            foreach (glob(__DIR__.'/../database/migrations/*.php') as $file) {
                $tag = str_ends_with($file, '_create_amyla_insights_measurement_tables.php')
                    ? 'amyla-insights-measurement' : 'amyla-insights-migrations';
                $this->publishesMigrations([$file => database_path('migrations/'.basename($file))], $tag);
            }
            $this->callAfterResolving(Schedule::class, DeliverySchedule::register(...));
            $this->commands([InstallInsights::class, Doctor::class, DispatchReports::class, SendReports::class, ReportStatus::class, ReviewReport::class, PruneReports::class]);
        }
    }
}
