<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\Contract;
use Amyla\Insights\Delivery;
use Amyla\Insights\Insights;
use Amyla\Insights\Transport;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class MeasurementContractTest extends TestCase
{
    private array $report;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-28 00:01:00 UTC');
        config([
            'insights.schema_version' => 3,
            'app.url' => 'https://www.amyla.net',
            'insights.sites' => null,
            'insights.enabled' => true,
            'insights.send_enabled' => true,
            'insights.token' => 'web_'.str_repeat('c', 64),
        ]);
        $this->report = json_decode(file_get_contents(__DIR__.'/../Fixtures/daily-v3.json'), true, flags: JSON_THROW_ON_ERROR);
        Http::preventStrayRequests();
    }

    public function test_v3_requires_explicit_opt_in_and_the_receiver_fixture_round_trips(): void
    {
        $transport = app(Transport::class);
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        foreach (['3', true, null, 3.0, 0, 4] as $invalid) {
            config(['insights.schema_version' => $invalid]);
            $this->assertFalse(Insights::enabled());
            $this->assertFalse(Contract::valid($this->report));
        }
        config(['insights.schema_version' => 2]);
        $this->assertSame(Delivery::Rejected, $transport->send($this->report));
        Http::assertNothingSent();

        config(['insights.schema_version' => 3]);
        $this->assertSame(['amyla.net'], Contract::sites());
        $this->assertTrue(Contract::valid($this->report));
        $this->assertSame(Delivery::Accepted, $transport->send($this->report));
        Http::assertSent(fn (Request $request) => $request->url() === 'http://127.0.0.1:8001/api/v3/apps/example-site/analytics/daily'
            && $request->data() === $this->report);
    }

    public function test_empty_detail_maps_are_objects_and_the_funnel_is_optional(): void
    {
        $report = $this->report;
        unset($report['measurement']['funnel']);
        $report['measurement']['browser_versions'] = [];
        $report['measurement']['conversions'] = [];
        $report['events'] = [];
        Http::fake(fn () => Http::response(['status' => 'duplicate']));
        $this->assertSame(Delivery::Duplicate, app(Transport::class)->send($report));
        Http::assertSent(fn (Request $request) => str_contains($request->body(), '"browser_versions":{}')
            && str_contains($request->body(), '"conversions":{}') && str_contains($request->body(), '"events":{}'));
    }

    public function test_no_detail_escapes_until_the_utc_day_closes(): void
    {
        $today = [...$this->report, 'date' => now('UTC')->toDateString()];
        $this->assertFalse(Contract::valid($today));
        $this->assertTrue(Contract::valid([...$today, 'measurement' => ['state' => 'pending']]));
        $this->assertTrue(Contract::valid([...$today, 'measurement' => ['state' => 'unavailable']]));
        $this->assertFalse(Contract::valid([...$today, 'measurement' => ['state' => 'suppressed']]));
        $this->assertTrue(Contract::valid([...$this->report, 'measurement' => ['state' => 'suppressed']]));
        Http::fake();
        foreach ([
            null, [], ['state' => 'unknown'], ['state' => 'pending', 'visitors' => 5],
            ['state' => 'unavailable', 'visitor' => 'hidden'], ['state' => 'suppressed', 'visitors' => null],
        ] as $invalid) {
            $this->assertSame(Delivery::Rejected, app(Transport::class)->send([...$this->report, 'measurement' => $invalid]));
        }
        Http::assertNothingSent();
    }

    public function test_impossible_or_identifying_totals_are_rejected_before_delivery(): void
    {
        $bad = [
            ['visitor' => 'hidden'], ['rules' => []], ['state' => 'pending'],
            ['visitors' => 4], ['visitors' => 16], ['visitors' => 10.0], ['sessions' => 9],
            ['tracked_views' => 20], ['tracked_views' => 31], ['bounces' => 8], ['bounces' => 15], ['bounces' => 16],
            ['duration_seconds' => -1], ['duration_seconds' => 1799 * 6 + 1], ['duration_seconds' => '634'],
            ['browser_versions' => null], ['browser_versions' => ['chrome.142.2' => 10]],
            ['browser_versions' => ['other.120' => 5]], ['browser_versions' => ['chrome.012' => 5]],
            ['browser_versions' => ['chrome.142' => 4]], ['browser_versions' => ['chrome.142' => 16]],
            ['browser_versions' => ['chrome.142' => 14, 'chrome.141' => 10]],
            ['browser_versions' => ['chrome.142' => 20]], ['browser_versions' => ['safari.18' => 11]],
            ['conversions' => ['contact.submitted' => 4]], ['conversions' => ['contact.submitted' => 6]],
            ['conversions' => ['contact.submitted' => 10]], ['conversions' => ['other' => 5]],
            ['conversions' => null], ['funnel' => null], ['funnel' => ['name' => 'x', 'steps' => [10]]],
            ['funnel' => ['name' => 'x', 'steps' => [13, 5]]], ['funnel' => ['name' => 'x', 'steps' => [10, 9]]],
            ['funnel' => ['name' => 'x', 'steps' => [5, 10]]], ['funnel' => ['name' => 'x', 'steps' => [10, 4]]],
            ['funnel' => ['name' => 'x', 'steps' => array_fill(0, 9, 5)]],
            ['funnel' => ['name' => 'x /private', 'steps' => [10, 5]]],
            ['funnel' => ['name' => 'x', 'steps' => [10, 5], 'path' => 'hidden']],
        ];
        Http::fake();
        foreach ($bad as $invalid) {
            $report = $this->report;
            $report['measurement'] = array_replace($report['measurement'], $invalid);
            $this->assertSame(Delivery::Rejected, app(Transport::class)->send($report), json_encode($invalid));
        }
        $busy = $this->report;
        $busy['views'] = 600;
        foreach (Contract::DIMENSIONS as $key) {
            $busy[$key] = [array_key_first($busy[$key]) => 600];
        }
        $busy['measurement']['tracked_views'] = 600;
        $busy['measurement']['pageviews'] = 600;
        $busy['measurement']['duration_seconds'] = 86_399 * 10;
        $this->assertTrue(Contract::valid($busy));
        $busy['measurement']['duration_seconds']++;
        $this->assertFalse(Contract::valid($busy));
        $this->assertFalse(Contract::valid([...$this->report, 'devices' => ['tablet' => 30]]));
        $this->assertFalse(Contract::valid([...$this->report, 'visitor' => 'hidden']));
        Http::assertNothingSent();
    }
}
