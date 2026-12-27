<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Amyla\Insights\Console\PruneReports;
use Amyla\Insights\Console\ReportStatus;
use Amyla\Insights\Console\ReviewReport;
use Amyla\Insights\Console\SendReports;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

final class InsightsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/insights.php', 'insights');

        $this->app->bind(DailyReports::class, static function (Container $app): DailyReports {
            $driver = Insights::reportDriver() ?? throw new InvalidArgumentException('Unsupported Amyla Insights driver. Set AMYLA_INSIGHTS_DRIVER=database.');

            return $app->make($driver);
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/insights.php' => config_path('insights.php')], 'amyla-insights-config');
            $this->publishesMigrations([__DIR__.'/../database/migrations' => database_path('migrations')], 'amyla-insights-migrations');
            $this->commands([SendReports::class, ReportStatus::class, ReviewReport::class, PruneReports::class]);
        }
    }
}
