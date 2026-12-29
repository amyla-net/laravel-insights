<?php

declare(strict_types=1);

namespace Tests;

abstract class DatabaseTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $migration = require __DIR__.'/../database/migrations/2026_12_26_000001_create_amyla_insights_days_table.php';
        $migration->up();
        $scope = require __DIR__.'/../database/migrations/2026_12_26_000002_scope_amyla_insights_days_by_project.php';
        $scope->up();
        $measurement = require __DIR__.'/../database/migrations/2026_12_30_000003_create_amyla_insights_measurement_tables.php';
        $measurement->up();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        config(['insights.enabled' => true, 'insights.send_enabled' => false]);
    }
}
