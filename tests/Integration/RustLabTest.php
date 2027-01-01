<?php

declare(strict_types=1);

namespace Tests\Integration;

use Amyla\Insights\Delivery;
use Amyla\Insights\Http\Middleware\TrackPageview;
use Amyla\Insights\Insights;
use Amyla\Insights\Transport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\DatabaseTestCase;

/** Opt in only with a fresh, isolated Rust lab on loopback. */
final class RustLabTest extends DatabaseTestCase
{
    private function labOrigin(): string
    {
        $port = filter_var(getenv('AMYLA_TEST_LAB_PORT') ?: '8001', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        $this->assertIsInt($port);

        return 'http://127.0.0.1:'.$port;
    }

    public function test_laravel_and_rust_agree_on_days_retries_and_corrections(): void
    {
        $token = getenv('AMYLA_TEST_LAB_TOKEN');
        $this->assertTrue(is_string($token) && preg_match('/\Aweb_[0-9a-f]{64}\z/', $token) === 1,
            'Start a disposable local Rust lab and provide its test token.');
        $site = getenv('AMYLA_TEST_LAB_SITE') ?: 'example.org';
        $second = getenv('AMYLA_TEST_LAB_SECOND_SITE') ?: 'example.com';
        config([
            'insights.project' => getenv('AMYLA_TEST_LAB_PROJECT') ?: 'example-site',
            'insights.sites' => [$site, $second],
            'insights.hosts' => [$site => $site, 'www.'.$site => $site, $second => $second],
            'insights.send_enabled' => true,
            'insights.origin' => $this->labOrigin(),
            'insights.token' => $token,
            'insights.country_attribute' => 'lab_country',
        ]);
        $this->freezeTime();
        $date = now('UTC')->toDateString();
        $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone) Mobile/15 Safari/604.1');
        $page = static function (Request $request) {
            $request->attributes->set('lab_country', 'DE');

            return response('<p>Example</p>');
        };
        Route::get('/', $page)->name('home')->middleware(TrackPageview::class);
        Route::get('/contact', $page)->name('contact')->middleware(TrackPageview::class);
        Route::post('/contact', static function () {
            Insights::contactSucceeded();

            return response()->json(['sent' => true]);
        })->name('contact.submit')->middleware(TrackPageview::class);

        $this->get("https://www.{$site}/")->assertOk();
        $this->get("https://{$site}/")->assertOk();
        $this->get("https://{$site}/contact")->assertOk();
        $this->post("https://{$site}/contact")->assertOk();
        $this->post("https://{$second}/contact")->assertOk();
        [$firstHost, $lastHost] = [min($site, $second), max($site, $second)];
        $this->pendingCommand('insights:send')
            ->expectsOutput("{$firstHost} $date accepted")
            ->expectsOutput("{$lastHost} $date accepted")
            ->assertSuccessful();

        $this->assertSame(2, DB::table('amyla_insights_days')->whereColumn('revision', 'acknowledged')->count());
        $report = array_replace($this->sample(), ['site' => $site, 'revision' => 4]);
        $transport = app(Transport::class);
        $this->assertSame(Delivery::Duplicate, $transport->send($report));
        $this->assertSame(Delivery::Conflict, $transport->send([...$report, 'contacts' => 2]));

        $this->get("https://{$site}/")->assertOk();
        $this->pendingCommand('insights:send')->expectsOutput("{$site} $date accepted")->assertSuccessful();
        $this->assertSame(Delivery::Conflict, $transport->send($report));
    }

    public function test_large_dynamic_days_and_worker_events_round_trip_on_v2(): void
    {
        $token = getenv('AMYLA_TEST_LAB_TOKEN');
        $this->assertTrue(is_string($token) && preg_match('/\Aweb_[0-9a-f]{64}\z/', $token) === 1,
            'Start a disposable local Rust lab and provide its test token.');
        $site = getenv('AMYLA_TEST_LAB_SITE') ?: 'example.org';
        config([
            'insights.schema_version' => 2,
            'insights.project' => getenv('AMYLA_TEST_LAB_PROJECT') ?: 'example-site',
            'insights.sites' => [$site],
            'insights.send_enabled' => true,
            'insights.origin' => $this->labOrigin(),
            'insights.token' => $token,
            'insights.country_attribute' => 'lab_country',
        ]);
        $this->pendingCommand('insights:doctor --connect')->assertSuccessful();
        $this->assertDatabaseEmpty('amyla_insights_days');
        $this->freezeTime();
        $this->travel(-1)->day();
        $date = now('UTC')->toDateString();
        Insights::recordEvent('subscription.renewed', $site);
        Route::get('/articles/{post}', static function (Request $request) {
            $request->attributes->set('lab_country', 'ES');
            Insights::event('newsletter.subscribed');

            return response('<article>News</article>');
        })->name('articles.show')->middleware(TrackPageview::class);
        $this->get("https://www.{$site}/articles/private", [
            'Referer' => 'https://news.example.es/private',
            'User-Agent' => 'Mozilla/5.0 (iPhone) Safari/604.1',
        ])->assertOk();
        $this->pendingCommand('insights:send')->expectsOutput("{$site} $date accepted")->assertSuccessful();
        $transport = app(Transport::class);
        $row = DB::table('amyla_insights_days')->sole();
        $report = [
            'schema_version' => 2, 'revision' => 2, 'date' => $date, 'site' => $site,
            ...json_decode($row->totals, true, flags: JSON_THROW_ON_ERROR),
        ];
        $this->assertSame(['subscription.renewed' => 1, 'newsletter.subscribed' => 1], $report['events']);
        $this->assertSame(Delivery::Duplicate, $transport->send($report));
        $report['events']['checkout.completed'] = 1;
        $this->assertSame(Delivery::Conflict, $transport->send($report));
        $report['revision']++;
        $report['views'] = 500;
        $report['pages'] = [];
        for ($i = 0; $i < 500; $i++) {
            $report['pages']["catalog.item$i /departments/section$i/{item}"] = 1;
        }
        foreach (['referrers', 'countries', 'devices', 'browsers'] as $key) {
            $report[$key] = [array_key_first($report[$key]) => 500];
        }
        $this->assertSame(Delivery::Accepted, $transport->send($report));
        $this->assertSame(Delivery::Duplicate, $transport->send($report));
    }
}
