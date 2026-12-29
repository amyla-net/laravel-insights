<?php

declare(strict_types=1);

namespace Tests\Integration;

use Amyla\Insights\DailyReports;
use Amyla\Insights\Measurement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PostgresTest extends TestCase
{
    public static function protocols(): iterable
    {
        yield 'legacy' => [1, 'home', 'contact'];
        yield 'daily measurement' => [3, 'home /', 'articles.show /articles/{post}'];
        yield 'session analysis' => [3, 'home /', 'articles.show /articles/{post}', true];
        yield 'dynamic' => [2, 'home /', 'articles.show /articles/{post}'];
    }

    #[DataProvider('protocols')]
    public function test_parallel_visits_produce_one_consistent_daily_report(int $version, string $home, string $second, bool $analysis = false): void
    {
        $password = getenv('AMYLA_TEST_PG_PASSWORD');
        $this->assertTrue(is_string($password) && $password !== '', 'Use a disposable local PostgreSQL service.');
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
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
        $measurement = require __DIR__.'/../../database/migrations/2026_12_30_000003_create_amyla_insights_measurement_tables.php';
        if ($version === 3) {
            $measurement->up();
        }
        $this->assertDatabaseHas('amyla_insights_days', [
            'environment' => 'local', 'project' => 'example-site', 'site' => 'example.org',
            'revision' => 1, 'acknowledged' => 1,
        ]);
        if ($analysis) {
            config(['insights.measurement.analysis' => [
                'definition' => 'parallel.v1', 'segments' => ['direct' => ['channel' => 'direct']],
            ]]);
        }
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
                            $dimensions = [
                                'pages' => $i % 2 ? $second : $home,
                                'referrers' => 'direct',
                                'countries' => 'DE',
                                'devices' => 'mobile',
                                'browsers' => 'safari',
                            ];
                            if ($version === 3) {
                                $request = Request::create('https://example.org/'.($i % 2 ? 'articles/42' : ''), server: [
                                    'REMOTE_ADDR' => $analysis ? '8.8.8.'.($count % 5 + 1) : '8.8.8.8',
                                    'HTTP_USER_AGENT' => 'Mobile Version/17.6 Safari/604.1',
                                ]);
                                app(Measurement::class)->record($request, 'example.org', now('UTC')->toDateTimeImmutable(), $dimensions, ['article.read']);
                            } else {
                                app(DailyReports::class)->record('example.org', $day, $dimensions, $version === 2 ? ['article.read'] : []);
                            }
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
            $this->assertFalse(app(DailyReports::class)->hasSchemaConflict());
            config(['insights.schema_version' => $version === 3 ? 2 : 3]);
            $this->assertTrue(app(DailyReports::class)->hasSchemaConflict());
            config(['insights.schema_version' => $version]);
            $claims = iterator_to_array(app(DailyReports::class)->claim(10));
            $this->assertCount(1, $claims);
            $this->assertSame(40, $claims[0]['revision']);
            $this->assertSame(40, $claims[0]['payload']['views']);
            $this->assertSame(20, $claims[0]['payload']['pages'][$home]);
            $this->assertSame(20, $claims[0]['payload']['pages'][$second]);

            if ($version >= 2) {
                $this->assertSame(['article.read' => 40], $claims[0]['payload']['events']);
            }

            if ($version === 3) {
                $people = $analysis ? 5 : 1;
                $this->assertDatabaseCount('amyla_insights_visitors', $people);
                $this->assertDatabaseHas('amyla_insights_measurement', ['visitors' => $people, 'tracked_views' => 40]);
                $this->travel(1)->day();
                app(Measurement::class)->purge();
                $this->assertDatabaseEmpty('amyla_insights_visitors');
                $this->assertDatabaseEmpty('amyla_insights_measurement');
                $totals = DB::table('amyla_insights_days')->where('day', $day)->value('totals');
                $closed = json_decode($totals, true, flags: JSON_THROW_ON_ERROR)['measurement'];
                if ($analysis) {
                    $group = $closed['analysis']['segments']['direct'];
                    $this->assertSame(5, $group['visitors']);
                    $this->assertSame(5, $group['sessions']);
                    $this->assertSame(40, $group['tracked_views']);
                    $this->assertSame([now('UTC')->format('H') => 40], $group['hours']);
                    $this->assertEquals([$home => 5, $second => 5], $group['page_visitors']);
                } else {
                    $this->assertSame(['state' => 'suppressed'], $closed);
                }

                return;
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
            if ($version === 3) {
                $measurement->down();
            }
            $scope->down();
            $migration->down();
        }
    }
}
