<?php

declare(strict_types=1);

namespace Tests\Integration;

use Amyla\Insights\DeliveryRun;
use Amyla\Insights\DeliverySchedule;
use Amyla\Insights\EventOutbox;
use Amyla\Insights\TrackingEvent;
use Amyla\Insights\Transport;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Explicit loopback benchmark. Use a fresh PHP process per size and disposable databases. */
final class EventLoadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $site = getenv('AMYLA_TEST_LAB_SITE') ?: 'example.org';
        $port = filter_var(getenv('AMYLA_TEST_LAB_PORT'), FILTER_VALIDATE_INT);
        $this->assertIsInt($port);
        $this->assertNotEmpty(getenv('AMYLA_TEST_PG_PASSWORD'));
        config([
            'database.default' => 'load',
            'database.connections.load' => [
                'driver' => 'pgsql', 'host' => '127.0.0.1',
                'port' => (int) (getenv('AMYLA_TEST_PG_PORT') ?: 5432),
                'database' => 'amyla_insights_ci', 'username' => 'postgres',
                'password' => getenv('AMYLA_TEST_PG_PASSWORD'),
                'prefix' => 'load_'.bin2hex(random_bytes(4)).'_', 'prefix_indexes' => true,
            ],
            'insights.enabled' => true, 'insights.send_enabled' => true, 'insights.schema_version' => 4,
            'insights.project' => getenv('AMYLA_TEST_LAB_PROJECT') ?: 'example-site',
            'insights.sites' => [$site], 'insights.origin' => 'http://127.0.0.1:'.$port,
            'insights.token' => getenv('AMYLA_TEST_LAB_TOKEN'),
        ]);
        (require __DIR__.'/../../database/migrations/2027_01_01_000003_create_amyla_insights_events_table.php')->up();
        $this->beforeApplicationDestroyed(static fn () => Schema::dropIfExists(EventOutbox::TABLE));
    }

    public function test_idle_heartbeat_is_confirmed_by_the_receiver(): void
    {
        config(['insights.schedule' => true]);
        $site = config('insights.sites')[0];
        $offset = DeliverySchedule::offset(config('insights.project'), $site);
        $target = (intdiv(now('UTC')->getTimestamp(), 900) - 1) * 900 + $offset;
        $slot = intdiv($offset, 60);
        $this->travelTo(now('UTC')->setTimestamp($target - 21600));
        $this->pendingCommand("insights:dispatch $slot")->assertSuccessful();
        $this->assertSame($target, DeliveryRun::heartbeatAt($site, $target));
        $this->travelTo(now('UTC')->setTimestamp($target));
        $this->pendingCommand("insights:dispatch $slot")->assertSuccessful();
        $this->assertSame($target + 21600, DeliveryRun::heartbeatAt($site, $target));
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
    }

    public function test_deliver_eight_thousand_synthetic_pageviews(): void
    {
        $size = (int) getenv('AMYLA_TEST_BATCH_SIZE');
        $this->assertContains($size, [500, 1000]);
        $site = config('insights.sites')[0];
        $outbox = new EventOutbox($size);
        $at = now('UTC')->toImmutable();
        for ($i = 0; $i < 16; $i++) {
            $outbox->append($site, array_map(fn ($n) => TrackingEvent::base('pageview', $at, hash('sha256', "lab-$i-$n")) + [
                'page' => '/jobs/{slug}', 'referrer' => 'www.google.de', 'country' => 'DE',
                'browser' => 'chrome', 'major' => 159, 'device' => 'desktop', 'automated' => false,
                'campaign' => ['utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'winter'],
            ], range(1, 500)));
        }
        $transport = app(Transport::class);
        $run = new DeliveryRun([$site => now('UTC')->getTimestamp()]);
        $times = [];
        $base = memory_get_usage();
        memory_reset_peak_usage();
        $requests = intdiv(8000, $size);
        for ($i = 0; $i < $requests; $i++) {
            $start = hrtime(true);
            $this->assertTrue($outbox->send($transport, 1, [$site], run: $run));
            $times[] = (hrtime(true) - $start) / 1000000;
        }
        $peak = memory_get_peak_usage();
        $this->assertSame($requests, $transport->budget->used);
        $this->assertSame(0, $outbox->pending());
        sort($times);
        printf("\nBatch latencies in ms %s", json_encode(array_map(fn ($ms) => round($ms, 2), $times)));

        printf("\n%dx%d total=%.1f ms mean=%.1f ms p95=%.1f ms peak=%.2f MiB extra=%.2f MiB\n",
            $requests, $size, array_sum($times), array_sum($times) / $requests, $times[(int) ceil(0.95 * $requests) - 1],
            $peak / 1048576, ($peak - $base) / 1048576);
    }
}
