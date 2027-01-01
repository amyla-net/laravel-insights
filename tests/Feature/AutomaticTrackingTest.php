<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\Delivery;
use Amyla\Insights\Http\Middleware\TrackPageview;
use Amyla\Insights\Insights;
use Amyla\Insights\Transport;
use Amyla\IpLookup\CountryLookup;
use Illuminate\Http\Client\Request as Outgoing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\DatabaseTestCase;
use Tests\Fixtures\CountryDatabase;

/** @phpstan-import-type EventPayload from DailyReports */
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

    /** @return EventPayload */
    private function payload(): array
    {
        $claims = iterator_to_array(app(DailyReports::class)->claim(1));
        $this->assertCount(1, $claims);
        $payload = $claims[0]['payload'];
        $this->assertTrue(Contract::valid($payload));
        $this->assertSame(2, $payload['schema_version']);

        return $payload;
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
        $this->assertStringNotContainsString('private', json_encode($payload, JSON_THROW_ON_ERROR));
        Http::assertNothingSent();
    }

    public function test_the_default_database_uses_laravel_storage_and_the_cli_layout(): void
    {
        $storage = storage_path();
        $base = sys_get_temp_dir().'/insights-'.bin2hex(random_bytes(8));
        $path = $base.'/'.CountryLookup::DEFAULT_PATH;
        mkdir(dirname($path), 0700, true);

        try {
            app()->useStoragePath($base.'/storage');
            config(['insights.country_database' => null]);
            file_put_contents($path, CountryDatabase::bytes());
            $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->get('https://example.org/offers/item')->assertOk();
            $this->assertSame(['JP' => 1], $this->payload()['countries']);
            Http::assertNothingSent();
        } finally {
            app()->useStoragePath($storage);
            File::deleteDirectory($base);
        }
    }

    public function test_auto_resolves_public_addresses_locally_and_sends_only_country_totals(): void
    {
        $this->useCountryDatabase();
        config(['insights.country_attribute' => null]);
        $this->assertSame('auto', config('insights.country_provider'));
        $url = 'https://example.org/offers/summer';
        $this->withServerVariables(['REMOTE_ADDR' => '1.1.1.1'])->get($url, [
            'X-Forwarded-For' => '8.8.8.8', 'CF-IPCountry' => 'ES',
        ])->assertOk();
        $reader = app(CountryLookup::class);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:4860:4860::8888'])->get($url)->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.1'])->get($url)->assertOk();
        $this->assertSame($reader, app(CountryLookup::class));
        Http::assertNothingSent();

        $payload = $this->payload();
        $this->assertSame(['CL' => 1, 'JP' => 1, 'other' => 1], $payload['countries']);
        $this->assertSame(3, $payload['views']);
        $this->assertTrue(Contract::valid($payload));
        config(['insights.send_enabled' => true]);
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        $this->assertSame(Delivery::Accepted, app(Transport::class)->send($payload));
        Http::assertSentCount(1);
        Http::assertSent(fn (Outgoing $request) => $request->data() === $payload);
        $row = json_encode(DB::table('amyla_insights_days')->first(), JSON_THROW_ON_ERROR);
        $outgoing = Http::recorded()->sole()[0];
        $wire = json_encode([$outgoing->headers(), $outgoing->body()], JSON_THROW_ON_ERROR);
        foreach (['1.1.1.1', '8.8.8.8', '2001:4860:4860::8888', '192.168.1.1'] as $ip) {
            $this->assertStringNotContainsString($ip, $row);
            $this->assertStringNotContainsString($ip, $wire);
        }
    }

    public function test_trusted_country_wins_and_restricted_modes_never_resolve_an_address(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '1.1.1.1']);
        $this->get('https://example.org/articles/1')->assertOk();
        config(['insights.country_provider' => 'attribute']);
        $this->get('https://example.org/articles/2')->assertOk();
        $this->get('https://example.org/offers/3')->assertOk();
        foreach (['off', 'invalid', false, null] as $disabled) {
            config(['insights.country_provider' => $disabled]);
            $this->get('https://example.org/articles/4')->assertOk();
        }
        $this->assertFalse(app()->resolved(CountryLookup::class));
        $this->assertSame(['ES' => 2, 'other' => 5], $this->payload()['countries']);
    }

    public function test_excluded_requests_and_event_only_actions_never_resolve_an_address(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '1.1.1.1']);
        $url = 'https://example.org/offers/item';
        $this->get($url, ['DNT' => '1'])->assertOk();
        $this->get($url, ['Sec-GPC' => '1'])->assertOk();
        $this->get($url.'?preview=1')->assertOk();
        $this->get('https://foreign.org/offers/item')->assertOk();
        $this->post('https://example.org/newsletter')->assertRedirect();
        config(['insights.enabled' => false]);
        $this->get($url)->assertOk();
        $this->assertFalse(app()->resolved(CountryLookup::class));
        config(['insights.enabled' => true]);
        $this->assertSame([], $this->payload()['countries']);
    }

    public function test_country_lookup_failure_preserves_the_page_count(): void
    {
        app()->bind(CountryLookup::class, static fn () => throw new RuntimeException('Unavailable'));
        $this->withServerVariables(['REMOTE_ADDR' => '1.1.1.1'])->get('https://example.org/offers/item')->assertOk();
        $this->assertSame(['other' => 1], $this->payload()['countries']);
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
