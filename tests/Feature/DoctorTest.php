<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\DailyReports;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\DatabaseTestCase;

final class DoctorTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'insights.schema_version' => 2,
            'insights.enabled' => false,
            'insights.token' => 'web_'.str_repeat('f', 64),
        ]);
    }

    public function test_probe_requires_explicit_opt_in_and_selects_only_a_configured_site(): void
    {
        Http::fake(fn () => Http::response(['site' => 'example.com', 'project' => 'example-site', 'status' => 'connected']));
        $this->pendingCommand('insights:doctor')->assertSuccessful();
        $this->pendingCommand('insights:doctor --connect')->assertExitCode(2);
        $this->pendingCommand('insights:doctor --connect --site=other.test')->assertExitCode(2);
        $this->pendingCommand('insights:doctor --site=example.com')->assertExitCode(2);
        Http::assertNothingSent();

        $this->pendingCommand('insights:doctor --connect --site=example.com')
            ->expectsOutput('Connected to project example-site for example.com. No counters sent.')
            ->doesntExpectOutputToContain(config('insights.token'))->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'http://127.0.0.1:8001/api/v2/apps/example-site/analytics/check'
            && $request->hasHeader('Authorization', 'Bearer '.config('insights.token'))
            && $request->data() === ['site' => 'example.com']);
        $this->assertDatabaseEmpty('amyla_insights_days');
    }

    public function test_probe_never_acknowledges_metrics_or_reflects_the_response(): void
    {
        config(['insights.sites' => ['example.org'], 'insights.enabled' => true, 'insights.send_enabled' => true]);
        app(DailyReports::class)->record('example.org', now('UTC')->toDateString(), null, ['order.confirmed']);
        $before = DB::table('amyla_insights_days')->sole();
        $connected = ['status' => 'connected', 'project' => 'example-site', 'site' => 'example.org'];
        Http::fakeSequence()
            ->push(['status' => 'accepted'])
            ->push([...$connected, 'project' => 'other'])
            ->push([...$connected, 'site' => 'other.test'])
            ->push([...$connected, 'extra' => 'private-debug-text'])
            ->push(json_encode($connected, JSON_THROW_ON_ERROR))
            ->push($connected, 302)
            ->push($connected, 401)
            ->push($connected, 429)
            ->push($connected, 503)
            ->push($connected);

        for ($i = 0; $i < 9; $i++) {
            $this->pendingCommand('insights:doctor --connect')->doesntExpectOutputToContain('private-debug-text')->assertFailed();
        }
        $this->pendingCommand('insights:doctor --connect')->assertSuccessful();
        Http::assertSentCount(10);
        $this->assertEquals($before, DB::table('amyla_insights_days')->sole());
    }

    public function test_invalid_config_and_non_loopback_lab_origins_cannot_probe(): void
    {
        Http::fake();
        foreach ([
            'insights.schema_version' => 1,
            'insights.driver' => 'unknown',
            'insights.token' => 'invalid',
            'insights.origin' => 'https://example.org',
            'insights.sites' => ['example.org', '/private'],
            'insights.project' => '../other',
            'app.env' => 'staging',
        ] as $key => $value) {
            $original = config($key);
            config([$key => $value]);
            $this->pendingCommand('insights:doctor --connect --site=example.org')->assertFailed();
            config([$key => $original]);
        }
        Http::assertNothingSent();
    }
}
