<?php

declare(strict_types=1);

namespace Amyla\Insights\Console;

use Amyla\Insights\Contract;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class InstallInsights extends Command
{
    protected $signature = 'insights:install
                            {--project= : Project slug from the dashboard}
                            {--config : Publish the optional configuration file}
                            {--measurement : Also publish the optional v3 measurement migration}';

    protected $description = 'Prepare the Insights migrations and show setup steps without enabling tracking';

    public function handle(): int
    {
        $project = $this->option('project') ?? Contract::project();
        if ($project === null && $this->input->isInteractive()) {
            $project = $this->ask('Project slug from Amyla Insights');
        }
        if (! Contract::validProject($project)) {
            $this->error('Provide --project with a lowercase project slug, for example --project=example-shop.');

            return self::INVALID;
        }
        if (Contract::project() !== null && $project !== Contract::project()) {
            $this->error('This application already has a different project. Review pending days before switching.');

            return self::FAILURE;
        }
        if (Contract::version() < 2 || config()->has('insights.live_enabled')) {
            $this->error('Review the upgrade steps in docs/operations.md before installing over a legacy configuration.');

            return self::FAILURE;
        }

        if (! $this->prepareMigrations()) {
            return self::FAILURE;
        }
        if (($this->option('measurement') || Contract::version() === 3) && ! $this->prepareMeasurement()) {
            return self::FAILURE;
        }
        if ($this->option('config') && $this->call('vendor:publish', ['--tag' => ['amyla-insights-config']]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        $this->info('Next steps for '.$project);
        $this->line('1. Review the migrations and run php artisan migrate on the intended database.');
        $this->line('2. Set AMYLA_INSIGHTS_PROJECT='.$project.' and confirm the canonical host in APP_URL.');
        $this->line('3. Attach \\Amyla\\Insights\\Http\\Middleware\\TrackPageview::class to selected public routes. Review exclusions.');
        $this->line('4. Confirm AMYLA_INSIGHTS_ORIGIN and provision the credential in the scheduler secret store.');
        $this->line('5. Refresh cached configuration and run php artisan insights:doctor --connect before enabling capture.');
        $this->line('6. After approval, enable capture, verify local counts, then enable sending. Set AMYLA_INSIGHTS_SCHEDULE=true for managed scheduling.');
        $this->comment('No environment settings changed. No reports sent.');

        return self::SUCCESS;
    }

    private function prepareMeasurement(): bool
    {
        $files = glob(database_path('migrations/*_create_amyla_insights_measurement_tables.php'));
        if ($files && count($files) === 1) {
            return true;
        }

        try {
            if ($files === [] && ! Schema::hasTable('amyla_insights_measurement') && ! Schema::hasTable('amyla_insights_visitors')) {
                return $this->call('vendor:publish', ['--tag' => ['amyla-insights-measurement']]) === self::SUCCESS;
            }
        } catch (Throwable) {
            $this->error('Check the database connection before publishing migrations.');

            return false;
        }
        $this->error('Review existing measurement tables and migrations before enabling v3.');

        return false;
    }

    private function prepareMigrations(): bool
    {
        // Laravel may have replaced the original timestamps on publication.
        $create = glob(database_path('migrations/*_create_amyla_insights_days_table.php'));
        $scope = glob(database_path('migrations/*_scope_amyla_insights_days_by_project.php'));
        if ($create && $scope && count($create) === 1 && count($scope) === 1 && $create[0] < $scope[0]) {
            $this->line('Keeping the existing Insights migrations.');

            return true;
        }

        if ($create === [] && $scope === []) {
            try {
                $installed = Schema::hasTable('amyla_insights_days');
            } catch (Throwable) {
                $this->error('Check the database connection before publishing migrations.');

                return false;
            }
            if (! $installed) {
                return $this->call('vendor:publish', ['--tag' => ['amyla-insights-migrations']]) === self::SUCCESS;
            }
        }

        $this->error('Existing table or partial migration set. Review the upgrade steps in docs/operations.md.');

        return false;
    }
}
