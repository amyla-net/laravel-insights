<?php

declare(strict_types=1);

namespace Tests\Integration;

use Amyla\Insights\DailyReports;
use Amyla\Insights\EventOutbox;
use Amyla\Insights\Insights;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PostgresTest extends TestCase
{
    public static function protocols(): iterable
    {
        yield 'individual' => [4, '', ''];
        yield 'legacy' => [1, 'home', 'contact'];
        yield 'dynamic' => [2, 'home /', 'articles.show /articles/{post}'];
    }

    #[DataProvider('protocols')]
    public function test_parallel_writers_retain_every_observation(int $version, string $home, string $second): void
    {
        $password = getenv('AMYLA_TEST_PG_PASSWORD');
        $this->assertTrue(is_string($password) && $password !== '', 'Use a disposable local PostgreSQL service.');
        config([
            'database.default' => 'lab',
            'database.connections.lab' => [
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => (int) (getenv('AMYLA_TEST_PG_PORT') ?: 5432),
                'database' => 'amyla_insights_ci',
                'username' => 'postgres',
                'password' => $password,
                'prefix' => 'lab_'.bin2hex(random_bytes(4)).'_',
                'prefix_indexes' => true,
            ],
            'insights.enabled' => true,
            'insights.schema_version' => $version,
            'insights.legacy_project' => 'example-site',
        ]);
        $migration = require __DIR__.'/../../database/migrations/2026_12_26_000001_create_amyla_insights_days_table.php';
        $migration->up();
        $scope = require __DIR__.'/../../database/migrations/2026_12_26_000002_scope_amyla_insights_days_by_project.php';
        DB::table('amyla_insights_days')->insert([
            'environment' => 'local', 'site' => 'example.org', 'day' => '2026-03-01',
            'totals' => json_encode(['views' => 0, 'contacts' => 1], JSON_THROW_ON_ERROR),
            'revision' => 1, 'acknowledged' => 1,
        ]);
        $scope->up();
        $this->assertDatabaseHas('amyla_insights_days', [
            'environment' => 'local', 'project' => 'example-site', 'site' => 'example.org',
            'revision' => 1, 'acknowledged' => 1,
        ]);
        $events = require __DIR__.'/../../database/migrations/2027_01_01_000003_create_amyla_insights_events_table.php';
        $events->up();
        $this->freezeTime();
        $day = now('UTC')->toDateString();
        $children = [];

        try {
            // Fork only after closing the parent's connection. Each writer owns its PDO.
            DB::purge('lab');
            for ($i = 0; $i < 4; $i++) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    try {
                        for ($count = 0; $count < 10; $count++) {
                            if ($version === 4) {
                                Insights::recordEvent('article.read', 'example.org');

                                continue;
                            }
                            app(DailyReports::class)->record('example.org', $day, [
                                'pages' => $i % 2 ? $second : $home,
                                'referrers' => 'direct',
                                'countries' => 'DE',
                                'devices' => 'mobile',
                                'browsers' => 'safari',
                            ], $version === 2 ? ['article.read'] : []);
                        }
                        exit(0);
                    } catch (\Throwable) {
                        exit(1);
                    }
                }
                $this->assertGreaterThan(0, $pid);
                $children[] = $pid;
            }
            $results = [];
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
                $results[] = pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0;
            }
            $this->assertSame([true, true, true, true], $results);
            if ($version === 4) {
                $this->assertTrue(DB::connection('lab')->getSchemaBuilder()->hasIndex(EventOutbox::TABLE, DB::getTablePrefix().'insights_events_due'));
                $this->assertDatabaseCount(EventOutbox::TABLE, 40);
                $this->assertSame(40, DB::table(EventOutbox::TABLE)->distinct()->count('event_id'));

                return;
            }
            $claims = iterator_to_array(app(DailyReports::class)->claim(10));
            $this->assertCount(1, $claims);
            $this->assertSame(40, $claims[0]['revision']);
            $this->assertSame(40, $claims[0]['payload']['views']);
            $this->assertSame(20, $claims[0]['payload']['pages'][$home]);
            $this->assertSame(20, $claims[0]['payload']['pages'][$second]);

            if ($version === 2) {
                $this->assertSame(['article.read' => 40], $claims[0]['payload']['events']);
            }

            DB::enableQueryLog();
            app(DailyReports::class)->record('example.org', $day, null, $version === 2 ? ['checkout.completed'] : []);
            $queries = DB::getQueryLog();
            DB::disableQueryLog();
            $this->assertCount(2, $queries);
            $this->assertStringEndsWith('for update', $queries[0]['query']);
            $this->assertStringStartsWith('update ', $queries[1]['query']);
            $this->assertDatabaseHas('amyla_insights_days', [
                'site' => 'example.org', 'day' => $day, 'revision' => 41, 'lease' => $claims[0]['lease'],
            ]);
        } finally {
            // Drop only the randomly prefixed fixture on the disposable connection.
            DB::connection('lab')->getSchemaBuilder()->drop(EventOutbox::TABLE);
            $scope->down();
            $migration->down();
        }
    }
}
