<?php

declare(strict_types=1);

namespace Amyla\Insights\Console;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\Delivery;
use Amyla\Insights\DeliverySchedule;
use Amyla\Insights\Insights;
use Amyla\Insights\Measurement;
use Amyla\Insights\Transport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class Doctor extends Command
{
    protected $signature = 'insights:doctor
                            {--connect : Check the v2 receiver with only a canonical site and the project credential}
                            {--site= : Select a configured site for the connection test}';

    protected $description = 'Check local settings and schema, optionally verify a connection without sending counters';

    public function handle(Transport $transport): int
    {
        $project = Contract::project();
        $sites = Contract::sites();
        if ($project === null) {
            $this->error('Set AMYLA_INSIGHTS_PROJECT to your project slug and refresh cached configuration.');

            return self::FAILURE;
        }
        if ($sites === [] || (config('insights.sites') !== null && $sites !== config('insights.sites'))) {
            $this->error('Check APP_URL and the canonical DNS names in insights.sites.');

            return self::FAILURE;
        }
        if (Insights::reportDriver() === null) {
            $this->error('Set AMYLA_INSIGHTS_DRIVER=database.');

            return self::FAILURE;
        }
        if (! Insights::storageAllowed() || Insights::hasObsoleteLiveSwitch()) {
            $this->error('Check APP_ENV, APP_DEBUG, the protocol version and stale configuration. Remove insights.live_enabled.');

            return self::FAILURE;
        }
        try {
            $ready = Schema::hasColumns('amyla_insights_days', [
                'environment', 'project', 'site', 'day', 'totals', 'revision', 'acknowledged',
                'available_at', 'lease', 'failures', 'blocked',
            ]);
            if ($ready && Contract::version() === 3 && ! Measurement::ready()) {
                $this->error('Check the measurement migration, APP_KEY and insights.measurement configuration.');

                return self::FAILURE;
            }
            if ($ready && app(DailyReports::class)->hasSchemaConflict()) {
                $this->error('Today already contains a different schema. Restore the original version until midnight UTC.');

                return self::FAILURE;
            }
        } catch (Throwable) {
            $this->error('Check the default database connection.');

            return self::FAILURE;
        }
        if (! $ready) {
            $this->error('Check the Insights migrations and run php artisan migrate.');

            return self::FAILURE;
        }

        $this->line('Project: '.$project.' (v'.Contract::version().')');
        $this->line('Sites: '.implode(', ', $sites));
        $this->line('Capture: '.(Insights::enabled() ? 'enabled' : 'disabled'));
        $readyToSend = $transport->ready();
        $this->line('Delivery configured: '.($readyToSend ? 'yes' : 'no'));
        $this->line('Managed schedule: '.match (true) {
            config('insights.schedule') !== true => 'off',
            ! app()->isProduction() => 'production only',
            ! Insights::enabled() || config('insights.send_enabled') !== true => DeliverySchedule::frequentCleanup()
                ? 'measurement cleanup every 15 minutes' : 'daily cleanup only',
            config('insights.queue') === true => 'per site every 15 minutes via queue, retries every minute',
            default => 'per site every 15 minutes, retries every minute',
        });
        $this->line('Check php artisan schedule:list and verify TrackPageview on public routes.');
        if (config('insights.schedule') === true && config('insights.queue') === true && ! DeliverySchedule::queueReady()) {
            $this->error('Configure an asynchronous queue or disable AMYLA_INSIGHTS_QUEUE.');

            return self::FAILURE;
        }
        if (! $this->option('connect')) {
            if ($this->option('site') !== null) {
                $this->error('Use --site with --connect.');

                return self::INVALID;
            }
            if (Insights::enabled() && config('insights.send_enabled') === true && ! $readyToSend) {
                $this->error('Check the receiver origin and server credential.');

                return self::FAILURE;
            }
            $this->info('Local checks passed. No connection attempted.');

            return self::SUCCESS;
        }
        if (Contract::version() < 2) {
            $this->error('The connection test requires a v2 receiver.');

            return self::FAILURE;
        }
        $site = $this->option('site') ?? (count($sites) === 1 ? $sites[0] : null);
        if (! in_array($site, $sites, true)) {
            $this->error('Use --site with one configured canonical domain.');

            return self::INVALID;
        }

        $result = $transport->check($site);
        if ($result === Delivery::Accepted) {
            $this->info("Connected to project $project for $site. No counters sent.");

            return self::SUCCESS;
        }

        $this->error(match ($result) {
            Delivery::Unavailable => 'Check the receiver origin, environment and server credential.',
            Delivery::Rejected => 'Check project access, domain verification and the v2 connection endpoint.',
            default => 'The receiver did not confirm the connection. Check reachability and retry later.',
        });

        return self::FAILURE;
    }
}
