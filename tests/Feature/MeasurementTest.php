<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\DailyReports;
use Amyla\Insights\Http\Middleware\TrackPageview;
use Amyla\Insights\Insights;
use Amyla\Insights\Measurement;
use Amyla\Insights\RequestClassifier;
use Amyla\Insights\Visit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;

final class MeasurementTest extends DatabaseTestCase
{
    private const CHROME = 'Mozilla/5.0 Chrome/142.1.23.456 Safari/537.36';

    private const DOMAIN = 'https://example.org';

    private const DAYS = 'amyla_insights_measurement';

    private const VISITORS = 'amyla_insights_visitors';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-01 09:00:00 UTC');
        config([
            'insights.schema_version' => 3,
            'insights.measurement.goals' => ['contact.submitted'],
            'insights.measurement.exclude_attribute' => 'exclude',
            'insights.measurement.funnel' => [
                'name' => 'contact.v1', 'pages' => ['/', 'contact /contact'], 'goal' => 'contact.submitted',
            ],
        ]);
        Route::middleware(TrackPageview::class)->group(function (): void {
            Route::get('/', fn () => response('Landing'));
            Route::get('/contact', fn () => response('Contact'))->name('contact');
            Route::get('/article/{slug}', fn () => response('Article'))->name('article');
            Route::post('/send', function () {
                Insights::event('contact.submitted');
                Insights::event('contact.submitted');

                return redirect('/');
            });
            Route::get('/internal', function (Request $request) {
                $request->attributes->set('exclude', true);
                Insights::event('contact.submitted');

                return response('Internal');
            });
        });
        $this->withHeader('User-Agent', self::CHROME);
        $this->address(1);
    }

    private function address(int $last): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.'.$last]);
    }

    private function day(string $day = '2026-12-01', string $site = 'example.org'): array
    {
        return json_decode(DB::table('amyla_insights_days')->where('day', $day)->where('site', $site)->sole()->totals,
            true, flags: JSON_THROW_ON_ERROR);
    }

    private function finish(): array
    {
        $this->travelTo('2026-12-02 00:01:00 UTC');
        app(Measurement::class)->purge();
        $this->assertDatabaseEmpty(self::VISITORS);
        $this->assertDatabaseEmpty(self::DAYS);

        return $this->day()['measurement'];
    }

    public function test_daily_coverage_session_expiry_and_ordered_funnel_are_atomic(): void
    {
        $this->assertTrue(Measurement::ready());
        for ($i = 1; $i <= 10; $i++) {
            $this->address($i);
            $this->get(self::DOMAIN.'/')->assertOk();
            if ($i <= 5) {
                $this->travel(2)->minutes();
                $this->get(self::DOMAIN.'/contact')->assertOk();
                $this->post(self::DOMAIN.'/send')->assertRedirect();
                $this->post(self::DOMAIN.'/send')->assertRedirect();
            }
        }
        $this->assertSame(['state' => 'pending'], $this->day()['measurement']);
        $this->assertSame(15, $this->day()['views']);
        $this->assertSame(['contact.submitted' => 10], $this->day()['events']);
        $this->assertDatabaseCount(self::VISITORS, 10);
        $this->travel(30)->minutes();
        app(Measurement::class)->closeExpired();
        $this->assertFalse(DB::table(self::VISITORS)->whereNotNull('visit')->exists());
        $this->assertSame([
            'state' => 'complete', 'visitors' => 10, 'tracked_views' => 15, 'pageviews' => 15,
            'sessions' => 10, 'bounces' => 5, 'duration_seconds' => 600, 'browser_versions' => ['chrome.142' => 15],
            'conversions' => ['contact.submitted' => 5], 'funnel' => ['name' => 'contact.v1', 'steps' => [10, 5, 5]],
        ], $this->finish());
        app(Measurement::class)->purge();
        $this->assertSame(26, DB::table('amyla_insights_days')->sole()->revision);
    }

    public static function controls(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/measurement-controls.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $case) {
            yield $case['name'] => [$case];
        }
    }

    #[DataProvider('controls')]
    public function test_shared_measurement_examples_before_disclosure(array $case): void
    {
        foreach ($case['steps'] as [$time, $person, $kind, $value]) {
            $this->travelTo($case['date'].' '.$time.' UTC');
            if ($person === null) {
                Insights::recordEvent($value, 'example.org');

                continue;
            }
            $this->address($person === 'A' ? 1 : 2);
            if ($kind === 'page') {
                $this->get(self::DOMAIN.($value === 'landing' ? '/' : '/contact'))->assertOk();
            } else {
                $this->post(self::DOMAIN.'/send')->assertRedirect();
            }
        }
        $this->travel(30)->minutes();
        app(Measurement::class)->closeExpired();
        $expected = $case['after_close'];
        $this->assertSame($expected['requests'], $this->day()['views']);
        $this->assertSame($expected['events'], $this->day()['events']['contact.submitted'] ?? 0);
        $this->assertDatabaseCount(self::VISITORS, $expected['visitors']);
        $counts = DB::table(self::VISITORS)->get()->map(static fn ($row) => Visit::load($row)->counters)->all();
        foreach (['pageviews', 'bounces', 'sessions'] as $name) {
            $this->assertSame($expected[$name], array_sum(array_column($counts, $name)));
        }
        $this->assertSame($expected['duration_seconds_sum'], array_sum(array_column($counts, 'duration_seconds')));
        $this->assertSame($expected['converted_visitors'], count(array_filter(array_column($counts, 'converted'))));
        foreach ($expected['funnel_sessions'] as $index => $count) {
            $this->assertSame($count, array_sum(array_column(array_column($counts, 'steps'), $index)));
        }
        $this->assertSame(['state' => $expected['visitors'] ? 'suppressed' : 'unavailable'], $this->finish());
    }

    public function test_concrete_content_changes_advance_the_visit_without_persisting_parameters(): void
    {
        $this->get(self::DOMAIN.'/article/private-slug?email=private');
        $this->travel(1)->minute();
        $this->get(self::DOMAIN.'/article/private-slug?query=second');
        $this->travel(1)->minute();
        $this->get(self::DOMAIN.'/article/different-slug');
        $this->travel(10)->minutes();
        $this->get(self::DOMAIN.'/article/different-slug');
        $this->assertSame(['article /article/{slug}' => 4], $this->day()['pages']);
        $visit = Visit::load(DB::table(self::VISITORS)->sole());
        $visit->close();
        $this->assertSame(2, $visit->counters['pageviews']);
        $this->assertSame(120, $visit->counters['duration_seconds']);
        $raw = json_encode([DB::table(self::VISITORS)->get(), DB::table(self::DAYS)->get(), DB::table('amyla_insights_days')->get()]);
        foreach (['8.8.8.1', 'private', 'different-slug', '142.1.23.456', 'Mozilla', 'query='] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $raw);
        }
        $body = json_encode(iterator_to_array(app(DailyReports::class)->claim(1))[0]['payload']);
        $this->assertStringNotContainsString(DB::table(self::VISITORS)->sole()->visitor, $body);
        $this->assertStringNotContainsString(DB::table(self::DAYS)->sole()->encrypted_secret, $body);
    }

    public function test_reload_does_not_extend_session_or_attribute_a_late_event(): void
    {
        $this->get(self::DOMAIN.'/');
        $this->travel(29)->minutes();
        $this->get(self::DOMAIN.'/');
        $this->travel(1)->minute();
        $this->post(self::DOMAIN.'/send');
        $row = DB::table(self::VISITORS)->sole();
        $this->assertNull($row->visit);
        $this->assertSame([], Visit::load($row)->counters['converted']);
        $this->get(self::DOMAIN.'/');
        $this->travel(30)->minutes();
        app(Measurement::class)->closeExpired();
        $counters = Visit::load(DB::table(self::VISITORS)->sole())->counters;
        $this->assertSame(2, $counters['sessions']);
        $this->assertSame(2, $counters['bounces']);
        $this->assertSame(0, $counters['duration_seconds']);
    }

    public function test_early_success_cannot_complete_later_funnel_steps(): void
    {
        $this->get(self::DOMAIN.'/');
        $this->post(self::DOMAIN.'/send');
        $this->get(self::DOMAIN.'/contact');
        $this->travel(31)->minutes();
        $this->post(self::DOMAIN.'/send');
        $row = Visit::load(DB::table(self::VISITORS)->sole());
        $this->assertSame([1, 1, 0], $row->counters['steps']);
        $this->assertSame(['contact.submitted' => true], $row->counters['converted']);
    }

    public function test_opt_out_and_exclusions_precede_assignment(): void
    {
        foreach ([['DNT' => '1'], ['Sec-GPC' => '1'], ['Purpose' => 'prefetch'], ['User-Agent' => 'Crawler']] as $headers) {
            $this->get(self::DOMAIN.'/', $headers);
            $this->post(self::DOMAIN.'/send', [], $headers);
        }
        $this->get(self::DOMAIN.'/internal');
        $this->get(self::DOMAIN.'/?preview=1');
        $this->assertDatabaseEmpty('amyla_insights_days');
        $this->assertDatabaseEmpty(self::VISITORS);
        $this->assertDatabaseEmpty(self::DAYS);
    }

    public function test_ambiguous_proxy_or_private_address_has_only_base_counts(): void
    {
        $this->get(self::DOMAIN.'/', ['X-Forwarded-For' => '1.1.1.1']);
        $this->get(self::DOMAIN.'/', ['Forwarded' => 'for=1.1.1.1']);
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get(self::DOMAIN.'/');
        $this->assertDatabaseEmpty(self::VISITORS);
        $this->assertSame('', DB::table(self::DAYS)->sole()->encrypted_secret);
        $this->assertSame(3, $this->day()['views']);
        $this->assertSame(['state' => 'unavailable'], $this->finish());
    }

    public function test_trusted_single_address_and_ambiguous_chain(): void
    {
        $previous = Request::getTrustedProxies();
        $headers = Request::getTrustedHeaderSet();
        try {
            Request::setTrustedProxies(['192.168.10.1'], Request::HEADER_X_FORWARDED_FOR);
            $classifier = app(RequestClassifier::class);
            $request = Request::create(self::DOMAIN.'/', server: ['REMOTE_ADDR' => '192.168.10.1']);
            $this->assertNull($classifier->clientAddress($request));
            $request->headers->set('X-Forwarded-For', '8.8.8.8, 8.8.4.4');
            $this->assertNull($classifier->clientAddress($request));
            $request->headers->set('X-Forwarded-For', '8.8.8.8');
            $this->assertSame(inet_pton('8.8.8.8'), $classifier->clientAddress($request));
        } finally {
            Request::setTrustedProxies($previous, $headers);
        }
    }

    public function test_browser_family_major_and_device_class_only(): void
    {
        $cases = [
            ['Chrome/142.1.23.4 Edg/143.7', 'edge', '143', 'desktop'],
            ['CriOS/132.9.4 Mobile/15 Safari/604', 'chrome', '132', 'mobile'],
            ['Version/18.2 Mobile/15 Safari/605.1', 'safari', '18', 'mobile'],
            ['Tablet FxiOS/122.9 Safari/605.1', 'firefox', '122', 'mobile'],
            ['Chrome/120.3 EdgA/121.4', 'edge', '121', 'mobile'],
            ['Version/0.0 Safari/605.1', 'safari', null, 'desktop'],
            ['Safari/605.1', 'safari', null, 'desktop'],
            ['Chrome/133.0 OPR/66.1', 'other', null, 'other'],
            ['Chrome/128.3 Vivaldi/6.4', 'other', null, 'other'],
            ['Mozilla/5.0', 'other', null, 'other'],
        ];
        foreach ($cases as [$agent, $family, $major, $device]) {
            $request = Request::create(self::DOMAIN.'/', server: ['HTTP_USER_AGENT' => $agent]);
            $this->assertSame([$family, $major, $device], app(RequestClassifier::class)->visitorClass($request));
        }
        $tablet = Request::create(self::DOMAIN.'/', server: [
            'HTTP_USER_AGENT' => 'Mozilla/5.0 Chrome/142.0',
            'HTTP_SEC_CH_UA_MOBILE' => '?0', 'HTTP_SEC_CH_UA_FORM_FACTORS' => '"Tablet"',
        ]);
        $this->assertSame(['chrome', '142', 'mobile'], app(RequestClassifier::class)->visitorClass($tablet));
        $this->get(self::DOMAIN.'/');
        $this->get(self::DOMAIN.'/', ['User-Agent' => 'Mozilla/5.0 (unknown) Chrome/142.009.80', 'Accept-Language' => 'de']);
        $this->assertDatabaseCount(self::VISITORS, 1);
        $this->get(self::DOMAIN.'/', ['User-Agent' => 'Mozilla/5.0 Chrome/143.2']);
        $this->assertDatabaseCount(self::VISITORS, 2);
    }

    public function test_thresholds_consider_residual_groups_and_people(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $this->address($i);
            if ($i === 6) {
                $this->withHeader('User-Agent', 'Chrome/134.0');
            }
            $this->get(self::DOMAIN.'/');
            if ($i <= 5) {
                $this->get(self::DOMAIN.'/contact');
                $this->post(self::DOMAIN.'/send');
            }
        }
        $result = $this->finish();
        $this->assertSame(6, $result['visitors']);
        $this->assertSame([], $result['browser_versions']);
        $this->assertSame([], $result['conversions']);
        $this->assertArrayNotHasKey('funnel', $result);
    }

    public function test_secret_and_marker_do_not_bridge_days_or_domains(): void
    {
        $this->travelTo('2026-12-01 23:59:00 UTC');
        $this->get(self::DOMAIN.'/');
        $this->get('https://www.example.org/');
        $this->get('https://example.com/');
        $old = DB::table(self::VISITORS)->pluck('visitor');
        $this->assertCount(2, $old->unique());
        $this->travel(2)->minutes();
        $this->get(self::DOMAIN.'/');
        $this->assertDatabaseCount(self::VISITORS, 1);
        $this->assertFalse($old->contains(DB::table(self::VISITORS)->sole()->visitor));
        $this->assertDatabaseCount(self::DAYS, 1);
        $this->assertSame(['state' => 'suppressed'], $this->day()['measurement']);
        $this->assertSame(['state' => 'pending'], $this->day('2026-12-02')['measurement']);
    }

    public function test_lost_state_never_restarts_a_partial_day(): void
    {
        $this->get(self::DOMAIN.'/');
        DB::table(self::VISITORS)->delete();
        DB::table(self::DAYS)->delete();
        $this->get(self::DOMAIN.'/');
        $this->assertSame(2, $this->day()['views']);
        $this->assertDatabaseEmpty(self::VISITORS);
        $this->assertSame(['state' => 'unavailable'], $this->finish());
    }

    public function test_cleanup_after_capture_and_version_switch_off(): void
    {
        $this->get(self::DOMAIN.'/');
        config(['insights.enabled' => false, 'insights.schema_version' => 2]);
        $this->assertSame(['state' => 'suppressed'], $this->finish());
    }

    public function test_losing_just_the_visitors_table_contents_pauses_attribution(): void
    {
        $this->get(self::DOMAIN.'/');
        DB::table(self::VISITORS)->delete();
        $this->get(self::DOMAIN.'/');
        $this->assertSame(2, $this->day()['views']);
        $this->assertDatabaseEmpty(self::VISITORS);
        $this->assertSame(['state' => 'unavailable'], $this->finish());
    }

    public static function hiddenVersions(): iterable
    {
        yield 'minority version' => ['Chrome/134.0'];
        yield 'missing major' => ['Chrome/unknown'];
    }

    #[DataProvider('hiddenVersions')]
    public function test_one_visitor_with_five_requests_is_still_a_small_residual_group(string $agent): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->address($i);
            $this->get(self::DOMAIN.'/');
        }
        $this->address(10);
        for ($i = 1; $i <= 5; $i++) {
            $this->get(self::DOMAIN.'/', ['User-Agent' => $agent]);
        }
        for ($i = 11; $i <= 15; $i++) {
            $this->address($i);
            $this->get(self::DOMAIN.'/', ['User-Agent' => 'UnknownBrowser']);
        }
        $result = $this->finish();
        $this->assertSame(11, $result['visitors']);
        $this->assertSame([], $result['browser_versions']);
    }
}
