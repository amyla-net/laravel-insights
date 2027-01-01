<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\DailyReports;
use Amyla\Insights\EventOutbox;
use Amyla\Insights\Http\Middleware\TrackPageview;
use Amyla\Insights\Insights;
use Amyla\Insights\TrackingEvent;
use Amyla\Insights\Transport;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request as IncomingRequest;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\DatabaseTestCase;

/**
 * @phpstan-type Headers array<string, string|list<string>>
 */
final class IndividualEventsTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require __DIR__.'/../../database/migrations/2027_01_01_000003_create_amyla_insights_events_table.php')->up();
        config([
            'app.key' => 'example-application-key',
            'insights.schema_version' => 4,
            'insights.send_enabled' => true,
            'insights.token' => 'web_'.str_repeat('c', 64),
        ]);
        Http::preventStrayRequests();
        Route::get('/article/{slug}', fn () => 'OK')->middleware(TrackPageview::class);
    }

    private function appendEvents(string $site, int $count): void
    {
        $at = now('UTC')->toImmutable();
        app(EventOutbox::class)->append($site, array_map(fn () => TrackingEvent::action('purchase', $at), range(1, $count)));
    }

    public function test_a_single_pageview_reaches_the_receiver_without_any_minimum(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->get('https://example.org/article/private?utm_source=news&utm_content=one&utm_term=person@example.net&secret=abc', [
                'User-Agent' => 'Mozilla/5.0 (iPad) Version/18.0 Safari/604.1',
                'Referer' => 'https://search.example.org/secret?q=abc',
            ])->assertOk();
        $this->assertDatabaseCount(EventOutbox::TABLE, 1);
        $event = $this->storedEvents()[0];
        $this->assertSame('pageview', $event['type']);
        $this->assertIsString($event['visitor']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $event['visitor']);
        $this->assertSame('/article/{slug}', $event['page']);
        $this->assertSame(['utm_source' => 'news', 'utm_content' => 'one'], $event['campaign'] ?? null);
        $this->assertSame(['tablet', 'safari', 18, false], [$event['device'], $event['browser'], $event['major'], $event['automated']]);
        $this->assertDoesNotMatchRegularExpression('/private|Mozilla|8\.8\.8\.8|person|secret/', json_encode($event, JSON_THROW_ON_ERROR));
        $this->assertDatabaseCount('amyla_insights_days', 0);
        $this->pendingCommand('insights:status')->expectsOutputToContain('Pending events: 1')->assertSuccessful();
        Http::fake(fn () => Http::response(['acknowledged' => [$event['id']]]));
        $this->pendingCommand('insights:send')->assertSuccessful();
        Http::assertSent(fn (Request $request) => $request->url() === 'http://127.0.0.1:8001/api/v4/apps/example-site/analytics/events'
            && $request['meta']['heartbeat'] === false
            && ! isset($request['meta']['scheduled_at'])
            && array_diff_key($request->data(), ['meta' => true]) === ['schema_version' => 4, 'site' => 'example.org', 'events' => [$event]]);
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
    }

    public function test_repeated_actions_keep_their_own_time_even_across_midnight(): void
    {
        Date::setTestNow('2027-01-01 23:59:59.123456 UTC');
        Route::get('/actions', function () {
            Insights::event('signup');
            $this->travel(2)->seconds();
            Insights::event('signup');

            return 'OK';
        })->middleware(TrackPageview::class);
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.4.4'])->get('https://example.org/actions')->assertOk();
        [$view, $first, $second] = $this->storedEvents();
        $this->assertSame('pageview', $view['type']);
        $this->assertSame('event', $first['type']);
        $this->assertSame('event', $second['type']);
        $this->assertSame('signup', $first['name']);
        $this->assertSame($first['name'], $second['name']);
        $this->assertNotSame($first['id'], $second['id']);
        $this->assertSame('2027-01-01T23:59:59.123456Z', $first['at']);
        $this->assertSame('2027-01-02T00:00:01.123456Z', $second['at']);
        $this->assertNotSame($first['visitor'], $second['visitor']);
        $this->assertSame($first['visitor'], $view['visitor']);
    }

    public function test_unknown_visitors_and_bot_hints_keep_the_observation_and_respect_opt_out(): void
    {
        $url = 'https://example.org/article/a?utm_source=a&utm_source=b';
        $this->get($url, ['User-Agent' => 'bot'])->assertOk();
        $this->get($url, ['DNT' => '1']);
        $this->get($url, ['Sec-GPC' => '1']);
        config(['insights.enabled' => false]);
        $this->get($url);
        $this->assertDatabaseCount(EventOutbox::TABLE, 1);
        $event = $this->storedEvents()[0];
        $this->assertSame('pageview', $event['type']);
        $this->assertNull($event['visitor']);
        $this->assertTrue($event['automated']);
        $this->assertArrayNotHasKey('campaign', $event);
    }

    /** @return iterable<string, array{string, Headers, string|null}> */
    public static function visitorAddresses(): iterable
    {
        $proxy = '10.1.1.1';
        $ipv4 = '8.8.8.8';
        $ipv6 = '2606:4700:4700::1111';
        $forwarded = ['X-Forwarded-For' => $ipv4];

        yield 'direct' => [$ipv4, [], $ipv4];
        yield 'trusted IPv4' => [$proxy, $forwarded, $ipv4];
        yield 'trusted IPv6' => [$proxy, ['X-Forwarded-For' => $ipv6], $ipv6];
        yield 'matching headers' => [$proxy, $forwarded + [
            'CF-Connecting-IP' => $ipv4, 'True-Client-IP' => $ipv4, 'X-Real-IP' => $ipv4,
        ], $ipv4];
        yield 'untrusted proxy' => ['9.9.9.9', $forwarded, null];
        yield 'missing forwarding header' => [$proxy, [], null];
        yield 'Forwarded only' => [$proxy, ['Forwarded' => 'for='.$ipv4], null];
        yield 'duplicate headers' => [$proxy, ['X-Forwarded-For' => [$ipv4, $ipv4]], null];
        yield 'multiple addresses' => [$proxy, ['X-Forwarded-For' => $ipv4.', 9.9.9.9'], null];
        foreach (['CF-Connecting-IP', 'True-Client-IP', 'X-Real-IP'] as $name) {
            yield 'conflicting '.$name => [$proxy, $forwarded + [$name => '9.9.9.9'], null];
        }
        yield 'conflicting Forwarded' => [$proxy, $forwarded + ['Forwarded' => 'for=9.9.9.9'], null];
        yield 'untrusted identity header' => [$ipv4, ['X-Real-IP' => $ipv4], null];
        yield 'private address' => [$proxy, ['X-Forwarded-For' => '10.1.2.3'], null];
        yield 'IPv6 loopback' => [$proxy, ['X-Forwarded-For' => '::1'], null];
        yield 'invalid peer' => ['invalid', [], null];
    }

    /** @param  Headers  $headers */
    #[DataProvider('visitorAddresses')]
    public function test_proxy_metadata_only_affects_the_visitor_key(string $peer, array $headers, ?string $client): void
    {
        $this->freezeTime();
        Route::get('/visit', static function () {
            Insights::event('confirmed');

            return 'OK';
        })->middleware([TrustProxies::class, TrackPageview::class]);

        $proxies = IncomingRequest::getTrustedProxies();
        $trustedHeaders = $this->trustedHeaderSet();
        try {
            TrustProxies::at(['10.1.1.1']);
            TrustProxies::withHeaders(IncomingRequest::HEADER_X_FORWARDED_FOR);
            $this->withServerVariables(['REMOTE_ADDR' => $peer])->get('https://example.org/visit', $headers)->assertOk();
            $events = $this->storedEvents();
            $this->assertCount(2, $events);
            $this->assertSame('pageview', $events[0]['type']);
            $this->assertSame('event', $events[1]['type']);
            $this->assertSame('confirmed', $events[1]['name']);
            $this->assertSame($events[0]['visitor'], $events[1]['visitor']);

            if ($client === null) {
                $this->assertNull($events[0]['visitor']);

                return;
            }

            // A trusted proxy must yield the same key as the client connecting directly.
            $this->assertIsString($events[0]['visitor']);
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $events[0]['visitor']);
            $this->withServerVariables(['REMOTE_ADDR' => $client])->get('https://example.org/article/test')->assertOk();
            $this->assertSame($this->storedEvents()[2]['visitor'], $events[0]['visitor']);
        } finally {
            TrustProxies::flushState();
            IncomingRequest::setTrustedProxies($proxies, $trustedHeaders);
        }
    }

    public function test_only_distinct_acknowledged_ids_from_the_leased_batch_are_removed(): void
    {
        Insights::recordEvent('order.paid', 'example.org');
        Insights::recordEvent('order.paid', 'example.org');
        [$first, $second] = array_column($this->storedEvents(), 'id');
        Http::fakeSequence()
            ->push(['acknowledged' => [$first, 'unknown']])
            ->push(['acknowledged' => [$first]])
            ->push(['status' => 'accepted'])
            ->push(['acknowledged' => [$second, $second]])
            ->push(['acknowledged' => [$second]], 409)
            ->push(['acknowledged' => [$second]]);
        foreach ([2, 1, 1, 1, 1] as $pending) {
            $this->pendingCommand('insights:send')->assertFailed();
            $this->assertDatabaseCount(EventOutbox::TABLE, $pending);
            $this->travel(2)->hours();
        }
        $this->assertSame([$second], array_column($this->storedEvents(), 'id'));
        $this->pendingCommand('insights:send')->assertSuccessful();
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
    }

    public function test_backlogs_are_batched_without_dropping_old_events_or_other_sites(): void
    {
        for ($i = 0; $i < 1029; $i++) {
            Insights::recordEvent("action$i", 'example.org');
        }
        Insights::recordEvent('other', 'example.com');
        $this->travel(200)->days();
        app(DailyReports::class)->prune();
        $this->assertDatabaseCount(EventOutbox::TABLE, 1030);
        Http::fake(fn ($r) => Http::response(['acknowledged' => array_column($r['events'], 'id')]));
        $outbox = app(EventOutbox::class);
        $this->assertTrue($outbox->send(app(Transport::class), 1, ['example.org']));
        $this->assertSame(30, $outbox->pending());
        $this->assertTrue($outbox->send(app(Transport::class), 10, ['example.org']));
        $this->assertSame(1, $outbox->pending());
        $remaining = $this->storedEvents()[0];
        $this->assertSame('event', $remaining['type']);
        $this->assertSame('other', $remaining['name']);
    }

    public function test_quiet_sites_do_not_consume_the_group_request_limit(): void
    {
        $sites = array_map(fn ($n) => sprintf('site-%02d.example.org', $n), range(1, 17));
        config(['insights.sites' => $sites]);
        Insights::recordEvent('eleventh', $sites[10]);
        Insights::recordEvent('last', $sites[15]);
        Insights::recordEvent('outside', $sites[16]);
        Http::fake(fn ($r) => Http::response(['acknowledged' => array_column($r['events'], 'id')]));

        $this->pendingCommand('insights:send --group=1')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertSame(['eleventh', 'last'], Http::recorded()->map(fn ($pair) => $pair[0]['events'][0]['name'])->all());
        $this->assertSame(['outside'], array_column($this->storedEvents(), 'name'));
        $this->pendingCommand('insights:send --group=1')->assertSuccessful();
        Http::assertSentCount(2);
    }

    public function test_one_manual_request_reaches_the_second_site_when_the_first_is_quiet(): void
    {
        $this->appendEvents('example.org', 50);
        Http::fake(fn ($r) => Http::response(['acknowledged' => array_column($r['events'], 'id')]));

        $this->pendingCommand('insights:send --group=1 --limit=1')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertCount(50, Http::recorded()[0][0]['events']);
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
    }

    /** @param  list<string>  $pending */
    #[TestWith([2, ['busy']])]
    #[TestWith([3, []])]
    public function test_group_limits_count_claimed_batches_and_give_other_sites_a_turn_before_backlog(int $limit, array $pending): void
    {
        config(['insights.sites' => ['a.example.org', 'b.example.org', 'c.example.org']]);
        for ($i = 0; $i < 1001; $i++) {
            Insights::recordEvent('busy', 'a.example.org');
        }
        Insights::recordEvent('single', 'c.example.org');
        Http::fake(fn ($r) => Http::response(['acknowledged' => array_column($r['events'], 'id')]));

        $this->pendingCommand("insights:send --group=1 --limit=$limit")->assertSuccessful();
        Http::assertSentCount($limit);
        $this->assertSame('c.example.org', Http::recorded()[1][0]['site']);
        $this->assertSame($pending, array_column($this->storedEvents(), 'name'));
    }

    public function test_a_confirmed_action_survives_a_later_response_error(): void
    {
        Route::post('/action', function () {
            Insights::event('confirmed');

            return response('Error', 500);
        })->middleware(TrackPageview::class);
        $this->post('https://example.org/action')->assertStatus(500);
        $this->assertSame(['confirmed'], array_column($this->storedEvents(), 'name'));
    }

    public function test_pause_and_worker_rollback_do_not_discard_previously_committed_events(): void
    {
        Insights::recordEvent('before', 'example.org');
        DB::beginTransaction();
        Insights::recordEvent('rolled.back', 'example.org');
        DB::rollBack();
        config(['insights.send_enabled' => false]);
        $this->pendingCommand('insights:send')->assertSuccessful();
        $this->assertSame(['before'], array_column($this->storedEvents(), 'name'));
    }

    public function test_a_late_acknowledgement_cannot_clear_a_new_lease(): void
    {
        Insights::recordEvent('signup', 'example.org');
        Http::fake(function ($request) {
            DB::table(EventOutbox::TABLE)->update(['lease' => (string) Str::uuid()]);

            return Http::response(['acknowledged' => [$request['events'][0]['id']]]);
        });
        $this->pendingCommand('insights:send')->assertSuccessful();
        $this->assertDatabaseCount(EventOutbox::TABLE, 1);
    }

    public function test_a_project_pause_defers_new_sites_and_reuses_the_original_event_id_in_the_next_slot(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $this->travelTo('2026-12-29 10:01:00 UTC');
        config(['insights.schedule' => true]);
        Insights::recordEvent('first', 'example.org');
        $id = $this->storedEvents()[0]['id'];
        Http::fakeSequence()->push([], 429, ['Retry-After' => '900'])->push(['acknowledged' => [$id]]);
        $this->pendingCommand('insights:dispatch 1')->assertFailed();
        Insights::recordEvent('new', 'example.com');
        $this->travelTo('2026-12-29 10:02:00 UTC');
        $this->pendingCommand('insights:dispatch 2')->assertSuccessful();
        $this->travelTo('2026-12-29 10:15:59 UTC');
        $this->pendingCommand('insights:send')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertDatabaseCount(EventOutbox::TABLE, 2);

        $this->travel(1)->second();
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        $this->assertSame('10:16:48', now('UTC')->format('H:i:s'));
        Http::assertSentCount(2);
        $this->assertSame($id, Http::recorded()[1][0]['events'][0]['id']);
        $this->assertSame(['new'], array_column($this->storedEvents(), 'name'));
    }

    public function test_a_busy_site_retries_old_events_in_its_regular_slot_even_with_two_full_new_batches(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $this->travelTo('2026-12-29 10:01:00 UTC');
        config(['insights.schedule' => true]);
        Insights::recordEvent('first', 'example.org');
        $id = $this->storedEvents()[0]['id'];
        Http::fake(fn ($request) => Http::recorded()->isEmpty()
            ? Http::response([], 503)
            : Http::response(['acknowledged' => array_column($request['events'], 'id')]));
        $this->pendingCommand('insights:dispatch 1')->assertFailed();
        for ($i = 0; $i < 2000; $i++) {
            Insights::recordEvent('new', 'example.org');
        }
        $this->travelTo('2026-12-29 10:16:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        Http::assertSentCount(4);
        $this->assertCount(1000, Http::recorded()[1][0]['events']);
        $this->assertSame([$id], array_column(Http::recorded()[2][0]['events'], 'id'));
        $this->assertCount(1000, Http::recorded()[3][0]['events']);
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
    }

    public function test_one_busy_site_can_use_the_whole_slot_and_leaves_the_next_event_pending(): void
    {
        config(['insights.schedule' => true]);
        Sleep::fake(syncWithCarbon: true);
        $this->travelTo('2026-12-29 10:01:00 UTC');
        $this->appendEvents('example.org', 16001);
        $ids = array_column($this->storedEvents(), 'id');
        Http::fake(fn ($r) => Http::response(['acknowledged' => array_column($r['events'], 'id')]));

        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        Http::assertSentCount(16);
        $this->assertSame([$ids[16000]], array_column($this->storedEvents(), 'id'));
        $this->travelTo('2026-12-29 10:16:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
        $this->assertSame($ids, Http::recorded()->flatMap(fn ($pair) => array_column($pair[0]['events'], 'id'))->all());
    }

    public function test_slow_sites_get_one_turn_each_before_any_backlog(): void
    {
        $sites = ['site-02.example.org', 'site-129.example.org', 'site-03.example.org'];
        config(['insights.schedule' => true, 'insights.sites' => $sites]);
        Sleep::fake(syncWithCarbon: true);
        $this->travelTo('2026-12-29 10:01:00 UTC');
        $this->appendEvents($sites[0], 2000);
        $this->appendEvents($sites[1], 2000);
        $this->appendEvents($sites[2], 1);
        $starts = [];
        Http::fake(function ($request) use (&$starts) {
            $starts[] = [$request['site'], now('UTC')->format('H:i:s')];
            $this->travel(24)->seconds();

            return Http::response(['acknowledged' => array_column($request['events'], 'id')]);
        });

        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        $this->assertSame([
            [$sites[0], '10:01:06'], [$sites[1], '10:01:30'], [$sites[2], '10:01:54'],
        ], $starts);
        $this->assertDatabaseCount(EventOutbox::TABLE, 2000);
        $this->assertDatabaseMissing(EventOutbox::TABLE, ['site' => $sites[2]]);
    }

    public function test_spare_requests_are_shared_and_the_partial_last_round_rotates(): void
    {
        $sites = ['site-02.example.org', 'site-129.example.org', 'site-03.example.org'];
        config(['insights.schedule' => true, 'insights.sites' => $sites]);
        Sleep::fake(syncWithCarbon: true);
        $this->travelTo('2026-12-29 10:01:00 UTC');
        foreach ($sites as $site) {
            $this->appendEvents($site, 12000);
        }
        Http::fake(fn ($r) => Http::response(['acknowledged' => array_column($r['events'], 'id')]));

        $extra = [];
        foreach ([0, 16] as $start) {
            $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
            $sent = Http::recorded()->slice($start)->map(fn ($pair) => $pair[0]['site'])->values()->all();
            $this->assertSame([...$sites, ...$sites, ...$sites, ...$sites, ...$sites], array_slice($sent, 0, 15));
            $extra[] = $sent[15];
            $this->travelTo('2026-12-29 10:16:00 UTC');
        }
        $this->assertNotSame($extra[0], $extra[1]);
        $this->assertDatabaseCount(EventOutbox::TABLE, 4000);
    }

    public function test_a_site_that_missed_its_window_gets_the_first_turn_next_time(): void
    {
        $sites = ['site-02.example.org', 'site-129.example.org', 'site-277.example.org', 'site-218.example.org'];
        config(['insights.schedule' => true, 'insights.sites' => $sites]);
        Sleep::fake(syncWithCarbon: true);
        $this->travelTo('2026-12-29 10:01:00 UTC');
        foreach ($sites as $site) {
            $this->appendEvents($site, 1001);
        }
        Http::fake(function ($request) {
            $this->travel(24)->seconds();

            return Http::response(['acknowledged' => array_column($request['events'], 'id')]);
        });

        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        Http::assertSentCount(3);
        $this->assertDatabaseHas(EventOutbox::TABLE, ['site' => $sites[3], 'lease' => null, 'failures' => 0]);
        $this->travelTo('2026-12-29 10:16:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        $this->assertSame($sites[3], Http::recorded()[3][0]['site']);
        Sleep::assertSequence([Sleep::sleep(6), Sleep::sleep(9)]);
    }

    public function test_a_slow_site_that_only_sent_fresh_events_gives_a_due_retry_the_next_turn(): void
    {
        $sites = ['site-02.example.org', 'site-129.example.org', 'site-03.example.org'];
        config(['insights.schedule' => true, 'insights.sites' => $sites]);
        Sleep::fake(syncWithCarbon: true);
        $this->travelTo('2026-12-29 10:01:00 UTC');
        Insights::recordEvent('retry', $sites[0]);
        $id = $this->storedEvents()[0]['id'];
        DB::table(EventOutbox::TABLE)->update(['available_at' => now()->subMinute()->getTimestamp(), 'failures' => 1]);
        Http::fake(function ($request) {
            $this->travel(24)->seconds();

            return Http::response(['acknowledged' => array_column($request['events'], 'id')]);
        });

        foreach (['10:01', '10:16'] as $time) {
            $this->travelTo("2026-12-29 $time:00 UTC");
            $this->appendEvents($sites[0], 100);
            $this->appendEvents($sites[1], 1);
            $this->appendEvents($sites[2], 1);
            $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        }
        Http::assertSentCount(6);
        $this->assertCount(100, Http::recorded()[0][0]['events']);
        $this->assertSame([$id], array_column(Http::recorded()[3][0]['events'], 'id'));
        $this->assertDatabaseCount(EventOutbox::TABLE, 100);
    }

    public function test_adjacent_slots_and_manual_sends_share_a_rolling_project_limit(): void
    {
        config(['insights.schedule' => true]);
        Sleep::fake(syncWithCarbon: true);
        $this->travelTo('2026-12-29 10:01:00 UTC');
        $this->appendEvents('example.org', 16000);
        $this->appendEvents('example.com', 5000);
        Http::fake(fn ($r) => Http::response(['acknowledged' => array_column($r['events'], 'id')]));

        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        $this->travelTo('2026-12-29 10:02:00 UTC');
        $this->pendingCommand('insights:dispatch 2')->assertSuccessful();
        Http::assertSentCount(20);
        $this->travelTo('2026-12-29 10:02:47 UTC');
        $this->pendingCommand('insights:send')->expectsOutputToContain('Unsent data remains pending')->assertSuccessful();
        Http::assertSentCount(20);
        $this->assertSame(1000, DB::table(EventOutbox::TABLE)->whereNull('lease')->where('available_at', 0)->where('failures', 0)->count());

        $this->travel(1)->second();
        $this->pendingCommand('insights:send')->assertSuccessful();
        Http::assertSentCount(21);
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
    }

    public function test_scheduled_events_are_claimed_only_after_the_wait_and_only_for_the_due_site(): void
    {
        config(['insights.schedule' => true]);
        Sleep::fake(syncWithCarbon: true);
        $this->travelTo('2026-12-29 10:01:00 UTC');
        Insights::recordEvent('second', 'example.com');
        Insights::recordEvent('signup', 'example.org');
        Sleep::whenFakingSleep(function () {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame(0, DB::table(EventOutbox::TABLE)->whereNotNull('lease')->count());
            $this->get('https://example.org/article/test')->assertOk();
        });
        Http::fake(fn ($r) => Http::response(['acknowledged' => array_column($r['events'], 'id')]));
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        $this->assertSame('10:01:48', now('UTC')->format('H:i:s'));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['site'] === 'example.org'
            && array_column($request['events'], 'type') === ['event', 'pageview']);
        $this->assertSame(['second'], array_column($this->storedEvents(), 'name'));
    }

    public function test_missed_slots_remain_pending_and_can_be_sent_without_waiting_manually(): void
    {
        config(['insights.schedule' => true]);
        Sleep::fake(syncWithCarbon: true);
        $this->travelTo('2026-12-29 10:02:00 UTC');
        Insights::recordEvent('signup', 'example.org');
        $id = $this->storedEvents()[0]['id'];
        Http::fake(fn () => Http::response(['acknowledged' => [$id]]));
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        Sleep::assertNeverSlept();
        $this->travelTo('2026-12-29 10:16:00 UTC');
        Sleep::whenFakingSleep(fn () => $this->travel(60)->seconds());
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertDatabaseHas(EventOutbox::TABLE, ['event_id' => $id, 'lease' => null, 'failures' => 0]);

        $this->pendingCommand('insights:send')->assertSuccessful();
        Sleep::assertSleptTimes(1);
        Http::assertSentCount(1);
        $this->assertDatabaseCount(EventOutbox::TABLE, 0);
    }

    public function test_a_project_pause_stops_other_sites_in_the_same_minute_without_leasing_them(): void
    {
        config(['insights.schedule' => true, 'insights.sites' => ['site-02.example.org', 'example.org']]);
        Sleep::fake(syncWithCarbon: true);
        $this->travelTo('2026-12-29 10:01:00 UTC');
        Insights::recordEvent('signup', 'site-02.example.org');
        Insights::recordEvent('signup', 'example.org');
        Http::fakeSequence()->push([], 429, ['Retry-After' => '600']);
        $this->pendingCommand('insights:dispatch 1')->assertFailed();
        Http::assertSentCount(1);
        $this->assertDatabaseHas(EventOutbox::TABLE, ['site' => 'site-02.example.org', 'failures' => 1]);
        $this->assertDatabaseHas(EventOutbox::TABLE, ['site' => 'example.org', 'lease' => null, 'failures' => 0]);
        Sleep::assertSleptTimes(1);
    }
}
