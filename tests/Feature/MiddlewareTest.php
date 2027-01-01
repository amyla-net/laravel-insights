<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\Http\Middleware\TrackPageview;
use Amyla\Insights\Insights;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;
use Tests\Fixtures\ContactFormRequest;

/** @phpstan-import-type LegacyTotals from \Amyla\Insights\DailyReports */
final class MiddlewareTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
        Http::fake();
        $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone) Mobile/15 Safari/604.1');
        Route::get('/', static fn () => response('<p>Home</p>'))
            ->middleware(TrackPageview::class)->name('home');
    }

    /** @return LegacyTotals */
    private function totals(string $site, int $revision): array
    {
        $row = DB::table('amyla_insights_days')->where('site', $site)->sole();
        $this->assertSame('testing', $row->environment);
        $this->assertSame(Date::today('UTC')->toDateString(), $row->day);
        $this->assertSame($revision, $row->revision);
        $this->assertSame(0, $row->acknowledged);

        $totals = json_decode($row->totals, true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsInt($totals['contacts'] ?? null);

        return $totals;
    }

    public function test_duplicate_registration_counts_once_at_termination_without_transmitting_a_hit(): void
    {
        // Both the global and route middleware pipelines terminate on this request.
        app(Kernel::class)->pushMiddleware(TrackPageview::class);
        config(['insights.send_enabled' => true, 'insights.token' => 'web_'.str_repeat('a', 64)]);
        $beforeTermination = null;
        Event::listen(RequestHandled::class, function () use (&$beforeTermination) {
            $beforeTermination = DB::table('amyla_insights_days')->count();
        });

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
            ->withHeader('Referer', 'https://www.google.com/search?q=private')
            ->get('https://www.example.org/?email=private@example.test')
            ->assertOk()->assertContent('<p>Home</p>');

        $this->assertSame(0, $beforeTermination);
        $this->assertSame([
            'views' => 1,
            'contacts' => 0,
            'pages' => ['home' => 1],
            'referrers' => ['google.com' => 1],
            'countries' => ['other' => 1],
            'devices' => ['mobile' => 1],
            'browsers' => ['safari' => 1],
        ], $this->totals('example.org', 1));
        Http::assertNothingSent();
    }

    public function test_domain_aliases_share_a_day_but_different_sites_stay_separate(): void
    {
        Route::get('/about', static fn () => response('<p>About</p>'))
            ->middleware(TrackPageview::class)->name('posts.index');

        $this->get('https://example.org/')->assertOk();
        $this->get('https://www.example.org/about')->assertOk();
        $this->get('https://example.com/')->assertOk();
        $this->get('https://beta.example.com/about')->assertOk();
        $this->get('https://example.com/about?preview=1')->assertOk();
        $this->get('https://example.com/about', ['Sec-GPC' => '1'])->assertOk();

        $this->assertDatabaseCount('amyla_insights_days', 2);
        $this->assertSame(['home' => 1, 'posts.index' => 1], $this->totals('example.org', 2)['pages']);
        $this->assertSame(['home' => 1], $this->totals('example.com', 1)['pages']);
        Http::assertNothingSent();
    }

    public function test_explicit_ajax_contact_is_counted_once_without_pageview_or_form_content(): void
    {
        Route::post('/contact', static function () {
            Insights::contactSucceeded();
            Insights::contactSucceeded();

            return response()->json(['sent' => true]);
        })->middleware(TrackPageview::class)->name('contact.submit');

        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson('https://www.example.com/contact', ['message' => 'private', 'email' => 'private@example.test'])
            ->assertOk()->assertExactJson(['sent' => true]);

        $this->assertSame([
            'views' => 0, 'contacts' => 1, 'pages' => [], 'referrers' => [],
            'countries' => [], 'devices' => [], 'browsers' => [],
        ], $this->totals('example.com', 1));
        Http::assertNothingSent();
    }

    public function test_a_controller_with_a_form_request_marks_the_original_http_request(): void
    {
        Route::post('/contact', static function (ContactFormRequest $request) {
            $request->validated();
            Insights::contactSucceeded();

            return response()->json(['sent' => true]);
        })->middleware(TrackPageview::class)->name('contact.submit');

        $this->postJson('https://example.org/contact', [])->assertUnprocessable();
        $this->assertDatabaseEmpty('amyla_insights_days');
        $this->postJson('https://example.org/contact', ['message' => 'example'])->assertOk();
        $this->assertSame(1, $this->totals('example.org', 1)['contacts']);
    }

    /** @return iterable<string, array{int, bool, bool}> */
    public static function contactResponses(): iterable
    {
        yield 'no confirmation' => [200, false, false];
        yield 'redirect to error' => [302, false, false];
        yield 'validation failed' => [422, false, false];
        yield 'error despite confirmation' => [500, true, false];
        yield 'confirmed form redirect' => [302, true, true];
        yield 'confirmed see other' => [303, true, true];
    }

    #[DataProvider('contactResponses')]
    public function test_contacts_require_confirmation_and_a_compatible_response(int $status, bool $confirmed, bool $counted): void
    {
        Route::post('/contact', static function () use ($confirmed, $status) {
            if ($confirmed) {
                Insights::contactSucceeded();
            }

            return in_array($status, [302, 303], true) ? redirect('/', $status) : response('Result', $status);
        })->middleware(TrackPageview::class)->name('contact.submit');

        $this->post('https://example.org/contact', [Insights::class.'.contact' => true])->assertStatus($status);

        if ($counted) {
            $this->assertSame(1, $this->totals('example.org', 1)['contacts']);
        } else {
            $this->assertDatabaseEmpty('amyla_insights_days');
        }
        Http::assertNothingSent();
    }

    public function test_missing_storage_preserves_response_and_subsequent_termination_callbacks(): void
    {
        Schema::drop('amyla_insights_days');
        $log = Log::spy();
        $terminated = false;
        app()->terminating(static function () use (&$terminated) {
            $terminated = true;
        });

        $this->get('https://example.org/?token=private')->assertOk()->assertContent('<p>Home</p>');

        $this->assertTrue($terminated);
        $log->shouldHaveReceived('warning')->once()->with('Amyla Insights could not increment a daily counter.');
        Http::assertNothingSent();
    }

    public function test_disabled_or_misconfigured_installations_cannot_start_collecting(): void
    {
        config(['insights.enabled' => false]);
        $this->get('https://example.org/')->assertOk();
        config(['insights.enabled' => true, 'insights.send_enabled' => true]);
        app()->instance('env', 'production');
        $this->get('https://example.org/')->assertOk();

        $this->assertDatabaseEmpty('amyla_insights_days');
        Http::assertNothingSent();
    }
}
