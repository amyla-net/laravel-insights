<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\Delivery;
use Amyla\Insights\DeliverySchedule;
use Amyla\Insights\Http\Middleware\TrackPageview;
use Amyla\Insights\Insights;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\DatabaseTestCase;

final class MeasurementDeliveryTest extends DatabaseTestCase
{
    private DailyReports $reports;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-29 23:59:45 UTC');
        config([
            'insights.schema_version' => 3,
            'insights.sites' => ['example.org'],
            'insights.token' => 'web_'.str_repeat('c', 64),
            'insights.send_enabled' => true,
        ]);
        $this->reports = app(DailyReports::class);
        Http::preventStrayRequests();
    }

    public function test_delayed_archived_days_follow_the_original_route_in_both_directions(): void
    {
        config(['insights.schema_version' => 2]);
        Insights::recordEvent('order.confirmed', 'example.org');
        Http::fakeSequence()->pushStatus(429)->push(['status' => 'accepted'])
            ->push(['status' => 'duplicate'])->pushStatus(503)->push(['status' => 'accepted']);
        $this->artisan('insights:send')->assertFailed();
        $this->travel(15)->minutes();
        config(['insights.schema_version' => 3]);
        Insights::recordEvent('order.paid', 'example.org');
        $this->artisan('insights:send --limit=20 --group=1')->assertSuccessful();
        $sent = Http::recorded();
        $this->assertSame($sent[0][0]->body(), $sent[2][0]->body());
        $this->assertStringContainsString('/api/v2/', $sent[2][0]->url());
        $this->assertStringContainsString('/api/v3/', $sent[1][0]->url());
        $this->assertSame(['state' => 'pending'], $sent[1][0]->data()['measurement']);
        $this->assertSame([], $this->reports->pending());
        $this->artisan('insights:send')->assertSuccessful();
        Http::assertSentCount(3);

        $this->travel(1)->day();
        config(['insights.schema_version' => 2]);
        $this->artisan('insights:send')->assertFailed();
        $this->artisan('insights:status')->expectsOutputToContain('backoff')->assertSuccessful();
        $this->travel(1)->minute();
        $this->artisan('insights:send')->assertSuccessful();
        $sent = Http::recorded();
        $this->assertSame($sent[3][0]->body(), $sent[4][0]->body());
        $this->assertStringContainsString('/api/v3/', $sent[4][0]->url());
        $this->assertSame(['state' => 'unavailable'], $sent[4][0]->data()['measurement']);
        $this->assertSame(['order.paid' => 1], $sent[4][0]->data()['events']);
        $this->assertSame(2, $sent[4][0]->data()['revision']);
        $this->assertSame([], $this->reports->pending());
    }

    public function test_a_legacy_day_still_requires_its_original_vocabulary_after_v3_opt_in(): void
    {
        config(['insights.schema_version' => 1]);
        $this->reports->record('example.org', now('UTC')->toDateString(), [
            'pages' => 'home', 'referrers' => 'direct', 'countries' => 'DE', 'devices' => 'tablet', 'browsers' => 'safari',
        ]);
        $this->travel(15)->minutes();
        config(['insights.schema_version' => 3, 'insights.pages' => []]);
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        $this->artisan('insights:send')->assertFailed();
        Http::assertNothingSent();
        config(['insights.pages' => ['home']]);
        $this->artisan('insights:review retry example.org 2026-12-29')->assertSuccessful();
        $this->artisan('insights:send')->assertSuccessful();
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/v1/')
            && $request->data()['devices'] === ['tablet' => 1] && $request->data()['contacts'] === 0
            && ! isset($request->data()['measurement']));
        $this->assertSame([], $this->reports->pending());
    }

    public function test_same_day_switches_in_either_direction_leave_the_outbox_untouched(): void
    {
        Http::fake();
        foreach ([2, 3] as $version) {
            config(['insights.project' => 'switch-'.$version, 'insights.schema_version' => $version]);
            Insights::recordEvent('order.confirmed', 'example.org');
            $rows = DB::table('amyla_insights_days')->where('project', Contract::project());
            $before = $rows->sole();
            config(['insights.schema_version' => $version === 3 ? 2 : 3]);
            try {
                Insights::recordEvent('order.confirmed', 'example.org');
                $this->fail('A UTC day cannot mix schemas.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('schemas', $exception->getMessage());
            }
            $this->artisan('insights:status')->expectsOutputToContain('midnight UTC')->assertSuccessful();
            $this->artisan('insights:doctor --connect')->expectsOutputToContain('midnight UTC')->assertFailed();
            $this->artisan('insights:send')->expectsOutputToContain('midnight UTC')->assertFailed();
            $this->assertEquals($before, $rows->sole());
        }
        Http::assertNothingSent();
    }

    public function test_a_slow_acknowledgement_cannot_erase_the_final_revision_or_publish_private_state(): void
    {
        $sample = json_decode(file_get_contents(__DIR__.'/../Fixtures/daily-v3.json'), true, flags: JSON_THROW_ON_ERROR);
        $day = now('UTC')->toDateString();
        $this->reports->measure('example.org', $day, static fn (array $totals) => array_replace(
            $totals, array_intersect_key($sample, $totals), ['measurement' => ['state' => 'pending']]
        ));
        $claim = iterator_to_array($this->reports->claim(1))[0];
        $this->assertSame(1, $claim['revision']);
        $complete = static fn (array $totals) => [...$totals, 'measurement' => $sample['measurement']];
        $this->assertFalse($this->reports->finalize('example.org', $day, $complete));
        $this->travel(1)->minute();
        config(['insights.enabled' => false, 'insights.send_enabled' => false]);
        $this->assertTrue($this->reports->finalize('example.org', $day, $complete));
        $this->assertFalse($this->reports->finalize('example.org', $day, $complete));
        $this->reports->settle($claim, Delivery::Accepted);
        $this->assertDatabaseHas('amyla_insights_days', ['revision' => 2, 'acknowledged' => 1]);
        config(['insights.enabled' => true, 'insights.send_enabled' => true]);
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        $this->artisan('insights:send')->assertSuccessful();
        $this->artisan('insights:send')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->data() == [...$sample, 'site' => 'example.org', 'date' => $day]);
        $this->assertSame([], $this->reports->pending());
    }

    public function test_an_invalid_measurement_rolls_back_both_the_counters_and_the_callback(): void
    {
        try {
            $this->reports->measure('example.org', '2026-12-29', static function (array $totals): array {
                DB::table('amyla_insights_measurement')->insert([
                    'environment' => 'testing', 'project' => 'example-site', 'site' => 'example.org', 'day' => '2026-12-29',
                    'encrypted_secret' => 'test-only', 'rules' => '{}',
                ]);

                return [...$totals, 'measurement' => ['state' => 'pending', 'visitor' => 'private']];
            });
            $this->fail('Unexpected private keys must abort the complete transaction.');
        } catch (LogicException) {
            $this->assertDatabaseEmpty('amyla_insights_days');
            $this->assertDatabaseEmpty('amyla_insights_measurement');
        }
    }

    public function test_doctor_checks_the_v3_dependencies_but_the_probe_is_still_only_a_v2_site_check(): void
    {
        Http::fake(fn () => Http::response(['status' => 'connected', 'project' => 'example-site', 'site' => 'example.org']));
        config(['insights.enabled' => false, 'insights.send_enabled' => false]);
        $this->artisan('insights:doctor')->expectsOutputToContain('(v3)')->assertSuccessful();
        Http::assertNothingSent();
        $this->artisan('insights:doctor --connect')->assertSuccessful();
        Http::assertSent(fn (Request $request) => $request->url() === 'http://127.0.0.1:8001/api/v2/apps/example-site/analytics/check'
            && $request->data() === ['site' => 'example.org']);
        $key = config('app.key');
        config(['app.key' => '']);
        $this->artisan('insights:doctor --connect')->assertFailed();
        config(['app.key' => $key, 'insights.measurement.goals' => ['customer@example.org']]);
        $this->artisan('insights:doctor --connect')->assertFailed();
        config(['insights.measurement.goals' => []]);
        Schema::drop('amyla_insights_visitors');
        $this->artisan('insights:doctor --connect')->expectsOutputToContain('migration')->assertFailed();
        Http::assertSentCount(1);
        $this->assertDatabaseEmpty('amyla_insights_days');
    }

    public function test_rollback_with_both_switches_off_erases_v3_visitors_and_preserves_a_final_retry(): void
    {
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        Route::get('/', fn () => response('Landing'))->middleware(TrackPageview::class);
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8']);
        $this->get('https://example.org/', ['User-Agent' => 'Mozilla/5.0 Mobile Chrome/142.1.23.456 Safari/537.36'])->assertOk();
        $this->assertDatabaseCount('amyla_insights_visitors', 1);
        $this->assertDatabaseCount('amyla_insights_measurement', 1);
        $this->travel(1)->minute();
        config(['insights.schema_version' => 2, 'insights.enabled' => false, 'insights.send_enabled' => false]);
        $this->artisan('insights:prune')->assertSuccessful();
        $this->assertDatabaseEmpty('amyla_insights_visitors');
        $this->assertDatabaseEmpty('amyla_insights_measurement');
        Http::assertNothingSent();
        config(['insights.enabled' => true, 'insights.send_enabled' => true]);
        $this->artisan('insights:send')->assertSuccessful();
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/v3/')
            && $request->data()['measurement'] === ['state' => 'suppressed']
            && $request->data()['revision'] === 2);
    }

    public function test_paused_production_schedule_closes_days_without_new_pageviews_or_delivery(): void
    {
        Http::fake();
        $this->app['env'] = 'production';
        config(['app.env' => 'production', 'app.debug' => false, 'insights.schedule' => true]);
        Insights::recordEvent('order.confirmed', 'example.org');
        config(['insights.send_enabled' => false]);
        $schedule = new Schedule;
        DeliverySchedule::register($schedule);
        [$task] = $schedule->events();
        $this->assertStringContainsString('insights:prune', $task->command);
        $this->assertSame('*/15 * * * *', $task->expression);
        $this->assertSame('UTC', $task->timezone);

        $this->travel(1)->minute();
        config(['insights.enabled' => false]);
        $this->artisan('insights:prune')->assertSuccessful();
        $this->artisan('insights:prune')->assertSuccessful();
        $row = DB::table('amyla_insights_days')->sole();
        $this->assertSame(2, $row->revision);
        $this->assertSame(0, $row->acknowledged);
        $this->assertSame(['state' => 'unavailable'], json_decode($row->totals, true)['measurement']);
        Http::assertNothingSent();
    }
}
