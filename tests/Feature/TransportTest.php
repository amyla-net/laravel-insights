<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\Delivery;
use Amyla\Insights\Transport;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

final class TransportTest extends TestCase
{
    private Transport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'insights.enabled' => true,
            'insights.send_enabled' => true,
            'insights.origin' => 'http://127.0.0.1:8001',
            'insights.token' => 'web_'.str_repeat('a', 64),
        ]);
        $this->transport = new Transport;
        Http::preventStrayRequests();
    }

    public function test_it_sends_only_the_snapshot_once_to_the_fixed_lab_endpoint(): void
    {
        $options = [];
        Http::fake(function (Request $request, array $settings) use (&$options) {
            $options = $settings;

            return Http::response(['status' => 'accepted']);
        });

        $day = $this->sample();
        $this->assertTrue($this->transport->ready());
        $this->assertSame(Delivery::Accepted, $this->transport->send($day));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'http://127.0.0.1:8001/api/v1/apps/example-site/analytics/daily'
            && $request->hasHeader('Content-Type', 'application/json')
            && $request->hasHeader('Authorization', 'Bearer '.config('insights.token'))
            && $request->data() === $day);
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame('', $options['proxy']);
        $this->assertFalse($options['debug']);
        $this->assertTrue($options['verify']);
        $this->assertSame(1, $options['connect_timeout']);
        $this->assertSame(3, $options['timeout']);
    }

    public function test_zero_views_preserve_json_objects_for_every_dimension(): void
    {
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        $day = $this->sample();
        $day['views'] = 0;
        $dimensions = ['pages', 'referrers', 'countries', 'devices', 'browsers'];
        foreach ($dimensions as $dimension) {
            $day[$dimension] = [];
        }

        $this->assertSame(Delivery::Accepted, $this->transport->send($day));
        $body = json_decode(Http::recorded()->sole()[0]->body(), false, flags: JSON_THROW_ON_ERROR);
        foreach ($dimensions as $dimension) {
            $this->assertIsObject($body->$dimension);
            $this->assertSame([], (array) $body->$dimension);
        }
    }

    public function test_a_connection_check_uses_the_same_rolling_budget_and_other_projects_are_independent(): void
    {
        $this->travelTo('2026-12-29 10:01:59.750 UTC');
        Http::fake(fn ($r) => Http::response(str_ends_with($r->url(), '/check')
            ? ['status' => 'connected', 'project' => config('insights.project'), 'site' => 'example.org']
            : ['status' => 'accepted']));
        $report = $this->sample();
        for ($i = 0; $i < 19; $i++) {
            $this->assertSame(Delivery::Accepted, $this->transport->send($report));
        }
        config(['insights.schema_version' => 2]);
        $this->assertSame(Delivery::Accepted, app(Transport::class)->check('example.org'));
        $this->travelTo('2026-12-29 10:02:59.749 UTC');
        $this->assertSame(Delivery::Deferred, app(Transport::class)->check('example.org'));
        config(['insights.project' => 'other-project']);
        $this->assertSame(Delivery::Accepted, app(Transport::class)->check('example.org'));
        config(['insights.project' => 'example-site']);
        $this->travelTo('2026-12-29 10:02:59.750 UTC');
        $this->assertSame(Delivery::Accepted, app(Transport::class)->check('example.org'));
        Http::assertSentCount(22);
    }

    public function test_an_unavailable_cache_cannot_bypass_the_request_budget(): void
    {
        config(['cache.default' => 'missing-store']);
        $log = Log::spy();
        Http::fake();
        $this->assertSame(Delivery::Deferred, $this->transport->send($this->sample()));
        Http::assertNothingSent();
        $log->shouldHaveReceived('warning')->once();
    }

    public function test_global_http_headers_and_middleware_stay_with_the_host_application(): void
    {
        Http::globalOptions(['headers' => ['X-Application' => 'website']]);
        Http::globalRequestMiddleware(fn (RequestInterface $request) => $request->withHeader('X-Extra', 'global'));
        Http::fake(fn () => Http::response(['status' => 'accepted']));

        $this->assertSame(Delivery::Accepted, $this->transport->send($this->sample()));
        Http::get('https://example.test/other');

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && ! $request->hasHeader('X-Application') && ! $request->hasHeader('X-Extra'));
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->hasHeader('X-Application', 'website') && $request->hasHeader('X-Extra', 'global')
            && ! $request->hasHeader('Authorization'));
    }

    public function test_it_rechecks_both_switches_environment_and_configuration_before_sending(): void
    {
        Http::fake();
        foreach ([
            'enabled' => [false, 'false', 1],
            'send_enabled' => [false, null],
            'origin' => [
                null, 'http://localhost', 'https://example.test', 'http://127.0.0.1.example.test',
                'http://127.0.0.1@other.test', 'http://127.0.0.1:0', 'http://127.0.0.1:65536',
                'http://127.0.0.1/path', 'http://127.0.0.1?query', 'http://127.0.0.1#fragment',
            ],
            'token' => [null, 'web_short', 'write_'.str_repeat('a', 64), 'web_'.str_repeat('A', 64)],
        ] as $key => $invalid) {
            $original = config("insights.$key");
            foreach ($invalid as $value) {
                config(["insights.$key" => $value]);
                $this->assertFalse($this->transport->ready());
                $this->assertSame(Delivery::Unavailable, $this->transport->send($this->sample()));
            }
            config(["insights.$key" => $original]);
        }

        config(['insights.origin' => 'https://127.0.0.1']);
        $this->assertTrue($this->transport->ready());
        app()->instance('env', 'production');
        $this->assertFalse($this->transport->ready());
        $this->assertSame(Delivery::Unavailable, $this->transport->send($this->sample()));
        Http::assertNothingSent();
    }

    public function test_it_rejects_bad_totals_and_additional_fields_before_making_a_request(): void
    {
        Http::fake();
        foreach (['views' => 999, 'site' => 'other.test', 'url' => '/private', 'ip' => '192.0.2.1'] as $key => $value) {
            $this->assertSame(Delivery::Rejected, $this->transport->send([...$this->sample(), $key => $value]));
        }
        Http::assertNothingSent();
    }

    public function test_a_resend_uses_the_current_token_and_respects_the_kill_switch(): void
    {
        Http::fakeSequence()
            ->push('', 401)
            ->push('{"status":"duplicate"}', 200, ['Content-Type' => 'application/json; charset=utf-8']);
        $day = $this->sample();
        $original = config('insights.token');
        $replacement = 'web_'.str_repeat('b', 64);
        $this->assertSame(Delivery::Rejected, $this->transport->send($day));
        config(['insights.token' => $replacement]);
        $this->assertSame(Delivery::Duplicate, $this->transport->send($day));
        config(['insights.send_enabled' => false]);
        $this->assertSame(Delivery::Unavailable, $this->transport->send($day));

        Http::assertSentCount(2);
        Http::assertSentInOrder([
            fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.$original),
            fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.$replacement)
                && $request->data() === $day,
        ]);
    }

    public function test_it_distinguishes_confirmations_conflicts_and_unconfirmed_delivery(): void
    {
        $cases = [
            [200, ['status' => 'duplicate'], Delivery::Duplicate],
            [200, ['status' => 'invalid'], Delivery::Retry],
            [200, ['status' => 'accepted', 'extra' => true], Delivery::Retry],
            [200, '{"status":"accepted"}', Delivery::Retry], // Missing JSON media type.
            [204, '', Delivery::Retry],
            [302, '', Delivery::Rejected],
            [401, '', Delivery::Rejected],
            [404, '', Delivery::Rejected],
            [408, '', Delivery::Retry],
            [409, ['status' => 'conflict'], Delivery::Conflict],
            [422, '', Delivery::Rejected],
            [429, '', Delivery::Retry],
            [503, '', Delivery::Retry],
        ];
        $sequence = Http::fakeSequence();
        foreach ($cases as [$status, $body]) {
            $sequence->push($body, $status);
        }

        foreach ($cases as [$status, , $expected]) {
            $this->assertSame($expected, $this->transport->send($this->sample()), "HTTP $status");
        }
        Http::assertSentCount(count($cases));
    }

    public function test_it_does_not_retry_inside_the_http_client_or_propagate_exception_details(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;

            return Http::failedConnection('Synthetic connection failure');
        });

        $this->assertSame(Delivery::Retry, $this->transport->send($this->sample()));
        $this->assertSame(1, $attempts);
    }

    public function test_retry_after_accepts_only_seconds_or_a_valid_http_date_on_retriable_responses(): void
    {
        $this->travelTo('2026-12-26 12:00:00 UTC');
        $cases = [
            [429, '0123', Delivery::Retry, 123],
            [503, 'Sat, 26 Dec 2026 12:20:00 GMT', Delivery::Retry, 1200],
            [503, 'Sat, 26 Dec 2026 11:00:00 GMT', Delivery::Retry, 0],
            [408, '0', Delivery::Retry, 0],
            [429, '999999999999999999999999999', Delivery::Retry, PHP_INT_MAX],
            [429, 'Sun, 26 Dec 2026 12:20:00 GMT', Delivery::Retry, null],
            [429, 'next week', Delivery::Retry, null],
            [429, '1.5', Delivery::Retry, null],
            [429, '-3', Delivery::Retry, null],
            [429, ['30', '60'], Delivery::Retry, null],
            [409, '600', Delivery::Conflict, null],
            [401, '600', Delivery::Rejected, null],
            [200, '600', Delivery::Accepted, null],
        ];
        $sequence = Http::fakeSequence();
        foreach ($cases as [$status, $value]) {
            $sequence->push(['status' => 'accepted'], $status, ['Retry-After' => $value]);
        }

        foreach ($cases as [$status, , $result, $delay]) {
            $attempt = $this->transport->attempt($this->sample());
            $this->assertSame($result, $attempt->result, "HTTP $status");
            $this->assertSame($delay, $attempt->retryAfter, "HTTP $status");
        }
        Http::assertSentCount(count($cases));
    }
}
