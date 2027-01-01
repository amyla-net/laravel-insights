<?php

declare(strict_types=1);

namespace Tests\Integration;

use Amyla\Insights\Delivery;
use Amyla\Insights\DeliveryAttempt;
use Amyla\Insights\DeliveryBudget;
use Amyla\Insights\DeliveryRun;
use Amyla\Insights\EventOutbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;

final class RedisTest extends IntegrationTestCase
{
    /** @return iterable<string, array{string}> */
    public static function clients(): iterable
    {
        yield 'Predis' => ['predis'];
        if (extension_loaded('redis')) {
            yield 'PhpRedis' => ['phpredis'];
        }
    }

    private function useRedis(string $client): void
    {
        $port = filter_var(getenv('AMYLA_TEST_REDIS_PORT'), FILTER_VALIDATE_INT);
        $this->assertIsInt($port, 'Use composer test:redis or composer test:integration.');
        $password = getenv('AMYLA_TEST_PASSWORD');
        $this->assertNotEmpty($password);
        config([
            'database.redis' => [
                'client' => $client,
                'lab' => ['host' => '127.0.0.1', 'port' => $port, 'password' => $password],
            ],
            'cache.default' => 'lab',
            'cache.stores.lab' => [
                'driver' => 'redis', 'connection' => 'lab', 'prefix' => bin2hex(random_bytes(8)).':',
            ],
        ]);
    }

    #[DataProvider('clients')]
    public function test_a_quiet_site_sends_one_heartbeat_after_six_hours_and_restarts_the_timer(string $client): void
    {
        $this->useRedis($client);
        if (getenv('AMYLA_TEST_DB_DRIVER') !== 'sqlite') {
            $this->connectDatabase();
        }
        (require __DIR__.'/../../database/migrations/2027_01_01_000003_create_amyla_insights_events_table.php')->up();
        config([
            'insights.enabled' => true, 'insights.send_enabled' => true, 'insights.schedule' => true,
            'insights.schema_version' => 4, 'insights.token' => 'web_'.str_repeat('c', 64),
        ]);
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response(['heartbeat' => true]));
        Sleep::fake(syncWithCarbon: true);

        $this->travelTo('2027-01-01 10:01:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        $this->travelTo('2027-01-01 15:46:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        Sleep::assertNeverSlept();
        Http::assertNothingSent();

        $this->travelTo('2027-01-01 16:01:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        Http::assertSentCount(1);
        $request = Http::recorded()[0][0];
        $this->assertSame('example.org', $request['site']);
        $this->assertSame([], $request['events']);
        $this->assertTrue($request['meta']['heartbeat']);
        $this->assertSame('2027-01-01T16:01:48.000000Z', $request['meta']['sent_at']);
        $this->assertSame(strtotime('2027-01-01 22:01:48 UTC'), DeliveryRun::heartbeatAt('example.org', now()->getTimestamp()));
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
    }

    #[DataProvider('clients')]
    public function test_separate_connections_share_the_rolling_budget_and_retry_deadline(string $client): void
    {
        $this->useRedis($client);
        $this->freezeSecond();
        $budget = new DeliveryBudget;
        for ($i = 0; $i < 19; $i++) {
            $this->assertTrue($budget->take());
        }
        (new DeliveryAttempt(Delivery::Retry, 120))->deferProject();

        // A worker holding the project lock must keep the last slot until it releases it.
        $lock = Cache::lock('amyla:insights:requests:'.app()->environment().':'.config('insights.project').':lock', 30);
        $this->assertTrue($lock->get());
        try {
            Cache::forgetDriver('lab');
            app('redis')->purge('lab');
            $other = new DeliveryBudget;
            $this->assertFalse($other->take());
        } finally {
            $lock->release();
        }
        $this->assertTrue($other->take());
        $this->assertFalse($other->take());
        $this->assertSame(now()->getTimestamp() + 120, DeliveryAttempt::pausedUntil());
        $this->travel(60)->seconds();
        $this->assertTrue($other->take());
        $this->assertTrue(DeliveryAttempt::paused());
        $this->travel(60)->seconds();
        $this->assertFalse(DeliveryAttempt::paused());
    }
}
