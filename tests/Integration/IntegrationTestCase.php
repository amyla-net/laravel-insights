<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\TestCase;

abstract class IntegrationTestCase extends TestCase
{
    protected function connectDatabase(): void
    {
        $driver = getenv('AMYLA_TEST_DB_DRIVER');
        $this->assertContains($driver, ['mysql', 'pgsql'], 'Use composer test:integration.');
        $port = filter_var(getenv('AMYLA_TEST_DB_PORT'), FILTER_VALIDATE_INT);
        $this->assertIsInt($port);
        $password = getenv('AMYLA_TEST_PASSWORD');
        $this->assertNotEmpty($password);

        config([
            'database.default' => 'lab',
            'database.connections.lab' => [
                'driver' => $driver,
                'host' => '127.0.0.1',
                'port' => $port,
                'database' => 'amyla_insights_ci',
                'username' => $driver === 'mysql' ? 'insights' : 'postgres',
                'password' => $password,
                'prefix' => 'lab_'.bin2hex(random_bytes(4)).'_',
                'prefix_indexes' => true,
            ],
        ]);
    }
}
