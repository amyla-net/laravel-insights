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
            'insights.origin' => 'http://127.0.0.1:8001',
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
        $this->artisan('insights:send')
            ->expectsOutput("{$firstHost} $date accepted")
            ->expectsOutput("{$lastHost} $date accepted")
            ->assertSuccessful();

        $this->assertSame(2, DB::table('amyla_insights_days')->whereColumn('revision', 'acknowledged')->count());
        $report = array_replace($this->sample(), ['site' => $site, 'revision' => 4]);
        $transport = app(Transport::class);
        $this->assertSame(Delivery::Duplicate, $transport->send($report));
        $this->assertSame(Delivery::Conflict, $transport->send([...$report, 'contacts' => 2]));

        $this->get("https://{$site}/")->assertOk();
        $this->artisan('insights:send')->expectsOutput("{$site} $date accepted")->assertSuccessful();
        $this->assertSame(Delivery::Conflict, $transport->send($report));
    }
}
