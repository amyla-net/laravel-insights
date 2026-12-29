<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\AnalysisRules;
use Amyla\Insights\Http\Middleware\TrackPageview;
use Amyla\Insights\Insights;
use Amyla\Insights\Measurement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\DatabaseTestCase;
use Tests\Fixtures\AnalysisDay;

final class AnalysisTest extends DatabaseTestCase
{
    use AnalysisDay;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-29 09:00:00 UTC');
        config([
            'insights.schema_version' => 3,
            'insights.sites' => ['example.org'],
            'insights.token' => 'web_'.str_repeat('c', 64),
            'insights.send_enabled' => true,
        ]);
        Http::preventStrayRequests();
    }

    public function test_the_full_approved_example_is_generated_by_the_scheduler(): void
    {
        Http::fakeSequence()->push(['status' => 'accepted'])->push(['status' => 'accepted'])->push(['status' => 'duplicate']);
        $this->runAnalysisDay('example.org');
        Http::assertSentCount(3);
        $sent = Http::recorded();
        $this->assertSame(['state' => 'pending'], $sent[0][0]->data()['measurement']);
        $this->assertSame($sent[1][0]->body(), $sent[2][0]->body());
    }

    private function prepare(array $segments = []): void
    {
        config([
            'insights.measurement.funnel' => [
                'name' => 'contact.v1', 'pages' => ['home /', 'contact /contact'], 'goal' => 'contact.submitted',
            ],
            'insights.measurement.analysis' => ['definition' => 'acquisition.v1', 'segments' => $segments],
        ]);
        Route::middleware(TrackPageview::class)->group(static function (): void {
            Route::get('/', fn () => response('Landing'))->name('home');
            Route::get('/contact', fn () => response('Contact'))->name('contact');
            Route::get('/private/{id}', fn () => response('Article'))->name('article');
            Route::post('/send', static function () {
                Insights::contactSucceeded();

                return redirect('/');
            });
        });
        $this->withHeader('User-Agent', 'Mozilla/5.0 Mobile Chrome/142.1.23.456 Safari/537.36');
    }

    private function visitor(int $visitor): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.'.$visitor]);
    }

    private function finish(): array
    {
        $this->travelTo('2026-12-30 00:04:00 UTC');
        $this->artisan('insights:prune')->assertSuccessful();
        $this->assertDatabaseEmpty('amyla_insights_visitors');
        $this->assertDatabaseEmpty('amyla_insights_measurement');

        return json_decode(DB::table('amyla_insights_days')->sole()->totals, true, flags: JSON_THROW_ON_ERROR)['measurement'];
    }

    public function test_a_returning_visitor_keeps_the_first_touch_for_each_session_and_a_success_cannot_move_to_a_later_page(): void
    {
        $this->prepare([
            'google.contact' => ['channel' => 'organic', 'source' => 'google', 'entry' => 'home /',
                'exit' => 'contact /contact', 'page' => 'contact /contact'],
            'direct' => ['channel' => 'direct'],
        ]);
        for ($i = 1; $i <= 10; $i++) {
            $this->visitor($i);
            $this->get('https://example.org/', ['Referer' => 'https://google.com/search?q=private']);
            if ($i <= 5) {
                $this->post('https://example.org/send');
            }
        }
        $this->travel(1)->minute();
        for ($i = 1; $i <= 10; $i++) {
            $this->visitor($i);
            $this->get('https://example.org/contact?utm_medium=ignored', ['Referer' => 'https://example.org/']);
            if ($i > 5) {
                $this->post('https://example.org/send');
                $this->post('https://example.org/send');
            }
        }
        $this->travel(30)->minutes();
        for ($i = 1; $i <= 10; $i++) {
            $this->visitor($i);
            $this->get('https://example.org/');
            $this->post('https://example.org/send');
        }

        $this->travel(30)->minutes();
        app(Measurement::class)->closeExpired();
        $attributed = DB::table('amyla_insights_visitors')->pluck('counters')->filter(static fn (string $json) => isset(
            json_decode($json, true, flags: JSON_THROW_ON_ERROR)['analysis']['google.contact']['converted']['contact.submitted']
        ));
        $this->assertCount(5, $attributed);
        $day = $this->finish();
        $this->assertSame(10, $day['visitors']);
        $this->assertSame(20, $day['sessions']);
        $this->assertSame(['contact.submitted' => 10], $day['conversions']);
        $this->assertSame(['home /' => 20], $day['analysis']['entries']);
        $this->assertSame(['contact /contact' => 10, 'home /' => 10], $day['analysis']['exits']);
        $google = $day['analysis']['segments']['google.contact'];
        $this->assertSame(10, $google['visitors']);
        $this->assertSame(10, $google['sessions']);
        $this->assertSame(20, $google['pageviews']);
        $this->assertSame(600, $google['duration_seconds']);
        $this->assertSame(['contact /contact' => 10], $google['page_visitors']);
        // The global nonconverter count is zero. A cross-session comparison would be ambiguous.
        $this->assertSame([], $google['conversions']);
        $this->assertSame([10, 10, 5], $google['funnel']['steps']);
        $direct = $day['analysis']['segments']['direct'];
        $this->assertSame(10, $direct['visitors']);
        $this->assertSame(10, $direct['bounces']);
        $this->assertSame(['contact.submitted' => 10], $direct['conversions']);
        $this->assertArrayNotHasKey('funnel', $direct);
    }

    public function test_utc_hours_count_reloads_while_page_audiences_and_sessions_stay_distinct(): void
    {
        $this->prepare(['news' => ['source' => 'newsletter']]);
        config(['insights.measurement.analysis.referrers' => ['news.example.org' => ['channel' => 'email', 'source' => 'newsletter']]]);
        $this->travelTo('2026-12-29 09:59:30 UTC');
        for ($i = 1; $i <= 5; $i++) {
            $this->visitor($i);
            $this->get('https://example.org/private/secret', ['Referer' => 'https://news.example.org/article']);
        }
        $this->travel(1)->minute();
        for ($i = 1; $i <= 5; $i++) {
            $this->visitor($i);
            $this->get('https://example.org/private/secret?token=hidden');
        }
        $day = $this->finish();
        $segment = $day['analysis']['segments']['news'];
        $this->assertSame(10, $segment['tracked_views']);
        $this->assertSame(5, $segment['pageviews']);
        $this->assertSame(0, $segment['duration_seconds']);
        $this->assertSame(['09' => 5, '10' => 5], $segment['hours']);
        $this->assertSame(['article /private/{id}' => 5], $segment['page_visitors']);
    }

    public function test_only_a_complete_exact_campaign_can_select_approved_aliases_and_raw_values_are_never_stored(): void
    {
        $tags = [
            'utm_source' => 'source-raw', 'utm_medium' => 'medium-raw', 'utm_campaign' => 'campaign-raw',
            'utm_content' => 'content-raw', 'utm_term' => 'term-raw',
        ];
        $labels = [
            'channel' => 'paid', 'source' => 'google', 'utm_source' => 'search', 'utm_medium' => 'ads',
            'utm_campaign' => 'spring', 'utm_content' => 'blue', 'utm_term' => 'sale',
        ];
        $this->prepare(['approved' => $labels]);
        config(['insights.measurement.analysis.campaigns' => [['match' => $tags, 'labels' => $labels]]]);
        $rules = AnalysisRules::compile(config('insights.measurement.analysis'));
        $query = http_build_query(array_reverse($tags));
        $touch = fn (string $query) => AnalysisRules::firstTouch(Request::create('https://example.org/?'.$query), 'google.com', $rules);
        $this->assertSame($labels, $touch($query.'&gclid=discarded'));
        foreach (['utm_source=source-raw', $query.'&utm_source=bogus', $query.'&utm_other=bogus',
            $query.'&utm_source[]=x', 'utm_term=user%40example.org', 'utm_medium=unapproved', 'utm_term=%FF'] as $bad) {
            $this->assertSame(['channel' => 'other', 'source' => 'other'], $touch($bad));
        }
        for ($i = 1; $i <= 5; $i++) {
            $this->visitor($i);
            $this->get('https://example.org/private/hidden?'.$query.'&gclid=discarded');
            // A configuration reload cannot change the approved names halfway through a day.
            config(['insights.measurement.analysis' => ['definition' => 'next.v2']]);
        }
        $rows = json_encode([DB::table('amyla_insights_days')->get(), DB::table('amyla_insights_visitors')->get(),
            DB::table('amyla_insights_measurement')->get()]);
        foreach ([...array_values($tags), 'hidden', 'discarded', '8.8.8.', 'Mozilla/', '142.1.23.456'] as $raw) {
            $this->assertStringNotContainsString($raw, $rows);
        }
        $analysis = $this->finish()['analysis'];
        $this->assertSame('acquisition.v1', $analysis['definition']);
        $this->assertSame($labels, $analysis['segments']['approved']['filters']);
        $this->assertSame(5, $analysis['segments']['approved']['visitors']);
    }

    public function test_small_remainders_and_repeated_visits_by_one_person_cannot_expose_a_group(): void
    {
        $this->prepare(['direct' => ['channel' => 'direct'], 'organic' => ['channel' => 'organic']]);
        for ($i = 1; $i <= 5; $i++) {
            $this->visitor($i);
            $this->get('https://example.org/');
        }
        $this->visitor(6);
        for ($visit = 0; $visit < 5; $visit++) {
            $this->get('https://example.org/contact', ['Referer' => 'https://google.com/']);
            $this->travel(30)->minutes();
        }
        $day = $this->finish();
        $this->assertSame(6, $day['visitors']);
        $this->assertSame(10, $day['sessions']);
        foreach (['entries', 'exits', 'hours', 'page_visitors', 'segments'] as $key) {
            $this->assertSame([], $day['analysis'][$key]);
        }
    }

    public function test_overlapping_selectors_cannot_expose_small_intersections(): void
    {
        $this->prepare(['home' => ['page' => 'home /'], 'contact' => ['page' => 'contact /contact']]);
        for ($i = 1; $i <= 10; $i++) {
            $this->visitor($i);
            if ($i <= 5) {
                $this->get('https://example.org/');
            }
            if ($i <= 4 || $i === 6) {
                $this->get('https://example.org/contact');
            }
            if ($i > 6) {
                $this->get('https://example.org/private/item');
            }
        }
        $day = $this->finish();
        $this->assertSame(10, $day['visitors']);
        $this->assertSame([], $day['analysis']['segments']);
    }

    public function test_too_many_route_patterns_drop_only_optional_analysis(): void
    {
        $this->prepare();
        $measurement = app(Measurement::class);
        for ($i = 1; $i <= 129; $i++) {
            $request = Request::create("https://example.org/page-$i", server: [
                'REMOTE_ADDR' => '8.8.8.'.min($i, 5), 'HTTP_USER_AGENT' => 'Mozilla/5.0 Mobile Chrome/142.1',
            ]);
            $measurement->record($request, 'example.org', now('UTC')->toDateTimeImmutable(), [
                'pages' => "/page-$i", 'referrers' => 'direct', 'countries' => 'DE', 'devices' => 'mobile', 'browsers' => 'chrome',
            ], []);
        }
        $day = $this->finish();
        $this->assertSame('complete', $day['state']);
        $this->assertSame(129, $day['tracked_views']);
        $this->assertArrayNotHasKey('analysis', $day);
    }

    public function test_configuration_rejects_unsafe_selectors_and_duplicate_campaigns(): void
    {
        $campaign = ['match' => ['utm_source' => 'news'], 'labels' => ['channel' => 'email', 'source' => 'newsletter']];
        $segments = [];
        for ($i = 1; $i <= 17; $i++) {
            $segments['filter'.$i] = ['channel' => 'direct'];
        }
        foreach ([
            ['definition' => 'all'], ['unexpected' => true], ['segments' => $segments], ['segments' => ['all' => ['channel' => 'direct']]],
            ['segments' => ['x' => ['country' => 'DE']]], ['segments' => ['x' => ['device' => 'mobile']]],
            ['segments' => ['x' => ['browser' => 'chrome']]], ['segments' => ['x' => ['channel' => 'bad']]],
            ['segments' => ['x' => ['page' => '/secret?token']]], ['segments' => ['x' => ['utm_term' => 'private@domain.test']]],
            ['campaigns' => [$campaign, $campaign]], ['referrers' => ['example.org' => ['channel' => 'other']]],
        ] as $invalid) {
            config(['insights.measurement.analysis' => $invalid + ['definition' => 'test.v1']]);
            $this->assertFalse(Measurement::ready());
        }
    }

    public function test_one_returning_visitor_cannot_create_a_small_hidden_remainder_by_repeating_visits(): void
    {
        $this->prepare(['home' => ['entry' => 'home /']]);
        for ($i = 1; $i <= 5; $i++) {
            $this->visitor($i);
            $this->get('https://example.org/');
        }
        for ($i = 1; $i <= 5; $i++) {
            $this->travel(30)->minutes();
            $this->get('https://example.org/contact');
        }
        $day = $this->finish();
        $this->assertSame(5, $day['visitors']);
        $this->assertSame(10, $day['sessions']);
        $this->assertSame([], $day['analysis']['segments']);
        $this->assertSame([], $day['analysis']['entries']);
        $this->assertSame([], $day['analysis']['exits']);
    }

    public function test_missing_optional_counters_preserve_the_base_report_and_do_not_block_erasure(): void
    {
        $this->prepare(['home' => ['entry' => 'home /']]);
        for ($i = 1; $i <= 5; $i++) {
            $this->visitor($i);
            $this->get('https://example.org/');
        }
        $this->travel(30)->minutes();
        app(Measurement::class)->closeExpired();
        $row = DB::table('amyla_insights_visitors')->first();
        $counters = json_decode($row->counters, true, flags: JSON_THROW_ON_ERROR);
        unset($counters['analysis']['all']['hours']);
        DB::table('amyla_insights_visitors')->where('visitor', $row->visitor)
            ->update(['counters' => json_encode($counters, JSON_THROW_ON_ERROR)]);
        $day = $this->finish();
        $this->assertSame('complete', $day['state']);
        $this->assertSame(5, $day['visitors']);
        $this->assertArrayNotHasKey('analysis', $day);
    }

    private function sourceSessions(int $extra, bool $distinct): array
    {
        $this->prepare(['paid' => ['channel' => 'paid'], 'organic' => ['channel' => 'organic']]);
        config(['insights.measurement.analysis.referrers' => ['ads.example.org' => ['channel' => 'paid', 'source' => 'ad']]]);
        for ($i = 1; $i <= 10; $i++) {
            $this->visitor($i);
            $this->get('https://example.org/', ['Referer' => $i <= 5 ? 'https://ads.example.org/' : 'https://google.com/']);
        }
        for ($i = 1; $i <= $extra; $i++) {
            $this->travel(30)->minutes();
            $this->visitor($distinct ? $i : 1);
            $this->get('https://example.org/', ['Referer' => 'https://blog.example.org/']);
        }

        return $this->finish();
    }

    public function test_a_single_unselected_return_session_cannot_be_recovered_by_subtracting_two_segments(): void
    {
        $day = $this->sourceSessions(1, false);
        $this->assertSame(11, $day['sessions']);
        $this->assertSame(10, $day['visitors']);
        $this->assertSame([], $day['analysis']['segments']);
    }

    public function test_five_unselected_sessions_by_one_contributor_still_withhold_the_partition(): void
    {
        $day = $this->sourceSessions(5, false);
        $this->assertSame(15, $day['sessions']);
        $this->assertSame([], $day['analysis']['segments']);
    }

    public function test_a_returning_session_partition_with_five_contributors_is_eligible(): void
    {
        $day = $this->sourceSessions(5, true);
        $this->assertSame(15, $day['sessions']);
        $this->assertSame(5, $day['analysis']['segments']['paid']['sessions']);
        $this->assertSame(5, $day['analysis']['segments']['organic']['sessions']);
    }

    public function test_a_route_selector_must_be_withheld_when_its_implicitly_known_count_is_unsafe(): void
    {
        $this->prepare([
            'by.entry' => ['channel' => 'paid', 'entry' => 'home /'],
            'by.exit' => ['channel' => 'paid', 'exit' => 'home /'],
            'by.page' => ['channel' => 'paid', 'page' => 'home /'],
        ]);
        config(['insights.measurement.analysis.referrers' => ['ads.example.org' => ['channel' => 'paid', 'source' => 'ad']]]);
        for ($i = 1; $i <= 11; $i++) {
            $this->visitor($i);
            $this->get('https://example.org/'.($i <= 6 ? '' : 'contact'), $i <= 5 ? ['Referer' => 'https://ads.example.org/'] : []);
        }
        $analysis = $this->finish()['analysis'];
        $this->assertSame(6, $analysis['entries']['home /']);
        $this->assertSame([], $analysis['segments']);
    }

    public function test_subtracting_a_safe_paid_bucket_must_not_reveal_one_unpaid_visitor_or_nonconverter(): void
    {
        $this->prepare(['paid' => ['channel' => 'paid']]);
        config(['insights.measurement.analysis.referrers' => ['ads.example.org' => ['channel' => 'paid', 'source' => 'ad']]]);
        for ($i = 1; $i <= 16; $i++) {
            $this->visitor($i);
            $home = $i <= 5 || ($i > 10 && $i <= 15);
            $this->get('https://example.org/'.($home ? '' : 'contact'), $i <= 10 ? ['Referer' => 'https://ads.example.org/'] : []);
            if ($home) {
                $this->post('https://example.org/send');
            }
        }
        $day = $this->finish();
        $this->assertSame(10, $day['conversions']['contact.submitted']);
        $this->assertSame(10, $day['analysis']['entries']['home /']);
        $paid = $day['analysis']['segments']['paid'];
        $this->assertSame(10, $paid['sessions']);
        $this->assertSame([], $paid['conversions']);
        $this->assertSame([], $paid['entries']);
        $this->assertSame([], $paid['exits']);
        $this->assertSame([], $paid['page_visitors']);
    }

    public function test_transition_differences_do_not_expose_a_single_drop_outside_the_selected_funnel(): void
    {
        $this->prepare(['paid' => ['channel' => 'paid']]);
        config(['insights.measurement.analysis.referrers' => ['ads.example.org' => ['channel' => 'paid', 'source' => 'ad']]]);
        for ($i = 1; $i <= 16; $i++) {
            $this->visitor($i);
            $this->get('https://example.org/', $i <= 10 ? ['Referer' => 'https://ads.example.org/'] : []);
            if ($i <= 5 || ($i > 10 && $i <= 15)) {
                $this->get('https://example.org/contact');
                $this->post('https://example.org/send');
            }
        }
        $day = $this->finish();
        $this->assertSame([16, 10, 10], $day['funnel']['steps']);
        $this->assertArrayNotHasKey('funnel', $day['analysis']['segments']['paid']);
    }
}
