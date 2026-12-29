<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\DeliverySchedule;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
        $this->assertCount(2, $events);
        $this->assertNotSame($events[0]->expression, $events[1]->expression);
        foreach ($events as $index => $event) {
            $this->assertStringContainsString('insights:send --limit=20 --group='.($index + 1), $event->command);
            $this->assertTrue($event->withoutOverlapping);
            $this->assertTrue($event->onOneServer);
            $this->assertSame('UTC', $event->timezone);
            $minutes = array_map('intval', explode(',', explode(' ', $event->expression)[0]));
            $this->assertSame(range($minutes[0], 59, 15), $minutes);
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
