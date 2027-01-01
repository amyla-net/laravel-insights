<?php

declare(strict_types=1);

namespace Tests\Integration;

use Amyla\Insights\Delivery;
use Amyla\Insights\EventOutbox;
use Amyla\Insights\Http\Middleware\TrackPageview;
use Amyla\Insights\Insights;
use Amyla\Insights\Transport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\DatabaseTestCase;

/** Explicitly run against an isolated loopback receiver with a synthetic site. */
final class EventLabTest extends DatabaseTestCase
{
    private function lab(): string
    {
        $site = getenv('AMYLA_TEST_LAB_SITE') ?: 'example.org';
        $port = filter_var(getenv('AMYLA_TEST_LAB_PORT'), FILTER_VALIDATE_INT);
        $this->assertIsInt($port);
        config([
            'app.key' => 'example-lab-key',
            'insights.schema_version' => 4,
            'insights.project' => getenv('AMYLA_TEST_LAB_PROJECT') ?: 'example-site',
            'insights.sites' => [$site],
            'insights.send_enabled' => true,
            'insights.origin' => 'http://127.0.0.1:'.$port,
            'insights.token' => getenv('AMYLA_TEST_LAB_TOKEN'),
        ]);
        (require __DIR__.'/../../database/migrations/2027_01_01_000003_create_amyla_insights_events_table.php')->up();

        return $site;
    }

    public function test_a_one_cent_payment_and_two_partial_refunds_reach_the_lab(): void
    {
        $site = $this->lab();
        config(['insights.commerce_since' => [$site => now('UTC')->toDateString()]]);
        $this->assertTrue(Insights::revenue('order.paid', 1, 'EUR', $site));
        $this->assertTrue(Insights::revenue('order.refunded', 23, 'EUR', $site));
        $this->assertTrue(Insights::revenue('order.refunded', 23, 'EUR', $site));
        $this->assertDatabaseCount(EventOutbox::TABLE, 3);
        $this->pendingCommand('insights:send')->assertSuccessful();
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
    }

    public function test_one_pageview_survives_an_ambiguous_delivery(): void
    {
        $site = $this->lab();
        $transport = app(Transport::class);
        $this->assertSame(Delivery::Accepted, $transport->check($site));
        Route::get('/article/{slug}', fn () => 'OK')->middleware(TrackPageview::class);
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->get("https://$site/article/test?utm_source=news", ['User-Agent' => 'Mozilla/5.0 (iPad) Version/18.0 Safari/604.1'])
            ->assertOk();
        $this->assertDatabaseCount(EventOutbox::TABLE, 1);
        $event = json_decode(DB::table(EventOutbox::TABLE)->value('payload'), true, flags: JSON_THROW_ON_ERROR);
        // Model a crash after the HTTP reply and before local settlement.
        $this->assertSame([$event['id']], $transport->sendEvents($site, [$event]));
        $this->assertSame([], $transport->sendEvents($site, [array_replace($event, ['country' => 'FR'])]));
        $this->pendingCommand('insights:send')->assertSuccessful();
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
    }
}
