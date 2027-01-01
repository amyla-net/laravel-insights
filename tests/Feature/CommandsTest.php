<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\Delivery;
use Amyla\Insights\DeliveryAttempt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\DatabaseTestCase;

final class CommandsTest extends DatabaseTestCase
{
    private function setupSender(): void
    {
        config([
            'insights.send_enabled' => true,
            'insights.token' => 'web_'.str_repeat('b', 64),
            'insights.origin' => 'http://127.0.0.1:8001',
        ]);
    }

    public function test_deferred_upload_confirms_the_same_revision_after_an_uncertain_response(): void
    {
        $this->freezeTime();
        $this->setupSender();
        Http::fakeSequence()->pushStatus(503)->push(['status' => 'duplicate']);
        $day = $this->sample()['date'];
        app(DailyReports::class)->record('example.org', $day);
        Http::assertNothingSent();

        $this->pendingCommand('insights:send')->expectsOutput("example.org $day retry")->assertFailed();
        $this->pendingCommand('insights:send')->assertSuccessful();
        Http::assertSentCount(1);
        $this->travel(61)->seconds();
        $this->pendingCommand('insights:send')->expectsOutput("example.org $day duplicate")->assertSuccessful();
        $this->pendingCommand('insights:send')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertSame(Http::recorded()[0][0]->body(), Http::recorded()[1][0]->body());
        $this->assertDatabaseHas('amyla_insights_days', ['acknowledged' => 1, 'failures' => 0, 'lease' => null]);
    }

    public function test_throttling_defers_even_an_updated_total_until_after_the_server_minimum(): void
    {
        $this->travelTo('2026-12-26 12:00:00 UTC');
        $this->setupSender();
        Http::fakeSequence()->push('', 429, ['Retry-After' => '1800'])->push(['status' => 'accepted']);
        $reports = app(DailyReports::class);
        $reports->record('example.org', '2026-12-26');
        $this->pendingCommand('insights:send')->assertFailed();
        $reports->record('example.org', '2026-12-26');

        $this->travel(1799)->seconds();
        $this->pendingCommand('insights:send')->assertSuccessful();
        Http::assertSentCount(1);
        $this->travel(31)->seconds();
        $this->pendingCommand('insights:send')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertDatabaseHas('amyla_insights_days', ['acknowledged' => 2, 'failures' => 0, 'lease' => null]);
    }

    public function test_a_pause_published_during_delivery_leaves_the_next_day_unclaimed(): void
    {
        $this->travelTo('2026-12-29 12:00:00 UTC');
        $this->setupSender();
        $reports = app(DailyReports::class);
        $reports->record('example.org', '2026-12-28');
        $reports->record('example.org', '2026-12-29');
        Http::fake(function ($request) {
            if ($request['date'] === '2026-12-28') {
                // A parallel sender received Retry-After while this request was in flight.
                (new DeliveryAttempt(Delivery::Retry, 60))->deferProject();
            }

            return Http::response(['status' => 'accepted']);
        });

        $this->pendingCommand('insights:send')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('amyla_insights_days', ['day' => '2026-12-28', 'acknowledged' => 1]);
        $this->assertDatabaseHas('amyla_insights_days', [
            'day' => '2026-12-29', 'acknowledged' => 0, 'lease' => null, 'available_at' => 0, 'failures' => 0,
        ]);
        $this->travel(60)->seconds();
        $this->pendingCommand('insights:send')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertSame([], $reports->pending());
    }

    public function test_a_verified_zero_never_overwrites_a_day_and_rejections_need_review(): void
    {
        $this->freezeTime();
        $this->setupSender();
        $yesterday = now('UTC')->subDay()->toDateString();
        $today = now('UTC')->toDateString();
        Http::fakeSequence()->push(['status' => 'conflict'], 409)->push(['status' => 'accepted']);
        $this->pendingCommand("insights:review zero example.org $today")->assertFailed();
        $this->pendingCommand("insights:review zero example.org $yesterday")->assertSuccessful();
        $this->pendingCommand("insights:review zero example.org $yesterday")->assertFailed();
        $this->pendingCommand('insights:send')->assertFailed();
        $this->pendingCommand('insights:send')->assertSuccessful();
        Http::assertSentCount(1);
        $this->pendingCommand("insights:review retry example.com $yesterday")->assertFailed();
        $this->pendingCommand("insights:review retry example.org $yesterday")->assertSuccessful();
        $this->pendingCommand('insights:send')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertDatabaseHas('amyla_insights_days', ['revision' => 1, 'acknowledged' => 1]);
    }

    public function test_batch_limits_and_switches_are_checked_before_claiming_rows(): void
    {
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        foreach (Contract::sites() as $site) {
            app(DailyReports::class)->record($site, now('UTC')->toDateString());
        }
        $this->pendingCommand('insights:send')->assertSuccessful();
        config(['insights.send_enabled' => true, 'insights.token' => null]);
        $this->pendingCommand('insights:send')->assertFailed();
        $this->setupSender();
        foreach (['0', '-1', '21', 'ten'] as $limit) {
            $this->pendingCommand("insights:send --limit=$limit")->assertExitCode(2);
        }
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('amyla_insights_days')->whereNotNull('lease')->count());
        $this->pendingCommand('insights:send --limit=1')->assertSuccessful();
        Http::assertSentCount(1);
        $this->pendingCommand('insights:send')->assertSuccessful();
        Http::assertSentCount(2);
    }

    public function test_status_shows_actionable_blocked_reports_without_sending_or_printing_secrets(): void
    {
        $this->freezeTime();
        $this->setupSender();
        Http::fakeSequence()->pushStatus(401);
        $day = now('UTC')->toDateString();
        app(DailyReports::class)->record('example.org', $day);
        $this->pendingCommand('insights:send')->assertFailed();
        $this->pendingCommand('insights:status')
            ->expectsOutput('Capture: enabled')
            ->expectsOutput('Delivery configured: yes')
            ->expectsTable(['Site', 'UTC day', 'Revision', 'State'], [['example.org', $day, 1, 'rejected']])
            ->doesntExpectOutputToContain(config('insights.token'))
            ->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_expired_data_is_prunable_even_with_capture_disabled(): void
    {
        $this->freezeTime();
        app(DailyReports::class)->record('example.com', Contract::earliest());
        $this->travel(1)->day();
        config(['insights.enabled' => false]);
        $this->pendingCommand('insights:prune')->assertSuccessful();
        $this->assertDatabaseCount('amyla_insights_days', 0);
    }
}
