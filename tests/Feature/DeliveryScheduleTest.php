<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\DeliverySchedule;
use Amyla\Insights\Insights;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\DatabaseTestCase;

final class DeliveryScheduleTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-29 10:00:00 UTC');
        config([
            'insights.schema_version' => 2,
            'insights.send_enabled' => true,
            'insights.token' => 'web_'.str_repeat('e', 64),
        ]);
        Http::preventStrayRequests();
        Sleep::fake(syncWithCarbon: true);
    }

    /** @return array<int, Event> */
    private function schedule(): array
    {
        $schedule = new Schedule;
        DeliverySchedule::register($schedule);

        return $schedule->events();
    }

    /** @return list<string> */
    private function managedCommands(bool $enabled): array
    {
        app()->instance('env', 'production');
        config(['app.env' => 'production', 'app.debug' => false, 'insights.schedule' => $enabled,
            'insights.schema_version' => 4, 'insights.sites' => ['example.org']]);
        $schedule = app(Schedule::class);
        $this->assertSame($schedule, app(Schedule::class));

        return array_values(array_filter(array_column($schedule->events(), 'command'),
            fn ($command) => str_contains($command ?? '', 'insights:')));
    }

    public function test_one_site_registers_only_its_regular_slot_on_the_application_schedule(): void
    {
        $commands = $this->managedCommands(true);
        $this->assertCount(1, $commands);
        $this->assertStringContainsString('insights:dispatch '.array_key_first(DeliverySchedule::slots()), $commands[0]);
        $schedule = app(Schedule::class);
        $due = [];
        foreach (range(0, 59) as $minute) {
            $this->travelTo(now('UTC')->startOfHour()->addMinutes($minute));
            foreach ($schedule->dueEvents(app()) as $event) {
                if ($event->command === $commands[0]) {
                    $due[] = $minute;
                }
            }
        }
        $this->assertSame([1, 16, 31, 46], $due);
    }

    public function test_provider_registers_nothing_when_scheduling_is_disabled(): void
    {
        $this->assertSame([], $this->managedCommands(false));
    }

    public function test_failed_background_commands_leave_a_warning_when_the_scheduler_finishes_them(): void
    {
        $this->managedCommands(true);
        $log = Log::spy();
        foreach ($this->schedule() as $event) {
            $event->finish(app(), 0);
            $event->finish(app(), 1);
        }
        $log->shouldHaveReceived('warning')->once()->with('Amyla Insights delivery deferred or blocked. Check insights:status.');
    }

    /** @return list<string> */
    private function sites(int $count): array
    {
        return array_map(fn ($n) => sprintf('site-%02d.example.org', $n), range(1, $count));
    }

    public function test_schedule_is_opt_in_production_only_staggered_and_keeps_pruning_while_paused(): void
    {
        config(['insights.schedule' => true]);
        $this->assertSame([], $this->schedule());
        app()->instance('env', 'production');
        config(['app.env' => 'production', 'app.debug' => false, 'insights.schedule' => false]);
        $this->assertSame([], $this->schedule());
        config(['insights.schedule' => true, 'insights.sites' => $this->sites(32)]);

        $events = $this->schedule();
        $this->assertCount(count(DeliverySchedule::slots()), $events);
        foreach ($events as $index => $event) {
            $minute = array_keys(DeliverySchedule::slots())[$index];
            $this->assertIsString($event->command);
            $this->assertStringContainsString('insights:dispatch '.$minute, $event->command);
            $this->assertTrue($event->withoutOverlapping);
            $this->assertTrue($event->runInBackground);
            $this->assertFalse($event->isRepeatable());
            $this->assertTrue($event->onOneServer);
            $this->assertSame('UTC', $event->timezone);
            $minutes = array_map('intval', explode(',', explode(' ', $event->expression)[0]));
            $this->assertSame(range($minute, 59, 15), $minutes);
            $this->assertCount(4, $minutes);
        }

        foreach (['insights.enabled', 'insights.send_enabled'] as $setting) {
            config([$setting => false]);
            $paused = $this->schedule();
            $this->assertCount(1, $paused);
            $this->assertIsString($paused[0]->command);
            $this->assertStringContainsString('insights:prune', $paused[0]->command);
            $this->assertSame('15 2 * * *', $paused[0]->expression);
            config([$setting => true]);
        }
        config(['app.debug' => true]);
        $this->assertSame([], $this->schedule());
    }

    public function test_offsets_are_stable_across_changes_to_other_sites_and_match_the_receiver_model(): void
    {
        $site = 'site-1.beta-1.test';
        $this->assertSame(328, DeliverySchedule::offset('beta-1', $site));
        config(['insights.project' => 'beta-1', 'insights.sites' => [$site]]);
        $this->assertSame([5 => [$site]], DeliverySchedule::slots());
        config(['insights.sites' => [...$this->sites(32), $site, $site]]);
        $slots = DeliverySchedule::slots();
        $this->assertContains($site, $slots[5]);
        $this->assertEqualsCanonicalizing([...$this->sites(32), $site], array_merge(...array_values($slots)));
    }

    public function test_direct_slots_send_only_their_own_sites(): void
    {
        config(['insights.sites' => $this->sites(32), 'insights.schedule' => true]);
        foreach (Contract::sites() as $site) {
            Insights::recordEvent('order.completed', $site);
        }
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        $this->pendingCommand('insights:dispatch 15')->assertExitCode(2);
        Http::assertNothingSent();
        foreach (DeliverySchedule::slots() as $minute => $sites) {
            $this->travelTo(now('UTC')->startOfHour()->addMinutes($minute));
            $before = count(Http::recorded());
            $this->pendingCommand("insights:dispatch $minute")->assertSuccessful();
            $sent = Http::recorded()->slice($before)->map(fn ($pair) => $pair[0]->data()['site'])->all();
            $this->assertEqualsCanonicalizing($sites, array_values($sent));
            $this->pendingCommand("insights:dispatch $minute")->assertSuccessful();
        }
        Http::assertSentCount(32);
    }

    #[TestWith([900, '10:16:48'])]
    #[TestWith([901, '10:31:48'])]
    #[TestWith([1200, '10:31:48'])]
    public function test_delivery_resumes_in_the_first_regular_slot_allowed_by_retry_after(int $seconds, string $next): void
    {
        config(['insights.schedule' => true]);
        $this->travelTo('2026-12-29 10:01:00 UTC');
        Insights::recordEvent('order.completed', 'example.org');
        Http::fakeSequence()->push([], 429, ['Retry-After' => (string) $seconds])->push(['status' => 'accepted']);
        $this->pendingCommand('insights:dispatch 1')->assertFailed();
        $this->assertSame('10:01:48', now('UTC')->format('H:i:s'));
        Insights::recordEvent('order.completed', 'example.com');
        $this->travelTo('2026-12-29 10:02:00 UTC');
        $this->pendingCommand('insights:dispatch 2')->assertSuccessful();
        Http::assertSentCount(1);
        $this->travelTo('2026-12-29 10:16:00 UTC');
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        if ($seconds > 900) {
            Http::assertSentCount(1);
            Sleep::assertSleptTimes(1);
            $this->travelTo('2026-12-29 10:31:00 UTC');
            $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        }
        $this->assertSame($next, now('UTC')->format('H:i:s'));
        Http::assertSentCount(2);
        $this->assertSame(Http::recorded()[0][0]->body(), Http::recorded()[1][0]->body());
        $this->assertDatabaseHas('amyla_insights_days', ['site' => 'example.com', 'acknowledged' => 0, 'lease' => null]);
    }

    public function test_background_dispatch_waits_for_the_absolute_second_and_reads_the_latest_revision(): void
    {
        $site = 'site-1.beta-1.test';
        config(['insights.project' => 'beta-1', 'insights.sites' => [$site], 'insights.schedule' => true,
            'queue.default' => 'database']);
        $this->travelTo('2026-12-29 10:05:04.250000 UTC');
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        $this->pendingCommand('insights:dispatch 5')->assertSuccessful();
        Sleep::assertNeverSlept();
        Http::assertNothingSent();

        Insights::recordEvent('order.completed', $site);
        Sleep::whenFakingSleep(function () use ($site) {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertDatabaseHas('amyla_insights_days', ['lease' => null, 'acknowledged' => 0]);
            Insights::recordEvent('order.completed', $site);
        });
        $this->pendingCommand('insights:dispatch 5')->assertSuccessful();
        $this->assertSame('10:05:28.000000', now('UTC')->format('H:i:s.u'));
        $this->pendingCommand('insights:dispatch 5')->assertSuccessful();
        Sleep::assertSleptTimes(1);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->data()['revision'] === 2);
    }

    public function test_sites_sharing_a_minute_wait_in_time_order_with_no_extra_delay_for_ties(): void
    {
        $sites = ['site-03.example.org', 'site-129.example.org', 'site-02.example.org'];
        config(['insights.sites' => $sites, 'insights.schedule' => true]);
        foreach ($sites as $site) {
            Insights::recordEvent('purchase', $site);
        }
        $this->travelTo('2026-12-29 10:01:00 UTC');
        $sent = [];
        Http::fake(function ($request) use (&$sent) {
            $sent[$request['site']] = now('UTC')->format('H:i:s');
            $this->travel(1)->second();

            return Http::response(['status' => 'accepted']);
        });

        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        $this->assertSame([
            'site-02.example.org' => '10:01:06',
            'site-129.example.org' => '10:01:07',
            'site-03.example.org' => '10:01:39',
        ], $sent);
        // The two HTTP calls each used a second of the same minute's wait budget.
        Sleep::assertSequence([Sleep::sleep(6), Sleep::sleep(31)]);
    }

    public function test_the_first_and_last_seconds_of_a_quarter_are_distinct_across_midnight(): void
    {
        config(['insights.schedule' => true, 'insights.sites' => ['site-156.example.org', 'site-172.example.org']]);
        $this->travelTo('2026-12-29 23:59:00 UTC');
        foreach (Contract::sites() as $site) {
            Insights::recordEvent('purchase', $site);
        }
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        $this->pendingCommand('insights:dispatch 14')->assertSuccessful();
        $this->assertSame('23:59:59', now('UTC')->format('H:i:s'));
        $this->travel(1)->second();
        $this->pendingCommand('insights:dispatch 0')->assertSuccessful();
        $this->assertSame('00:00:00', now('UTC')->format('H:i:s'));
        Sleep::assertSequence([Sleep::sleep(59)]);
        Http::assertSentCount(2);
    }

    public function test_a_failure_without_a_hint_waits_for_the_next_regular_slot(): void
    {
        $site = 'site-1.beta-1.test';
        config(['insights.project' => 'beta-1', 'insights.sites' => [$site], 'insights.schedule' => true]);
        Http::fakeSequence()->pushStatus(429)->push(['status' => 'accepted']);
        $this->travelTo('2026-12-29 10:05:00 UTC');
        Insights::recordEvent('order.completed', $site);
        $this->pendingCommand('insights:dispatch 5')->assertFailed();
        $this->assertSame('10:05:28', now('UTC')->format('H:i:s'));
        $this->assertDatabaseHas('amyla_insights_days', ['lease' => null, 'acknowledged' => 0, 'failures' => 1]);
        Http::assertSentCount(1);
        $this->travelTo('2026-12-29 10:06:00 UTC');
        $this->pendingCommand('insights:dispatch 5')->assertSuccessful();
        Http::assertSentCount(1);
        $this->travelTo('2026-12-29 10:20:00 UTC');
        $this->pendingCommand('insights:dispatch 5')->assertSuccessful();
        $this->assertSame('10:20:28', now('UTC')->format('H:i:s'));
        Http::assertSentCount(2);
        $this->assertDatabaseHas('amyla_insights_days', ['lease' => null, 'acknowledged' => 1, 'failures' => 0]);
    }

    #[TestWith(['insights.enabled', false])]
    #[TestWith(['insights.send_enabled', false])]
    #[TestWith(['insights.schedule', false])]
    #[TestWith(['insights.project', 'other'])]
    #[TestWith(['insights.sites', ['example.com']])]
    #[TestWith(['insights.schema_version', 4])]
    public function test_dispatch_rechecks_scope_and_switches_after_waiting(string $key, mixed $value): void
    {
        config(['insights.schedule' => true]);
        $this->travelTo('2026-12-29 10:01:00 UTC');
        Insights::recordEvent('purchase', 'example.org');
        Sleep::whenFakingSleep(fn () => config([$key => $value]));
        $this->pendingCommand('insights:dispatch 1')->assertSuccessful();
        Sleep::assertSleptTimes(1);
        Http::assertNothingSent();
        $this->assertDatabaseHas('amyla_insights_days', ['lease' => null, 'acknowledged' => 0]);
    }

    public function test_colliding_sites_share_the_budget_and_rotate_with_a_backlog(): void
    {
        $sites = array_slice(array_filter($this->sites(750), fn ($site) => DeliverySchedule::offset('example-site', $site) < 60), 0, 17);
        $this->assertCount(17, $sites);
        config(['insights.schedule' => true, 'insights.sites' => $sites]);
        $reports = app(DailyReports::class);
        $yesterday = now('UTC')->subDay()->toDateString();
        foreach ($sites as $site) {
            $reports->markZero($site, $yesterday);
        }
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        foreach (range(1, 17) as $run) {
            foreach ($sites as $site) {
                Insights::recordEvent('order.completed', $site);
            }
            $before = count(Http::recorded());
            $this->pendingCommand('insights:dispatch 0')->assertSuccessful();
            $this->assertLessThanOrEqual(16, count(Http::recorded()) - $before);
            $this->travelTo(now('UTC')->startOfMinute()->addMinutes(15));
        }
        $this->assertSame(17, DB::table('amyla_insights_days')->where('day', $yesterday)
            ->whereColumn('acknowledged', 'revision')->count());
        $this->assertSame(17, DB::table('amyla_insights_days')->where('day', '!=', $yesterday)
            ->where('acknowledged', '>', 0)->count());
    }

    public function test_32_busy_sites_and_the_backlog_all_make_progress_in_one_interval(): void
    {
        config(['insights.sites' => $this->sites(32)]);
        $reports = app(DailyReports::class);
        $today = now('UTC')->toDateString();
        $yesterday = now('UTC')->subDay()->toDateString();
        foreach (Contract::sites() as $site) {
            $reports->record($site, $today, null, ['order.completed']);
            $reports->markZero($site, $yesterday);
        }
        Http::fake(function (Request $request) use ($today, $reports) {
            if ($request->data()['site'] === 'site-01.example.org' && $request->data()['date'] === $today) {
                // A later site changes while the first site is sending.
                $reports->record('site-02.example.org', $today, null, ['order.completed']);
            }

            return Http::response(['status' => 'accepted']);
        });

        $this->pendingCommand('insights:send --group=3')->assertExitCode(2);
        $this->pendingCommand('insights:send --group=1 --completed')->assertExitCode(2);
        Http::assertNothingSent();
        $this->pendingCommand('insights:send --limit=20 --group=1')->assertSuccessful();
        $this->pendingCommand('insights:send --limit=20 --group=2')->assertSuccessful();
        Http::assertSentCount(20);
        $this->assertSame(0, DB::table('amyla_insights_days')->whereNotNull('lease')->count());
        $this->assertDatabaseHas('amyla_insights_days', [
            'site' => 'site-17.example.org', 'day' => $today, 'available_at' => 0, 'failures' => 0, 'acknowledged' => 0,
        ]);
        $this->travel(60)->seconds();
        $this->pendingCommand('insights:send --limit=20 --group=2')->assertSuccessful();
        Http::assertSentCount(40);
        $rows = DB::table('amyla_insights_days')->whereColumn('acknowledged', 'revision');
        $this->assertSame(32, (clone $rows)->where('day', $today)->count());
        $this->assertSame(8, (clone $rows)->where('day', $yesterday)->count());
        Http::assertSent(fn (Request $request) => $request->data()['site'] === 'site-02.example.org'
            && $request->data()['revision'] === 2);
    }

    public function test_hot_sites_rotate_with_small_batches_then_unchanged_revisions_stop(): void
    {
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        foreach (range(1, 2) as $run) {
            foreach (Contract::sites() as $site) {
                app(DailyReports::class)->record($site, now('UTC')->toDateString(), null, ['order.completed']);
            }
            $this->pendingCommand('insights:send --limit=1')->assertSuccessful();
            $this->travel(15)->minutes();
        }
        $this->assertSame(['example.com', 'example.org'], Http::recorded()->map(fn ($pair) => $pair[0]->data()['site'])->all());
        $this->pendingCommand('insights:send --group=1')->assertSuccessful();
        $this->assertSame([], app(DailyReports::class)->pending());
        $this->travel(15)->minutes();
        $this->pendingCommand('insights:send --group=1')->assertSuccessful();
        Http::assertSentCount(3);
    }

    public function test_an_unconfirmed_day_is_retried_across_midnight_and_a_later_correction_replaces_it(): void
    {
        $this->travelTo('2026-12-29 23:52:00 UTC');
        $reports = app(DailyReports::class);
        $day = now('UTC')->toDateString();
        $record = fn ($date) => $reports->record('example.org', $date, null, ['order.completed']);
        $record($day);
        Http::fakeSequence()->pushStatus(429)->push(['status' => 'accepted'])
            ->push(['status' => 'duplicate'])->push(['status' => 'accepted']);
        $this->pendingCommand('insights:send --group=1')->assertFailed();
        $this->travel(15)->minutes();
        $record(now('UTC')->toDateString());
        $this->pendingCommand('insights:send --group=1')->assertSuccessful();
        $record($day);
        $this->travel(15)->minutes();
        $this->pendingCommand('insights:send --group=1')->assertSuccessful();
        Http::assertSentCount(4);
        $sent = Http::recorded();
        $this->assertSame($sent[0][0]->body(), $sent[2][0]->body());
        $this->assertSame($day, $sent[3][0]->data()['date']);
        $this->assertSame(2, $sent[3][0]->data()['revision']);
        $this->assertSame([], $reports->pending());
    }
}
