<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\Contract;
use Amyla\Insights\Delivery;
use Amyla\Insights\Transport;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class AnalysisContractTest extends TestCase
{
    private array $report;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-29 12:00:00 UTC');
        config([
            'insights.schema_version' => 3,
            'insights.sites' => ['amyla.net'],
            'insights.enabled' => true,
            'insights.send_enabled' => true,
            'insights.token' => 'web_'.str_repeat('c', 64),
        ]);
        $this->report = json_decode(file_get_contents(__DIR__.'/../Fixtures/analysis-v3.json'), true, flags: JSON_THROW_ON_ERROR);
        Http::preventStrayRequests();
    }

    public function test_required_maps_remain_json_objects_including_when_suppressed(): void
    {
        $transport = app(Transport::class);
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        $this->assertSame(Delivery::Accepted, $transport->send($this->report));
        $analysis = &$this->report['measurement']['analysis'];
        $segment = &$analysis['segments']['spring.v1'];
        foreach (['entries', 'exits', 'hours', 'page_visitors'] as $map) {
            $analysis[$map] = [];
            $segment[$map] = [];
        }
        unset($segment['filters']['page']);
        $segment['conversions'] = [];
        unset($segment['funnel']);
        $this->assertSame(Delivery::Accepted, $transport->send($this->report));
        $sent = json_decode(Http::recorded()[1][0]->body(), false, flags: JSON_THROW_ON_ERROR);
        foreach (['entries', 'exits', 'hours', 'page_visitors'] as $map) {
            $this->assertIsObject($sent->measurement->analysis->{$map});
            $this->assertIsObject($sent->measurement->analysis->segments->{'spring.v1'}->{$map});
        }
        $this->assertIsObject($sent->measurement->analysis->segments->{'spring.v1'}->conversions);
        $analysis['segments'] = [];
        $this->assertSame(Delivery::Accepted, $transport->send($this->report));
        $this->assertStringContainsString('"segments":{}', Http::recorded()[2][0]->body());
    }

    public function test_unsupported_selectors_unknown_fields_and_impossible_or_disclosive_counts_stay_local(): void
    {
        Http::fake();
        $transport = app(Transport::class);
        $analysis = $this->report['measurement']['analysis'];
        $segment = $analysis['segments']['spring.v1'];
        $many = [];
        foreach (range(1, 17) as $i) {
            $many['version'.$i] = $segment;
        }
        foreach ([
            ['definition' => 'all'], ['definition' => 'private@test.invalid'], ['extra' => null], ['segments' => null],
            ['segments' => $many], ['segments' => ['all' => $segment]], ['segments' => ['abc' => null]],
            ['entries' => ['home /' => 4]], ['exits' => ['contact /contact' => 21]], ['page_visitors' => ['home /' => 17]],
            ['hours' => ['09' => 14, '10' => 25]], ['hours' => [9 => 20]], ['hours' => [24 => 20]],
            ['hours' => ['09' => '20']], ['hours' => ['09' => 18, '10' => 18]],
            ['entries' => ['other /unseen' => 10]], ['exits' => ['contact /contact' => 12]], ['page_visitors' => []],
        ] as $bad) {
            $report = $this->report;
            $report['measurement']['analysis'] = array_replace($analysis, $bad);
            $this->assertSame(Delivery::Rejected, $transport->send($report), json_encode($bad));
        }
        foreach ([
            ['filters' => []], ['filters' => ['channel' => 'private']], ['filters' => ['browser' => 'chrome']],
            ['filters' => ['source' => 'private@test.com']], ['filters' => ['utm_source' => 'click?id=1']],
            ['filters' => ['page' => 'home /']], ['filters' => ['page' => '/missing']],
            ['browser_versions' => []], ['visitors' => 4], ['sessions' => 19], ['tracked_views' => 41],
            ['duration_seconds' => 2500], ['duration_seconds' => -1], ['conversions' => ['unknown' => 5]],
            ['conversions' => ['contact.submitted' => 7]], ['funnel' => ['name' => 'other', 'steps' => [10, 5, 5]]],
            ['funnel' => null], ['funnel' => ['name' => 'contact.v1', 'steps' => [10, 5]]],
            ['page_visitors' => ['home /' => 10]], ['entries' => ['home /' => 4]], ['hours' => ['09' => 3]],
            ['hours' => ['09' => 13, '10' => 10]], ['bounces' => 5], ['pageviews' => 19],
        ] as $bad) {
            $report = $this->report;
            $report['measurement']['analysis']['segments']['spring.v1'] = array_replace($segment, $bad);
            $this->assertSame(Delivery::Rejected, $transport->send($report), json_encode($bad));
        }
        $report = $this->report;
        $report['measurement'] = ['state' => 'pending', 'analysis' => $analysis];
        $this->assertFalse(Contract::valid($report));
        $report['measurement'] = ['state' => 'suppressed', 'analysis' => $analysis];
        $this->assertFalse(Contract::valid($report));
        Http::assertNothingSent();
    }

    public function test_a_selector_must_publish_the_entire_matching_bucket_or_omit_the_segment(): void
    {
        foreach (['entry' => 'entries', 'exit' => 'exits', 'page' => 'page_visitors'] as $field => $map) {
            $report = $this->report;
            $segment = &$report['measurement']['analysis']['segments']['spring.v1'];
            $key = array_key_first($segment[$map]);
            $segment['filters'] = [$field => $key];
            $this->assertTrue(Contract::valid($report));
            $segment[$map] = [];
            $this->assertFalse(Contract::valid($report));
            $segment[$map] = [$key => 5];
            $this->assertFalse(Contract::valid($report));
            unset($segment);
        }
    }

    public function test_each_disjoint_session_combination_checks_the_remainder_and_excludes_page_selectors(): void
    {
        $report = $this->report;
        $groups = &$report['measurement']['analysis']['segments'];
        $other = [
            'filters' => ['channel' => 'organic'], 'visitors' => 9, 'sessions' => 9,
            'tracked_views' => 18, 'pageviews' => 18, 'duration_seconds' => 900,
            'bounces' => 0, 'entries' => [], 'exits' => [], 'hours' => [],
            'page_visitors' => [], 'conversions' => [],
        ];
        $groups['organic'] = $other;
        $this->assertFalse(Contract::valid($report));
        // A separate 10+10 combination does not make the 10+9 residual safe.
        $groups['other'] = [...$other, 'visitors' => 10, 'sessions' => 10, 'tracked_views' => 20, 'pageviews' => 20];
        $this->assertFalse(Contract::valid($report));
        unset($groups['other']);
        $groups['organic']['filters'] = ['page' => 'home /'];
        $groups['organic']['page_visitors'] = ['home /' => 9];
        $this->assertTrue(Contract::valid($report));

        // A broad overlapping filter cannot hide an unsafe combination of three narrow ones.
        $groups['organic'] = [...$other, 'visitors' => 5, 'sessions' => 5];
        $groups['broad'] = [...$groups['organic'], 'filters' => ['source' => 'google']];
        $this->assertTrue(Contract::valid($report));
        $groups['email'] = [...$other, 'filters' => ['channel' => 'email']];
        $this->assertFalse(Contract::valid($report));
    }

    public function test_complementary_counts_for_sessions_goals_and_funnel_steps_must_also_be_safe(): void
    {
        $report = $this->report;
        $day = &$report['measurement'];
        $day['visitors'] = $day['sessions'] = 16;
        $day['funnel']['steps'] = [16, 10, 10];
        $day['analysis']['entries'] = ['home /' => 10, 'contact /contact' => 6];
        $day['analysis']['exits'] = ['contact /contact' => 16];
        $day['analysis']['page_visitors'] = ['home /' => 16, 'contact /contact' => 16];
        $segment = &$day['analysis']['segments']['spring.v1'];
        $segment['filters'] = ['channel' => 'paid'];
        $segment['conversions'] = $segment['entries'] = $segment['page_visitors'] = [];
        unset($segment['funnel']);
        $this->assertTrue(Contract::valid($report));
        foreach ([
            ['entries' => ['home /' => 5]],
            ['entries' => ['home /' => 5, 'contact /contact' => 5]],
            ['conversions' => ['contact.submitted' => 5]],
            ['funnel' => ['name' => 'contact.v1', 'steps' => [10, 5, 5]]],
        ] as $invalid) {
            $old = $segment;
            $segment = array_replace($old, $invalid);
            $this->assertFalse(Contract::valid($report), json_encode($invalid));
            $segment = $old;
        }
    }
}
