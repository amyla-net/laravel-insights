<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\DeliverySchedule;
use Amyla\Insights\Insights;
use Amyla\Insights\SendSiteReports;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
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
    }

    private function schedule(): array
    {
        $schedule = new Schedule;
        DeliverySchedule::register($schedule);

        return $schedule->events();
    }

    private function managedCommands(bool $enabled): array
    {
        $this->app['env'] = 'production';
        config(['app.env' => 'production', 'app.debug' => false, 'insights.schedule' => $enabled,
            'insights.schema_version' => 4, 'insights.sites' => ['example.org']]);
        $schedule = app(Schedule::class);
        $this->assertSame($schedule, app(Schedule::class));

        return array_values(array_filter(array_column($schedule->events(), 'command'),
            fn ($command) => str_contains($command ?? '', 'insights:')));
    }

    public function test_provider_registers_the_slot_and_retry_only_once_on_the_application_schedule(): void
    {
        $commands = $this->managedCommands(true);
        $this->assertCount(2, $commands);
        $this->assertStringContainsString('insights:dispatch '.array_key_first(DeliverySchedule::slots()), $commands[0]);
        $this->assertStringContainsString('insights:dispatch retry', $commands[1]);
    }

    public function test_provider_registers_nothing_when_scheduling_is_disabled(): void
    {
        $this->assertSame([], $this->managedCommands(false));
    }

    private function sites(int $count): array
    {
        return array_map(fn ($n) => sprintf('site-%02d.example.org', $n), range(1, $count));
    }

    public function test_schedule_is_opt_in_production_only_staggered_and_keeps_pruning_while_paused(): void
    {
        config(['insights.schedule' => true]);
        $this->assertSame([], $this->schedule());
        $this->app['env'] = 'production';
        config(['app.env' => 'production', 'app.debug' => false, 'insights.schedule' => false]);
        $this->assertSame([], $this->schedule());
        config(['insights.schedule' => true, 'insights.sites' => $this->sites(32)]);

        $events = $this->schedule();
        $retry = array_pop($events);
        $this->assertStringContainsString('insights:dispatch retry', $retry->command);
        $this->assertSame('* * * * *', $retry->expression);
        $this->assertTrue($retry->onOneServer && $retry->withoutOverlapping);
        $this->assertCount(count(DeliverySchedule::slots()), $events);
        foreach ($events as $index => $event) {
            $minute = array_keys(DeliverySchedule::slots())[$index];
            $this->assertStringContainsString('insights:dispatch '.$minute, $event->command);
            $this->assertTrue($event->withoutOverlapping);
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

    public function test_direct_slots_send_only_their_own_sites_and_retry_never_sends_new_traffic(): void
    {
        config(['insights.sites' => $this->sites(32), 'insights.schedule' => true]);
        $this->assertFalse(config('insights.queue'));
        foreach (Contract::sites() as $site) {
            Insights::recordEvent('order.completed', $site);
        }
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        $this->artisan('insights:dispatch 15')->assertExitCode(2);
        $this->artisan('insights:dispatch retry')->assertSuccessful();
        Http::assertNothingSent();
        foreach (DeliverySchedule::slots() as $minute => $sites) {
            $before = count(Http::recorded());
            $this->artisan("insights:dispatch $minute")->assertSuccessful();
            $sent = Http::recorded()->slice($before)->map(fn ($pair) => $pair[0]->data()['site'])->all();
            $this->assertEqualsCanonicalizing($sites, array_values($sent));
            $this->artisan("insights:dispatch $minute")->assertSuccessful();
        }
        Http::assertSentCount(32);
    }

    public function test_minute_retry_honours_the_server_minimum_and_skips_new_revisions_on_other_sites(): void
    {
        config(['insights.schedule' => true]);
        Insights::recordEvent('order.completed', 'example.org');
        Http::fakeSequence()->pushStatus(503)->push([], 429, ['Retry-After' => '180'])->push(['status' => 'accepted']);
        $this->artisan('insights:send')->assertFailed();
        Insights::recordEvent('order.completed', 'example.com');
        $this->travel(1)->minute();
        $this->artisan('insights:dispatch retry')->assertFailed();
        $this->travel(2)->minutes();
        $this->artisan('insights:dispatch retry')->assertSuccessful();
        Http::assertSentCount(2);
        $this->travel(2)->minutes();
        $this->artisan('insights:dispatch retry')->assertSuccessful();
        Http::assertSentCount(3);
        $this->assertSame(['example.com'], app(DailyReports::class)->pendingSites(Contract::sites()));
    }

    public function test_delayed_job_reads_the_latest_report_and_checks_scope_and_switches_again(): void
    {
        Queue::fake();
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        $site = 'site-1.beta-1.test';
        config(['insights.project' => 'beta-1', 'insights.sites' => [$site],
            'insights.schedule' => true, 'insights.queue' => true, 'queue.default' => 'database']);
        $this->artisan('insights:dispatch 5')->assertSuccessful();
        Queue::assertNothingPushed();
        Insights::recordEvent('order.completed', $site);
        $this->travelTo('2026-12-29 10:05:04 UTC');
        $this->artisan('insights:dispatch 5')->assertSuccessful();
        $this->artisan('insights:dispatch 5')->assertSuccessful();
        Queue::assertPushed(SendSiteReports::class, 1);
        $job = Queue::pushed(SendSiteReports::class)->sole();
        $this->assertSame('10:05:28', $job->delay->format('H:i:s'));
        $this->assertStringNotContainsString('order.completed', serialize($job));
        $this->assertStringNotContainsString(config('insights.token'), serialize($job));
        $this->assertDatabaseHas('amyla_insights_days', ['lease' => null, 'acknowledged' => 0]);

        app()->call([$job, 'handle']);
        Http::assertNothingSent();
        $this->travelTo('2026-12-29 10:05:28 UTC');
        Insights::recordEvent('order.completed', $site);
        foreach (['insights.enabled' => false, 'insights.send_enabled' => false, 'insights.queue' => false,
            'insights.schedule' => false, 'insights.project' => 'other', 'insights.sites' => ['example.org']] as $key => $value) {
            $original = config($key);
            config([$key => $value]);
            app()->call([$job, 'handle']);
            config([$key => $original]);
        }
        Http::assertNothingSent();
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->data()['revision'] === 2);
        $this->travel(60)->seconds();
        Insights::recordEvent('order.completed', $site);
        app()->call([$job, 'handle']);
        Http::assertSentCount(1);
    }

    public function test_database_worker_observes_second_delay_and_only_the_outbox_retries_a_throttled_report(): void
    {
        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        $site = 'site-1.beta-1.test';
        config(['insights.project' => 'beta-1', 'insights.sites' => [$site],
            'insights.schedule' => true, 'insights.queue' => true, 'queue.default' => 'database']);
        $worker = fn () => app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0));
        Http::fakeSequence()->pushStatus(429)->push(['status' => 'accepted']);
        $this->travelTo('2026-12-29 10:05:00 UTC');
        Insights::recordEvent('order.completed', $site);
        $this->artisan('insights:dispatch 5')->assertSuccessful();
        $this->travel(27)->seconds();
        $worker();
        Http::assertNothingSent();
        $this->travel(1)->second();
        $worker();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseHas('amyla_insights_days', ['lease' => null, 'acknowledged' => 0, 'failures' => 1]);
        $this->artisan('insights:dispatch retry')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->travelTo('2026-12-29 10:07:00 UTC');
        $this->artisan('insights:dispatch retry')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        $this->travel(28)->seconds();
        $worker();
        $this->assertDatabaseCount('jobs', 0);
        Http::assertSentCount(2);
        $this->assertDatabaseHas('amyla_insights_days', ['lease' => null, 'acknowledged' => 1, 'failures' => 0]);
    }

    public function test_queue_opt_in_rejects_synchronous_connections(): void
    {
        config(['insights.schedule' => true, 'insights.queue' => true, 'queue.default' => 'sync']);
        Insights::recordEvent('order.completed', 'example.org');
        $this->artisan('insights:doctor')->expectsOutputToContain('asynchronous queue')->assertFailed();
        config(['queue.default' => 'sqs', 'queue.connections.sqs.queue' => 'reports.fifo']);
        $this->assertFalse(DeliverySchedule::queueReady());
        config(['queue.default' => 'failover', 'queue.connections.failover' => [
            'driver' => 'failover', 'connections' => ['database', 'redis'],
        ]]);
        $this->assertTrue(DeliverySchedule::queueReady());
        config(['queue.connections.failover.connections' => ['database', 'sync']]);
        $this->assertFalse(DeliverySchedule::queueReady());
        $this->artisan('insights:dispatch '.array_key_first(DeliverySchedule::slots()))->assertFailed();
        Http::assertNothingSent();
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
            $this->artisan('insights:dispatch 0')->assertSuccessful();
            $this->assertLessThanOrEqual(16, count(Http::recorded()) - $before);
            $this->travel(15)->minutes();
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

        $this->artisan('insights:send --group=3')->assertExitCode(2);
        $this->artisan('insights:send --group=1 --completed')->assertExitCode(2);
        Http::assertNothingSent();
        $this->artisan('insights:send --limit=20 --group=1')->assertSuccessful();
        $this->artisan('insights:send --limit=20 --group=2')->assertSuccessful();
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
            $this->artisan('insights:send --limit=1')->assertSuccessful();
            $this->travel(15)->minutes();
        }
        $this->assertSame(['example.com', 'example.org'], Http::recorded()->map(fn ($pair) => $pair[0]->data()['site'])->all());
        $this->artisan('insights:send --group=1')->assertSuccessful();
        $this->assertSame([], app(DailyReports::class)->pending());
        $this->travel(15)->minutes();
        $this->artisan('insights:send --group=1')->assertSuccessful();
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
        $this->artisan('insights:send --group=1')->assertFailed();
        $this->travel(15)->minutes();
        $record(now('UTC')->toDateString());
        $this->artisan('insights:send --group=1')->assertSuccessful();
        $record($day);
        $this->travel(15)->minutes();
        $this->artisan('insights:send --group=1')->assertSuccessful();
        Http::assertSentCount(4);
        $sent = Http::recorded();
        $this->assertSame($sent[0][0]->body(), $sent[2][0]->body());
        $this->assertSame($day, $sent[3][0]->data()['date']);
        $this->assertSame(2, $sent[3][0]->data()['revision']);
        $this->assertSame([], $reports->pending());
    }
}
