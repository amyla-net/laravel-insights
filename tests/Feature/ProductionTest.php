<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\Delivery;
use Amyla\Insights\Http\Middleware\TrackPageview;
use Amyla\Insights\Insights;
use Amyla\Insights\LiveHttp;
use Amyla\Insights\Transport;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\DatabaseTestCase;

final class ProductionTest extends DatabaseTestCase
{
    private const ORIGIN = 'https://collector.example.org';

    private const SECRET = 'AMYLA_INSIGHTS_LIVE_TOKEN';

    private string|false $originalToken;

    private string $token;

    private LiveHttp $http;

    private string $environmentPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->environmentPath = sys_get_temp_dir().'/amyla-insights-'.bin2hex(random_bytes(12));
        mkdir($this->environmentPath, 0700);
        app()->useEnvironmentPath($this->environmentPath)->loadEnvironmentFrom('.env');
        $this->freezeTime();
        Http::preventStrayRequests();
        Http::fake();
        $this->http = app(LiveHttp::class);
        $this->assertTrue($this->http->preventingStrayRequests());
        app()->instance(LiveHttp::class, $this->http);
        app()->instance('env', 'production');
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'insights.origin' => self::ORIGIN,
            'insights.send_enabled' => true,
        ]);
        $this->originalToken = getenv(self::SECRET, true);
        $this->token = 'web_prd_'.bin2hex(random_bytes(32));
        putenv(self::SECRET.'='.$this->token);
    }

    protected function tearDown(): void
    {
        putenv($this->originalToken === false ? self::SECRET : self::SECRET.'='.$this->originalToken);
        if (is_file($this->environmentPath.'/.env')) {
            // Only the fixture inside the private directory created in setUp().
            unlink($this->environmentPath.'/.env'); // nosemgrep: unlink-use
        }
        rmdir($this->environmentPath);
        parent::tearDown();
    }

    public function test_only_an_explicit_cli_probe_reaches_the_pinned_v2_check_before_activation(): void
    {
        config(['insights.schema_version' => 2, 'insights.enabled' => false, 'insights.send_enabled' => false]);
        $this->http->fake(fn () => Http::response(['site' => 'example.org', 'project' => 'example-site', 'status' => 'connected']));
        $this->pendingCommand('insights:doctor')->assertSuccessful();
        foreach (['insights.origin' => 'https://other.example.org', 'app.debug' => true, 'app.env' => 'staging'] as $key => $value) {
            $original = config($key);
            config([$key => $value]);
            $this->pendingCommand('insights:doctor --connect --site=example.org')->assertFailed();
            config([$key => $original]);
        }
        $this->http->assertNothingSent();
        $this->pendingCommand('insights:doctor --connect --site=example.org')
            ->doesntExpectOutputToContain($this->token)->assertSuccessful();
        $this->http->assertSentCount(1);
        $this->http->assertSent(fn (Request $request) => $request->url() === self::ORIGIN.'/api/v2/apps/example-site/analytics/check'
            && $request->hasHeader('Authorization', 'Bearer '.$this->token) && $request->data() === ['site' => 'example.org']);
        Http::assertNothingSent();
        $this->assertDatabaseEmpty('amyla_insights_days');
    }

    public function test_production_requires_explicit_capture_and_matching_environment_with_debug_off(): void
    {
        $this->http->fake();
        $transport = app(Transport::class);
        $this->assertTrue($transport->ready());
        foreach ([
            'app.debug' => [true, null, 'false'],
            'app.env' => ['testing', 'staging'],
            'insights.enabled' => [false, 1, 'true', null],
        ] as $key => $invalid) {
            $original = config($key);
            foreach ($invalid as $value) {
                config([$key => $value]);
                $this->assertFalse(Insights::enabled());
                $this->assertFalse($transport->ready());
                app(DailyReports::class)->record('example.org', $this->sample()['date']);
            }
            config([$key => $original]);
        }

        foreach (['staging', 'local', 'testing'] as $environment) {
            app()->instance('env', $environment);
            $this->assertFalse(Insights::storageAllowed());
            $this->assertFalse(Insights::enabled());
            $this->assertSame(Delivery::Unavailable, $transport->send($this->sample()));
            config(['app.env' => $environment]);
            $this->assertSame($environment !== 'staging', Insights::enabled());
            $this->assertSame(Delivery::Unavailable, $transport->send($this->sample()));
            config(['app.env' => 'production']);
        }
        $this->assertDatabaseEmpty('amyla_insights_days');
        $this->http->assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_no_live_request_can_use_the_lab_or_an_alternate_origin_or_credential(): void
    {
        $this->http->fake();
        $transport = app(Transport::class);
        foreach ([
            'http://127.0.0.1:8001', 'https://127.0.0.1', 'https://example.test',
            str_replace('https:', 'http:', self::ORIGIN), self::ORIGIN.':443',
            self::ORIGIN.'@example.test', self::ORIGIN.'.example.test', self::ORIGIN.'/',
            self::ORIGIN.'?query', self::ORIGIN.'#fragment', self::ORIGIN."\n",
        ] as $origin) {
            config(['insights.origin' => $origin]);
            $this->assertSame(Delivery::Unavailable, $transport->send($this->sample()));
        }
        config(['insights.origin' => self::ORIGIN, 'insights.token' => $this->token]);
        foreach (['web_'.str_repeat('a', 64), 'web_prd_'.str_repeat('F', 64), $this->token.'0', substr($this->token, 0, -1), ''] as $invalid) {
            putenv(self::SECRET.'='.$invalid);
            $this->assertFalse($transport->ready());
        }
        putenv(self::SECRET);
        app(DailyReports::class)->record('example.org', $this->sample()['date']);
        $this->pendingCommand('insights:send')->assertFailed();
        $this->assertDatabaseHas('amyla_insights_days', ['lease' => null, 'acknowledged' => 0, 'failures' => 0]);
        $this->http->assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_the_application_pin_itself_must_be_a_bare_https_dns_origin(): void
    {
        $this->http->fake();
        $transport = app(Transport::class);
        foreach ([
            null, false, [], '', 'http://collector.example.org', 'https://127.0.0.1',
            'https://[::1]', 'https://localhost', 'https://.example.org', 'https://collector..example.org',
            'https://private@collector.example.org', 'https://collector.example.org:443',
            self::ORIGIN.'/', self::ORIGIN.'?query', self::ORIGIN.'#fragment', self::ORIGIN."\n",
        ] as $invalid) {
            config(['insights.origin' => $invalid, 'insights.live_origin' => $invalid]);
            $this->assertSame(Delivery::Unavailable, $transport->send($this->sample()));
        }
        config(['insights.origin' => self::ORIGIN, 'insights.live_origin' => null]);
        $this->assertFalse($transport->ready());
        $this->http->assertNothingSent();
    }

    public function test_terminating_requests_only_write_allowed_https_hosts_even_with_a_configured_sender(): void
    {
        $this->http->fake();
        Route::get('/', static fn () => response('<p>Home</p>'))->name('home')->middleware(TrackPageview::class);
        Route::post('/contact', static function () {
            Insights::contactSucceeded();

            return response()->json(['sent' => true]);
        })->name('contact.submit')->middleware(TrackPageview::class);

        $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone) Safari/604.1');
        config(['insights.hosts' => [
            ...config('insights.hosts'),
            'beta.example.org' => 'example.org',
            'www.example.com' => 'example.org',
        ]]);
        $this->get('http://example.org/')->assertOk();
        $this->get('https://beta.example.org/')->assertOk();
        $this->get('https://www.example.com/')->assertOk();
        $this->get('https://example.org/', ['Sec-GPC' => '1'])->assertOk();
        $this->post('https://example.com/contact', [], ['DNT' => '1'])->assertOk();
        $this->assertDatabaseEmpty('amyla_insights_days');

        $this->get('https://www.example.org/?name=private')->assertOk();
        config(['insights.send_enabled' => false]);
        $this->get('https://example.org/')->assertOk();
        putenv(self::SECRET);
        $this->post('https://example.com/contact', ['message' => 'private'])->assertOk();
        $this->assertDatabaseCount('amyla_insights_days', 2);
        foreach (['example.org' => [2, 0], 'example.com' => [0, 1]] as $site => [$views, $contacts]) {
            $row = DB::table('amyla_insights_days')->where('site', $site)->sole();
            $totals = json_decode($row->totals, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('production', $row->environment);
            $this->assertSame([$views, $contacts], [$totals['views'], $totals['contacts']]);
            $this->assertStringNotContainsString('private', $row->totals);
        }
        $this->http->assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_the_live_client_is_isolated_and_the_scheduler_reads_rotated_process_credentials(): void
    {
        Event::fake([RequestSending::class, ResponseReceived::class, ConnectionFailed::class]);
        Http::globalOptions(['headers' => ['X-Application' => 'website']]);
        $settings = [];
        $this->http->fake(function (Request $request, array $options) use (&$settings) {
            $settings = $options;

            return Http::response(['status' => 'accepted']);
        });
        $this->assertNull($this->http->getDispatcher());
        $this->assertStringNotContainsString($this->token, serialize(config('insights')));
        $transport = app(Transport::class);
        $this->assertSame(Delivery::Accepted, $transport->send($this->sample()));
        $rotated = 'web_prd_'.bin2hex(random_bytes(32));
        putenv(self::SECRET.'='.$rotated);
        $this->assertSame(Delivery::Accepted, $transport->send($this->sample()));
        $this->http->assertSentInOrder([
            fn (Request $request) => $request->method() === 'POST'
                && $request->url() === self::ORIGIN.'/api/v1/apps/example-site/analytics/daily'
                && $request->hasHeader('Authorization', 'Bearer '.$this->token)
                && $request->hasHeader('Content-Type', 'application/json')
                && ! $request->hasHeader('X-Application')
                && $request->data() === $this->sample(),
            fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.$rotated),
        ]);
        $this->assertFalse($settings['allow_redirects']);
        $this->assertFalse($settings['debug']);
        $this->assertSame('', $settings['proxy']);
        $this->assertTrue($settings['verify']);
        $this->assertSame(5, $settings['connect_timeout']);
        $this->assertSame(30, $settings['timeout']);
        Event::assertNotDispatched(RequestSending::class);
        Event::assertNotDispatched(ResponseReceived::class);
        Http::assertNothingSent();
    }

    public function test_cloud_dotenv_works_without_loading_values_into_config_or_the_process(): void
    {
        putenv(self::SECRET);
        $this->http->fake(fn () => Http::response(['status' => 'accepted']));
        $path = app()->environmentFilePath();
        $transport = app(Transport::class);
        $this->assertFalse($transport->ready());
        file_put_contents($path, "AMYLA_TEST_PRIVATE=ignored\n".self::SECRET."=\"{$this->token}\" # Cloud\n");
        $this->assertTrue($transport->ready());
        $this->assertSame(Delivery::Accepted, $transport->send($this->sample()));
        $this->http->assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.$this->token));
        $this->assertFalse(getenv(self::SECRET, true));
        $this->assertFalse(getenv('AMYLA_TEST_PRIVATE', true));
        $this->assertArrayNotHasKey('AMYLA_TEST_PRIVATE', $_ENV);
        $this->assertArrayNotHasKey('AMYLA_TEST_PRIVATE', $_SERVER);
        $this->assertStringNotContainsString($this->token, serialize(config('insights')));

        // An explicitly empty process credential disables fallback to an old file.
        putenv(self::SECRET.'=');
        $this->assertFalse($transport->ready());
        putenv(self::SECRET);
        file_put_contents($path, 'OTHER='.$this->token."\n".self::SECRET.'=${OTHER}');
        $this->assertFalse($transport->ready());
        file_put_contents($path, self::SECRET.'="'.$this->token);
        $this->pendingCommand('insights:send')->doesntExpectOutputToContain($this->token)->assertFailed();
        $this->http->assertSentCount(1);
    }

    public function test_completed_only_schedule_sends_each_utc_day_after_midnight_and_retries_missed_days(): void
    {
        $this->travelTo('2026-12-26 23:59:59 UTC');
        $this->http->fakeSequence()->pushStatus(503)->push(['status' => 'accepted'])->push(['status' => 'duplicate']);
        $reports = app(DailyReports::class);
        $reports->record('example.org', '2026-12-26');
        $run = 'insights:send --limit=5 --completed';
        $this->pendingCommand($run)->assertSuccessful();
        $this->http->assertNothingSent();
        $this->travelTo('2026-12-27 00:15:00 UTC');
        $reports->record('example.org', '2026-12-27');
        $this->pendingCommand($run)->assertFailed();
        $this->assertDatabaseHas('amyla_insights_days', ['day' => '2026-12-26', 'failures' => 1]);
        $this->travel(6)->hours();
        $this->pendingCommand($run)->assertSuccessful();
        $this->pendingCommand($run)->assertSuccessful();
        $this->http->assertSentCount(2);
        $this->assertDatabaseHas('amyla_insights_days', ['day' => '2026-12-26', 'acknowledged' => 1]);
        $this->assertDatabaseHas('amyla_insights_days', ['day' => '2026-12-27', 'acknowledged' => 0, 'lease' => null]);
        $this->travel(1)->day();
        $this->pendingCommand($run)->assertSuccessful();
        $this->http->assertSentCount(3);
        $this->assertDatabaseHas('amyla_insights_days', ['day' => '2026-12-27', 'acknowledged' => 1]);
    }

    public function test_capture_and_sending_can_be_paused_without_disabling_inspection_or_retention(): void
    {
        $reports = app(DailyReports::class);
        $day = Contract::earliest();
        config(['insights.send_enabled' => false]);
        $reports->record('example.org', $day);
        $this->pendingCommand('insights:send')->assertSuccessful();
        $this->assertDatabaseHas('amyla_insights_days', ['revision' => 1, 'acknowledged' => 0]);

        config(['insights.enabled' => false, 'insights.send_enabled' => true]);
        $reports->record('example.org', $day);
        $this->pendingCommand('insights:send')->assertSuccessful();
        $this->pendingCommand('insights:status')
            ->expectsOutput('Capture: disabled')
            ->expectsOutput('Delivery configured: no')
            ->expectsTable(['Site', 'UTC day', 'Revision', 'State'], [['example.org', $day, 1, 'due']])
            ->assertSuccessful();
        $this->http->assertNothingSent();
        $this->travel(1)->day();
        $this->pendingCommand('insights:prune')->assertSuccessful();
        $this->assertDatabaseEmpty('amyla_insights_days');
    }

    public function test_a_stale_live_switch_blocks_production_activity_but_not_retention(): void
    {
        $reports = app(DailyReports::class);
        $reports->record('example.org', Contract::earliest());
        foreach ([true, false, null] as $legacy) {
            config(['insights.live_enabled' => $legacy]);
            $this->assertFalse(Insights::enabled());
            $this->assertFalse(app(Transport::class)->ready());
            $reports->record('example.org', $this->sample()['date']);
            $this->pendingCommand('insights:send')->assertSuccessful();
            $this->pendingCommand('insights:status')
                ->expectsOutput('Disable capture and delivery, remove insights.live_enabled from published configuration and rebuild the config cache.')
                ->assertSuccessful();
        }
        $this->http->assertNothingSent();
        $this->assertDatabaseCount('amyla_insights_days', 1);
        $this->travel(1)->day();
        $this->pendingCommand('insights:prune')->assertSuccessful();
        $this->assertDatabaseEmpty('amyla_insights_days');
    }

    public function test_a_cold_start_timeout_leaves_the_same_revision_durable_until_later_acknowledgement(): void
    {
        $day = $this->sample()['date'];
        $bodies = [];
        $this->http->fake(function (Request $request) use (&$bodies) {
            $bodies[] = $request->body();

            return count($bodies) === 1
                ? Http::failedConnection('Synthetic wake-up timeout '.$this->token)
                : Http::response(['status' => 'duplicate']);
        });
        app(DailyReports::class)->record('example.org', $day);
        $this->pendingCommand('insights:send')->expectsOutput("example.org $day retry")
            ->doesntExpectOutputToContain($this->token)->assertFailed();
        $this->assertDatabaseHas('amyla_insights_days', ['lease' => null, 'revision' => 1, 'acknowledged' => 0, 'failures' => 1]);
        $this->pendingCommand('insights:send')->assertSuccessful();
        $this->assertCount(1, $bodies);
        $this->travel(5)->minutes();
        config(['insights.send_enabled' => false]);
        $this->pendingCommand('insights:send')->assertSuccessful();
        $this->assertCount(1, $bodies);
        config(['insights.send_enabled' => true]);
        $this->pendingCommand('insights:send')->expectsOutput("example.org $day duplicate")->assertSuccessful();
        $this->pendingCommand('insights:send')->assertSuccessful();
        $this->assertCount(2, $bodies);
        $this->assertSame($bodies[0], $bodies[1]);
        $this->assertDatabaseHas('amyla_insights_days', ['revision' => 1, 'acknowledged' => 1, 'failures' => 0]);
    }

    public function test_status_delivery_and_pruning_cannot_cross_the_environment_boundary(): void
    {
        $this->http->fake(fn () => Http::response(['status' => 'accepted']));
        $day = Contract::earliest();
        $reports = app(DailyReports::class);
        app()->instance('env', 'testing');
        config(['app.env' => 'testing']);
        $reports->record('example.org', $day);
        app()->instance('env', 'production');
        config(['app.env' => 'production']);
        $reports->record('example.org', $day);
        $this->pendingCommand('insights:status')
            ->expectsTable(['Site', 'UTC day', 'Revision', 'State'], [['example.org', $day, 1, 'due']])
            ->doesntExpectOutputToContain($this->token)->assertSuccessful();
        $this->pendingCommand('insights:send')->assertSuccessful();
        $this->http->assertSentCount(1);
        $this->assertDatabaseHas('amyla_insights_days', ['environment' => 'production', 'acknowledged' => 1]);
        $this->assertDatabaseHas('amyla_insights_days', ['environment' => 'testing', 'acknowledged' => 0]);
        $this->travel(1)->day();
        config(['insights.enabled' => false, 'insights.send_enabled' => false]);
        $this->pendingCommand('insights:prune')->assertSuccessful();
        $this->assertDatabaseCount('amyla_insights_days', 1);
        $this->assertDatabaseHas('amyla_insights_days', ['environment' => 'testing']);
    }

    public function test_resuming_after_a_missed_schedule_prunes_only_expired_live_days_before_delivery(): void
    {
        $this->http->fake(fn () => Http::response(['status' => 'accepted']));
        $expired = Contract::earliest();
        $reports = app(DailyReports::class);
        $reports->record('example.org', $expired);
        $this->travel(1)->day();
        $retained = Contract::earliest();
        $reports->record('example.org', $retained);
        putenv(self::SECRET);
        $this->pendingCommand('insights:send')->assertFailed();
        $this->assertDatabaseMissing('amyla_insights_days', ['day' => $expired]);
        $this->assertDatabaseHas('amyla_insights_days', ['day' => $retained, 'acknowledged' => 0]);
        $this->http->assertNothingSent();
        putenv(self::SECRET.'='.$this->token);
        $this->pendingCommand('insights:send')->assertSuccessful();
        $this->http->assertSentCount(1);
        $this->assertDatabaseHas('amyla_insights_days', ['day' => $retained, 'acknowledged' => 1]);
    }

    public function test_rejected_credentials_stop_the_batch_and_leave_other_days_unclaimed(): void
    {
        $this->http->fakeSequence()->pushStatus(401)->push(['status' => 'accepted']);
        $day = $this->sample()['date'];
        foreach (Contract::sites() as $site) {
            app(DailyReports::class)->record($site, $day);
        }
        $this->pendingCommand('insights:send')->assertFailed();
        $this->http->assertSentCount(1);
        $this->assertDatabaseHas('amyla_insights_days', ['site' => 'example.com', 'blocked' => 'rejected']);
        $this->assertDatabaseHas('amyla_insights_days', ['site' => 'example.org', 'blocked' => null, 'lease' => null]);
    }
}
