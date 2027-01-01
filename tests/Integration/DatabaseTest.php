<?php

declare(strict_types=1);

namespace Tests\Integration;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\Delivery;
use Amyla\Insights\DeliveryBudget;
use Amyla\Insights\EventOutbox;
use Amyla\Insights\Insights;
use Amyla\Insights\Transport;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

final class DatabaseTest extends IntegrationTestCase
{
    /** @return iterable<string, array{int, string, string}> */
    public static function protocols(): iterable
    {
        yield 'individual' => [4, '', ''];
        yield 'legacy' => [1, 'home', 'contact'];
        yield 'dynamic' => [2, 'home /', 'articles.show /articles/{post}'];
    }

    private function connect(int $version): void
    {
        $this->connectDatabase();
        config([
            'database.connections.competitor' => config('database.connections.lab'),
            'insights.enabled' => true,
            'insights.schema_version' => $version,
            'insights.legacy_project' => 'example-site',
        ]);
    }

    /** Insert a deterministic interleaving between candidate selection and the lease write. */
    private function competeOnce(callable $otherWorker): void
    {
        $ran = false;
        $lease = DB::connection('lab')->getQueryGrammar()->wrap('lease');
        DB::connection('lab')->beforeExecuting(function ($sql) use ($otherWorker, &$ran, $lease): void {
            if ($ran || ! str_starts_with($sql, 'update ') || ! str_contains($sql, $lease)) {
                return;
            }
            $ran = true;
            DB::setDefaultConnection('competitor');
            try {
                $otherWorker();
            } finally {
                DB::setDefaultConnection('lab');
            }
        });
    }

    public function test_project_scope_upgrade_and_rollback_preserve_the_original_day(): void
    {
        $this->connect(2);
        $table = 'amyla_insights_days';
        $create = require __DIR__.'/../../database/migrations/2026_12_26_000001_create_amyla_insights_days_table.php';
        $scope = require __DIR__.'/../../database/migrations/2026_12_26_000002_scope_amyla_insights_days_by_project.php';
        $create->up();
        try {
            DB::table($table)->insert([
                'environment' => 'local', 'site' => 'example.org', 'day' => '2026-03-01',
                'totals' => '{"views":3}', 'revision' => 3, 'acknowledged' => 1,
                'failures' => 2, 'available_at' => 12345,
            ]);
            $before = (array) DB::table($table)->sole();
            $scope->up();
            $this->assertSame($before + ['project' => 'example-site'], (array) DB::table($table)->sole());
            $scope->down();
            $this->assertSame($before, (array) DB::table($table)->sole());
        } finally {
            $create->down();
        }
    }

    public function test_a_competing_group_claim_cannot_undo_an_acknowledgement_or_a_backoff(): void
    {
        $this->connect(2);
        $this->freezeTime();
        $migration = require __DIR__.'/../../database/migrations/2026_12_26_000001_create_amyla_insights_days_table.php';
        $scope = require __DIR__.'/../../database/migrations/2026_12_26_000002_scope_amyla_insights_days_by_project.php';
        $migration->up();
        $scope->up();
        try {
            $reports = app(DailyReports::class);
            $visit = fn () => Insights::recordEvent('signup', 'example.org');
            $claims = fn () => iterator_to_array($reports->claim(1, sites: ['example.org']));
            $visit();
            $this->competeOnce(function () use ($claims, $reports, $visit): void {
                $visit();
                $other = $claims()[0];
                $this->assertSame(2, $other['revision']);
                $this->assertSame($other['revision'], $other['payload']['events']['signup'] ?? null);
                $visit();
                $reports->settle($other, Delivery::Accepted);
            });
            $this->assertSame([], $claims());
            $this->assertDatabaseHas('amyla_insights_days', ['acknowledged' => 2, 'revision' => 3]);
            $this->competeOnce(function () use ($claims, $reports): void {
                $reports->settle($claims()[0], Delivery::Retry, 600);
            });
            $this->assertSame([], $claims());
            $this->assertDatabaseHas('amyla_insights_days', ['acknowledged' => 2, 'failures' => 1]);
            $this->travel(631)->seconds();
            $this->assertSame(3, $claims()[0]['payload']['events']['signup'] ?? null);
        } finally {
            $scope->down();
            $migration->down();
        }
    }

    public function test_competing_event_senders_only_send_the_original_id_once_and_keep_a_concurrent_insert(): void
    {
        $this->connect(4);
        $this->freezeTime();
        config(['insights.send_enabled' => true, 'insights.token' => 'web_'.str_repeat('c', 64)]);
        $events = require __DIR__.'/../../database/migrations/2027_01_01_000003_create_amyla_insights_events_table.php';
        $events->up();
        try {
            Insights::recordEvent('first', 'example.org');
            $this->travel(90)->seconds();
            $send = fn () => app(EventOutbox::class)->send(app(Transport::class), 1, ['example.org']);
            $this->competeOnce(function () use ($send): void {
                $this->assertTrue($send());
            });
            Http::fake(function ($request) {
                Insights::recordEvent('second', 'example.org');

                return Http::response(['acknowledged' => array_column($request['events'], 'id')]);
            });
            $this->assertTrue($send());
            Http::assertSentCount(1);
            $meta = Http::recorded()->sole()[0]['meta'];
            $this->assertSame(1, $meta['pending_before']);
            $this->assertSame(0, $meta['retry_pending']);
            $this->assertSame(90, $meta['oldest_pending_age_seconds']);
            $this->assertDatabaseCount(EventOutbox::TABLE, 1);
            $remaining = json_decode(DB::table(EventOutbox::TABLE)->value('payload'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('second', $remaining['name']);
        } finally {
            // Drop only the randomly prefixed fixture on the disposable connection.
            DB::connection('lab')->getSchemaBuilder()->drop(EventOutbox::TABLE);
        }
    }

    public function test_parallel_senders_share_the_last_project_request_and_release_unsent_events(): void
    {
        $this->connect(4);
        $this->freezeTime();
        $sites = ['a.example.org', 'b.example.org', 'c.example.org', 'd.example.org'];
        config([
            'insights.sites' => $sites, 'insights.send_enabled' => true, 'insights.token' => 'web_'.str_repeat('c', 64),
            'cache.default' => 'shared',
            'cache.stores.shared' => ['driver' => 'database', 'connection' => 'lab', 'table' => 'cache'],
        ]);
        (require __DIR__.'/../../database/migrations/2027_01_01_000003_create_amyla_insights_events_table.php')->up();
        $schema = DB::connection('lab')->getSchemaBuilder();
        $schema->create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value');
            $table->integer('expiration');
        });
        $schema->create('cache_locks', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration');
        });
        try {
            foreach ($sites as $site) {
                Insights::recordEvent('purchase', $site);
            }
            $budget = new DeliveryBudget;
            for ($i = 0; $i < 19; $i++) {
                $this->assertTrue($budget->take());
            }
            Http::fake(fn ($r) => Http::response(['acknowledged' => array_column($r['events'], 'id')]));
            Cache::forgetDriver('shared');
            DB::purge('lab');
            $children = [];
            foreach ($sites as $site) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    try {
                        exit(app(EventOutbox::class)->send(app(Transport::class), 1, [$site]) ? 0 : 1);
                    } catch (\Throwable) {
                        exit(1);
                    }
                }
                $this->assertGreaterThan(0, $pid);
                $children[] = $pid;
            }
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
                $this->assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0);
            }
            $this->assertDatabaseCount(EventOutbox::TABLE, 3);
            $this->assertSame(3, DB::table(EventOutbox::TABLE)->whereNull('lease')->where('available_at', 0)->where('failures', 0)->count());
            $this->travel(60)->seconds();
            $this->pendingCommand('insights:send')->assertSuccessful();
            Http::assertSentCount(3);
            $this->assertDatabaseCount(EventOutbox::TABLE, 0);
        } finally {
            $schema = DB::connection('lab')->getSchemaBuilder();
            $schema->drop('cache_locks');
            $schema->drop('cache');
            $schema->drop(EventOutbox::TABLE);
        }
    }

    #[DataProvider('protocols')]
    public function test_parallel_writers_retain_every_observation(int $version, string $home, string $second): void
    {
        $this->connect($version);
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
            $store = $version === 4 ? app(EventOutbox::class) : app(DailyReports::class);
            $this->assertSame(['example.org' => 0], $store->pendingSites(['example.org'], now('UTC')->getTimestamp()));
            if ($version === 4) {
                $this->assertTrue(DB::connection('lab')->getSchemaBuilder()->hasIndex(EventOutbox::TABLE, DB::getTablePrefix().'insights_events_due'));
                $this->assertDatabaseCount(EventOutbox::TABLE, 40);
                $this->assertSame(40, DB::table(EventOutbox::TABLE)->distinct()->count('event_id'));

                return;
            }
            $claims = iterator_to_array(app(DailyReports::class)->claim(10));
            $this->assertCount(1, $claims);
            $this->assertSame(40, $claims[0]['revision']);
            $payload = $claims[0]['payload'];
            $this->assertTrue(Contract::valid($payload));
            $this->assertSame($version, $payload['schema_version']);
            $this->assertSame(40, $payload['views']);
            $this->assertSame(20, $payload['pages'][$home]);
            $this->assertSame(20, $payload['pages'][$second]);

            if ($payload['schema_version'] === 2) {
                $this->assertSame(['article.read' => 40], $payload['events']);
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
