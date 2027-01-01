<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\EventOutbox;
use Amyla\Insights\Http\Middleware\TrackPageview;
use Amyla\Insights\Insights;
use Amyla\Insights\TrackingEvent;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\DatabaseTestCase;

/** @phpstan-import-type Event from TrackingEvent */
final class PaymentsTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-03 10:00:00 UTC');
        (require __DIR__.'/../../database/migrations/2027_01_01_000003_create_amyla_insights_events_table.php')->up();
        config([
            'insights.schema_version' => 4,
            'insights.commerce_since' => ['example.org' => '2027-01-01'],
            'insights.send_enabled' => true,
            'insights.token' => 'web_'.str_repeat('c', 64),
        ]);
    }

    /** @return list<Event> */
    private function events(): array
    {
        return DB::table(EventOutbox::TABLE)->orderBy('id')->pluck('payload')
            ->map(fn ($data) => json_decode($data, true, flags: JSON_THROW_ON_ERROR))->all();
    }

    public function test_one_cent_and_each_partial_refund_have_their_own_identity_and_time(): void
    {
        $at = new DateTimeImmutable('2027-01-02T00:01:02.345678+02:00');
        $this->assertTrue(Insights::revenue('order.paid', 1, 'EUR', 'example.org', $at));
        $this->assertTrue(Insights::revenue('order.refunded', 23, 'EUR', 'example.org'));
        $this->assertTrue(Insights::revenue('order.refunded', 23, 'EUR', 'example.org'));
        Insights::recordEvent('order.paid', 'example.org');
        $events = $this->events();
        $this->assertSame(['payment', 'payment', 'payment', 'event'], array_column($events, 'type'));
        $this->assertSame([1, 23, 23], array_column($events, 'amount_minor'));
        $this->assertCount(4, array_unique(array_column($events, 'id')));
        $this->assertNull($events[0]['visitor']);
        $this->assertSame('2027-01-01T22:01:02.345678Z', $events[0]['at']);
        $this->assertSame('EUR', $events[0]['currency']);
        $this->assertFalse(TrackingEvent::valid($events[0] + ['order_id' => 'private']));
        $this->assertDatabaseCount('amyla_insights_days', 0);
    }

    public function test_unconfirmed_delivery_reuses_the_original_id_even_when_new_capture_is_paused_for_the_site(): void
    {
        $this->assertTrue(Insights::revenue('order.refunded', 100, 'EUR', 'example.org'));
        $event = $this->events()[0];
        Http::fakeSequence()->pushStatus(503)->push(['acknowledged' => [$event['id']]]);
        $this->pendingCommand('insights:send')->assertFailed();
        $this->travel(2)->minutes();
        config(['insights.commerce_since' => []]);
        $this->pendingCommand('insights:send')->assertSuccessful();
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame([$event], $request['events']);
        }
    }

    public function test_rollback_removes_the_payment_with_the_application_change(): void
    {
        DB::beginTransaction();
        $this->assertTrue(Insights::revenue('order.paid', 999, 'EUR', 'example.org'));
        $this->assertDatabaseCount(EventOutbox::TABLE, 1);
        DB::rollBack();
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
    }

    public function test_capture_requires_opt_in_a_valid_utc_time_and_integer_euro_cents(): void
    {
        foreach ([null, false, 1.0, '1', 0, -1, 1_000_000_000_001] as $amount) {
            $this->assertFalse(Insights::revenue('order.paid', $amount, 'EUR', 'example.org'));
        }
        foreach (['2027-01-01T00:59:59+01:00', '2027-01-04T00:00:00Z'] as $date) {
            $this->assertFalse(Insights::revenue('order.paid', 1, 'EUR', 'example.org', new DateTimeImmutable($date)));
        }
        $this->assertFalse(Insights::revenue('order.paid', 1, 'EUR', 'example.com'));
        $this->assertFalse(Insights::revenue('order.paid', 1, 'USD', 'example.org'));
        $this->assertFalse(Insights::revenue('other', 1, 'EUR', 'example.org'));
        config(['insights.schema_version' => 2]);
        $this->assertFalse(Insights::revenue('order.paid', 1, 'EUR', 'example.org'));
        config(['insights.schema_version' => 4, 'insights.commerce_since' => ['example.org' => '2026-02-29']]);
        $this->assertFalse(Insights::revenue('order.paid', 1, 'EUR', 'example.org'));
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
    }

    public function test_http_payment_observes_request_scope_and_keeps_plain_actions_separate(): void
    {
        config(['app.key' => 'synthetic-test-key']);
        Route::get('/payment', function () {
            Insights::event('order.paid');

            return Insights::revenue('order.paid', 1, 'EUR', 'example.org') ? 'yes' : 'no';
        })->middleware(TrackPageview::class);
        $this->get('https://example.org/payment', ['DNT' => '1'])->assertSee('no');
        $this->get('https://example.com/payment')->assertSee('no');
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->get('https://example.org/payment')->assertSee('yes');
        $events = $this->events();
        $this->assertSame(['pageview', 'event', 'payment', 'pageview', 'event'], array_column($events, 'type'));
        $this->assertNotNull($events[2]['visitor']);
        $this->assertSame($events[2]['visitor'], $events[3]['visitor']);
    }
}
