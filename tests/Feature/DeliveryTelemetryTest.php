<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\DeliveryBudget;
use Amyla\Insights\DeliveryRun;
use Amyla\Insights\EventOutbox;
use Amyla\Insights\TrackingEvent;
use Amyla\Insights\Transport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\DatabaseTestCase;

final class DeliveryTelemetryTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require __DIR__.'/../../database/migrations/2027_01_01_000003_create_amyla_insights_events_table.php')->up();
        config([
            'insights.schema_version' => 4, 'insights.schedule' => true,
            'insights.send_enabled' => true, 'insights.token' => 'web_'.str_repeat('c', 64),
        ]);
        Http::preventStrayRequests();
        Sleep::fake(syncWithCarbon: true);
        $this->travelTo('2027-01-01 10:01:00 UTC');
    }

    /** @return list<string> Event IDs in insertion order. */
    private function append(int $count, string $site = 'example.org'): array
    {
        $at = now('UTC')->toImmutable();
        $events = array_map(fn () => TrackingEvent::action('purchase', $at), range(1, $count));
        app(EventOutbox::class)->append($site, $events);

        return array_column($events, 'id');
    }

    #[TestWith(['1798819308', 1798819308])]
    #[TestWith(['1e3', PHP_INT_MAX])]
    #[TestWith(['invalid', PHP_INT_MAX])]
    #[TestWith([false, PHP_INT_MAX])]
    public function test_heartbeat_accepts_decimal_timestamps_from_redis_and_ignores_invalid_values(mixed $cached, int $expected): void
    {
        Cache::expects('get')->andReturn($cached);

        $this->assertSame($expected, DeliveryRun::heartbeatAt('example.org', now()->getTimestamp()));
    }

    public function test_heartbeat_waits_six_hours_and_obeys_the_site_slot_even_with_http_latency(): void
    {
        Http::fake(function () {
            $this->travel(3)->seconds();

            return Http::response(['heartbeat' => true]);
        });
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        $this->travelTo('2027-01-01 15:46:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        Sleep::assertNeverSlept();
        Http::assertNothingSent();
        foreach (['16:01', '22:01'] as $time) {
            $this->travelTo("2027-01-01 $time:00 UTC");
            $this->pendingCommand('insights:send')->assertSuccessful();
            $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
            $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        }
        Http::assertSentCount(2);
        [$first, $second] = Http::recorded()->map(fn ($pair) => $pair[0]->data())->all();
        $this->assertSame('example.org', $first['site']);
        $this->assertSame([], $first['events']);
        $this->assertTrue($first['meta']['heartbeat']);
        $this->assertSame('2027-01-01T16:01:48.000000Z', $first['meta']['scheduled_at']);
        $this->assertSame('2027-01-01T22:01:48.000000Z', $second['meta']['sent_at']);
        $this->assertSame(0, $first['meta']['pending_before']);
        $this->assertSame(0, $second['meta']['previous_run']['acknowledged_events']);
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
    }

    public function test_one_run_per_site_reports_backlog_and_data_resets_the_quiet_timer(): void
    {
        Http::fake(fn ($r) => Http::response(['acknowledged' => array_column($r['events'], 'id')]));
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        $this->travelTo('2027-01-01 16:00:00 UTC');
        $this->append(1001);
        $this->append(3, 'example.com');
        $this->travelTo('2027-01-01 16:01:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        $this->travelTo('2027-01-01 21:46:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        Http::assertSentCount(2);
        [$one, $two] = Http::recorded()->map(fn ($pair) => $pair[0]['meta'])->all();
        $this->assertTrue(Str::isUuid($one['run_id'], 4));
        $this->assertSame($one['run_id'], $two['run_id']);
        $this->assertFalse($one['heartbeat']);
        $this->assertSame([1001, 1, 108, 2], [$one['pending_before'], $two['pending_before'], $one['oldest_pending_age_seconds'], $two['batch_number']]);
        $this->assertArrayNotHasKey('previous_run', $two);
        $this->assertEqualsCanonicalizing(['package_version', 'run_id', 'scheduled_at', 'sent_at', 'batch_number', 'pending_before', 'retry_pending', 'oldest_pending_age_seconds', 'heartbeat'], array_keys($one));
        $this->append(1);
        $this->travelTo('2027-01-01 22:01:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        $three = Http::recorded()[2][0]['meta'];
        $this->assertNotSame($one['run_id'], $three['run_id']);
        $this->assertSame(2, $three['previous_run']['requests']);
        $this->assertSame(1001, $three['previous_run']['acknowledged_events']);
        $this->assertSame(0, $three['previous_run']['failed_requests']);
        $this->assertDatabaseCount(EventOutbox::TABLE, 3);
    }

    public function test_heartbeat_never_bypasses_pending_rows_or_disabled_delivery_or_budget(): void
    {
        Http::fake(fn () => Http::response(['heartbeat' => true]));
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        $this->travelTo('2027-01-01 16:01:00 UTC');
        config(['insights.send_enabled' => false]);
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        config(['insights.send_enabled' => true]);
        $this->append(1);
        DB::table(EventOutbox::TABLE)->update(['available_at' => now()->addHour()->getTimestamp()]);
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        Http::assertNothingSent();
        DB::table(EventOutbox::TABLE)->delete();
        $this->travelTo('2027-01-01 16:16:00 UTC');
        $budget = new DeliveryBudget;
        for ($i = 0; $i < 20; $i++) {
            $this->assertTrue($budget->take());
        }
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        Http::assertNothingSent();
        $this->travelTo('2027-01-01 16:31:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_failed_heartbeat_needs_explicit_confirmation_and_respects_project_backoff(): void
    {
        Http::fakeSequence()->push([], 429, ['Retry-After' => '1200'])->push(['acknowledged' => []])->push(['heartbeat' => true]);
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        $this->travelTo('2027-01-01 16:01:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertFailed();
        $this->travelTo('2027-01-01 16:16:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        Http::assertSentCount(1);
        $this->travelTo('2027-01-01 16:31:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertFailed();
        $this->travelTo('2027-01-01 16:46:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        Http::assertSentCount(3);
        $this->assertSame(1, Http::recorded()[2][0]['meta']['previous_run']['failed_requests']);
    }

    public function test_big_events_split_before_the_full_body_exceeds_512_kib_without_penalizing_the_tail(): void
    {
        $at = now('UTC')->toImmutable();
        $events = array_map(fn () => TrackingEvent::base('pageview', $at, str_repeat('a', 64)) + [
            'page' => '/jobs/{slug}', 'referrer' => 'direct', 'country' => 'DE', 'device' => 'mobile',
            'browser' => 'safari', 'major' => 18, 'automated' => false,
            'campaign' => array_fill_keys(TrackingEvent::TAGS, str_repeat('a', 64)),
        ], range(1, 1000));
        app(EventOutbox::class)->append('example.org', $events);
        Http::fake(fn ($r) => Http::response(['acknowledged' => array_column($r['events'], 'id')]));
        $this->assertSame([], app(Transport::class)->sendEvents('example.org', $events));
        Http::assertNothingSent();
        $this->pendingCommand('insights:send --limit=1')->assertSuccessful();
        $first = Http::recorded()[0][0];
        $this->assertLessThanOrEqual(524288, strlen($first->body()));
        $this->assertGreaterThan(524288, strlen($first->body()) + strlen(json_encode($events[0], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) + 1);
        $this->assertSame(1000 - count($first['events']), DB::table(EventOutbox::TABLE)->whereNull('lease')->where('available_at', 0)->where('failures', 0)->count());
        $this->pendingCommand('insights:send')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertSame(array_column($events, 'id'), Http::recorded()->flatMap(fn ($pair) => array_column($pair[0]['events'], 'id'))->all());
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
    }

    #[TestWith([409])]
    #[TestWith([413])]
    #[TestWith([422])]
    public function test_rejected_batches_are_bisected_across_runs_and_only_the_problem_event_remains(int $status): void
    {
        $ids = $this->append(8);
        Http::fake(fn ($r) => in_array($ids[2], array_column($r['events'], 'id'), true)
            ? Http::response([], $status)
            : Http::response(['acknowledged' => array_column($r['events'], 'id')]));
        $this->pendingCommand('insights:send --limit=1')->assertFailed();
        Http::assertSentCount(1);
        $this->pendingCommand('insights:send')->assertFailed();
        $this->assertSame(4, count(Http::recorded()[1][0]['events']));
        $this->assertSame(8, Http::recorded()[1][0]['meta']['retry_pending']);
        $this->assertSame([$ids[2]], DB::table(EventOutbox::TABLE)->pluck('event_id')->all());
        Http::assertSentCount(7);
    }

    public function test_a_scheduled_run_isolates_one_rejection_and_sends_the_other_halves_in_the_same_slot(): void
    {
        $ids = $this->append(64);
        Http::fake(fn ($r) => in_array($ids[0], array_column($r['events'], 'id'), true)
            ? Http::response([], 422)
            : Http::response(['acknowledged' => array_column($r['events'], 'id')]));
        $this->pendingCommand('insights:dispatch 1')->assertFailed();
        Http::assertSentCount(13);
        $this->assertSame([$ids[0]], DB::table(EventOutbox::TABLE)->pluck('event_id')->all());
        $this->assertGreaterThan(now()->getTimestamp(), DB::table(EventOutbox::TABLE)->value('available_at'));
    }

    #[TestWith([429])]
    #[TestWith([503])]
    public function test_transient_failures_do_not_fragment_batches(int $status): void
    {
        $ids = $this->append(500);
        Http::fakeSequence()->push([], $status)->push([], $status)->push(['acknowledged' => $ids]);
        foreach (['10:01', '10:16'] as $time) {
            $this->travelTo("2027-01-01 $time:00 UTC");
            $this->pendingCommand('insights:dispatch 1')->assertFailed();
        }
        $this->travelTo('2027-01-01 10:31:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        Http::assertSentCount(3);
        $this->assertSame($ids, array_column(Http::recorded()[2][0]['events'], 'id'));
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
    }
}
