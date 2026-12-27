<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\Delivery;
use Amyla\Insights\Http\Middleware\TrackPageview;
use Amyla\Insights\Insights;
use Amyla\Insights\Transport;
use Illuminate\Http\Client\Request as Outgoing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\DatabaseTestCase;

final class AutomaticTrackingTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config([
            'app.url' => 'https://www.example.org',
            'insights' => array_replace(require __DIR__.'/../../config/insights.php', [
                'project' => 'example-site', 'enabled' => true, 'country_attribute' => 'trusted_country',
                'token' => 'web_'.str_repeat('c', 64),
            ]),
        ]);
        $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone) Safari/604.1');
        Http::preventStrayRequests();
        Route::get('/articles/{post}/{section?}', static function (Request $request) {
            $request->attributes->set('trusted_country', 'es');

            return response('<article>News</article>');
        })->name('articles.show')->middleware(TrackPageview::class);
        Route::get('/offers/{code}', static fn () => response('Offer'))->middleware(TrackPageview::class);
        Route::post('/newsletter', static function () {
            Insights::event('newsletter.subscribed');
            Insights::event('newsletter.subscribed');
            Insights::event('donation.completed');
            Insights::event('invalid?address=private');

            return redirect('/');
        })->middleware(TrackPageview::class);
    }

    private function payload(): array
    {
        return iterator_to_array(app(DailyReports::class)->claim(1))[0]['payload'];
    }

    public function test_default_sites_templates_and_unexpected_referrals_keep_no_parameter_values(): void
    {
        $this->assertSame(['example.org'], Contract::sites());
        $this->get('https://www.example.org/articles/private?email=private', [
            'Referer' => 'https://News.Unexpected.es/private?q=private',
        ])->assertOk();
        $this->get('https://example.org/articles/123/private', ['Referer' => 'https://www.example.org/'])->assertOk();
        $this->get('https://example.org/offers/private', ['CF-IPCountry' => 'US', 'Referer' => 'http://192.0.2.1/'])->assertOk();
        $this->get('https://preview.example.org/articles/ignored')->assertOk();
        $this->get('https://forged.example.net/articles/ignored')->assertOk();
        $payload = $this->payload();
        $this->assertSame(3, $payload['views']);
        $this->assertSame(['articles.show /articles/{post}/{section?}' => 2, '/offers/{code}' => 1], $payload['pages']);
        $this->assertSame(['news.unexpected.es' => 1, 'direct' => 1, 'other' => 1], $payload['referrers']);
        $this->assertSame(['ES' => 2, 'other' => 1], $payload['countries']);
        $this->assertSame([], $payload['events']);
        $this->assertStringNotContainsString('private', json_encode($payload));
        Http::assertNothingSent();
    }

    public function test_sites_restrict_www_aliases_and_can_disable_fallback(): void
    {
        config(['insights.sites' => []]);
        $this->get('https://example.org/articles/1')->assertOk();
        config(['insights.sites' => ['example.com']]);
        $this->get('https://example.org/articles/1')->assertOk();
        $this->get('https://www.example.com/articles/1')->assertOk();
        $this->assertSame('example.com', $this->payload()['site']);
        $this->assertDatabaseCount('amyla_insights_days', 1);
    }

    public function test_actions_are_independent_of_views_and_respect_opt_out_and_response_status(): void
    {
        Route::post('/failed', static function () {
            Insights::event('newsletter.subscribed');

            return response('Failed', 422);
        })->middleware(TrackPageview::class);
        $url = 'https://example.org/newsletter';
        $this->post($url, [], ['DNT' => '1']);
        $this->post($url, [], ['Sec-GPC' => '1']);
        $this->post($url.'?preview=1');
        $this->post('https://example.org/failed')->assertUnprocessable();
        $this->post('https://foreign.org/newsletter');
        $this->assertDatabaseEmpty('amyla_insights_days');
        $this->post($url)->assertRedirect();
        $payload = $this->payload();
        $this->assertSame(0, $payload['views']);
        $this->assertArrayNotHasKey('contacts', $payload);
        $this->assertSame(['newsletter.subscribed' => 1, 'donation.completed' => 1], $payload['events']);
        Http::assertNothingSent();
    }

    public function test_one_page_and_several_events_can_share_one_atomic_update(): void
    {
        Route::get('/', static function () {
            Insights::contactSucceeded();
            Insights::event('contact.submitted');
            Insights::event('checkout.completed');
            Insights::recordEvent('worker.attempt', 'example.org');

            return response('Thank you');
        })->middleware(TrackPageview::class)->name('home');
        $this->get('https://example.org/')->assertOk();
        $payload = $this->payload();
        $this->assertSame(1, $payload['revision']);
        $this->assertSame(['home /' => 1], $payload['pages']);
        $this->assertSame(['contact.submitted' => 1, 'checkout.completed' => 1], $payload['events']);
    }

    public function test_workers_count_only_explicit_sites_and_share_the_business_transaction(): void
    {
        Insights::recordEvent('subscription.renewed', 'unknown.org');
        Insights::recordEvent('not an event', 'example.org');
        config(['insights.enabled' => false]);
        Insights::recordEvent('subscription.renewed', 'example.org');
        config(['insights.enabled' => true]);
        DB::beginTransaction();
        Insights::recordEvent('subscription.renewed', 'example.org');
        DB::rollBack();
        $this->assertDatabaseEmpty('amyla_insights_days');
        Insights::recordEvent('subscription.renewed', 'example.org');
        $this->assertSame(['subscription.renewed' => 1], $this->payload()['events']);
    }

    public function test_large_days_use_v2_and_serialize_empty_maps_as_objects(): void
    {
        $this->get('https://example.org/articles/1');
        $sample = $this->payload();
        $sample['pages'] = $sample['referrers'] = [];
        for ($i = 0; $i < 500; $i++) {
            $sample['pages']["catalog.item$i /departments/section$i/{item}"] = 1;
            $sample['referrers']["news$i.example.es"] = 1;
        }
        $sample['views'] = 500;
        foreach (['countries', 'devices', 'browsers'] as $key) {
            $sample[$key] = [array_key_first($sample[$key]) => 500];
        }
        config(['insights.send_enabled' => true]);
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        $this->assertSame(Delivery::Accepted, app(Transport::class)->send($sample));
        Http::assertSent(fn (Outgoing $request) => $request->url() === 'http://127.0.0.1:8001/api/v2/apps/example-site/analytics/daily'
            && strlen($request->body()) > 16_384 && str_contains($request->body(), '"events":{}')
            && $request->data() === $sample);
    }

    public function test_v2_rejects_bad_envelopes_keys_and_mismatched_counts(): void
    {
        $this->get('https://example.org/articles/1');
        $data = $this->payload();
        $this->assertTrue(Contract::valid($data));
        foreach ([
            ['pages' => ['route /raw?secret' => 1]], ['pages' => ['https://example.org' => 1]],
            ['pages' => ['/../path' => 1]], ['countries' => ['gb' => 1]],
            ['referrers' => ['source.example/path' => 1]], ['referrers' => ['direct' => 2]],
            ['events' => ['event?user=1' => 1]], ['events' => ['renewed' => -1]],
            ['events' => ['event' => 4_294_967_296]], ['events' => null],
            ['schema_version' => 1], ['contacts' => 1], ['project' => 'new-project'],
        ] as $invalid) {
            $this->assertFalse(Contract::valid(array_replace($data, $invalid)));
        }
        config(['insights.schema_version' => 3]);
        $this->assertFalse(Insights::enabled());
    }
}
