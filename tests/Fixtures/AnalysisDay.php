<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Amyla\Insights\Delivery;
use Amyla\Insights\Http\Middleware\TrackPageview;
use Amyla\Insights\Insights;
use Amyla\Insights\Transport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

trait AnalysisDay
{
    /** Generate the shared wire fixture through Laravel's HTTP kernel and scheduled command. */
    private function runAnalysisDay(string $site): void
    {
        config([
            'insights.schema_version' => 3,
            'insights.sites' => [$site],
            'insights.country_provider' => 'attribute',
            'insights.country_attribute' => 'lab_country',
            'insights.measurement.funnel' => [
                'name' => 'contact.v1', 'pages' => ['home /', 'contact /contact'], 'goal' => 'contact.submitted',
            ],
            'insights.measurement.analysis' => [
                'definition' => 'acquisition.v1',
                'campaigns' => [[
                    'match' => ['utm_source' => 'SpringTeam', 'utm_medium' => 'cpc', 'utm_campaign' => 'March2027'],
                    'labels' => ['channel' => 'paid', 'source' => 'google', 'utm_campaign' => 'spring'],
                ]],
                'segments' => [
                    'spring.v1' => ['channel' => 'paid', 'utm_campaign' => 'spring', 'page' => 'contact /contact'],
                ],
            ],
        ]);
        $page = static function (Request $request) {
            $request->attributes->set('lab_country', $request->header('Lab-Country'));

            return response('<article>Test</article>');
        };
        Route::get('/', $page)->name('home')->middleware(TrackPageview::class);
        Route::get('/contact', $page)->name('contact')->middleware(TrackPageview::class);
        Route::post('/send', static function () {
            Insights::contactSucceeded();

            return redirect('/');
        })->middleware(TrackPageview::class);

        $this->travelTo(now('UTC')->subDays(4)->setTime(9, 59));
        $day = now('UTC')->toDateString();
        foreach (['landing', 'contact'] as $step) {
            for ($n = 1; $n <= 20; $n++) {
                $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.'.$n]);
                $headers = [
                    'User-Agent' => $n <= 10 ? 'Mozilla/5.0 Mobile Chrome/142.1.23.456 Safari/537.36' : 'Mozilla/5.0 Version/18.0 Safari/604.1',
                    'Lab-Country' => $n <= 15 ? 'DE' : 'XX',
                ];
                if ($step === 'landing') {
                    $query = $n <= 10 ? '?utm_campaign=March2027&utm_medium=cpc&utm_source=SpringTeam' : '';
                    $this->get("https://{$site}/".$query, $n <= 10 ? $headers : $headers + ['Referer' => 'https://google.com/'])->assertOk();
                } else {
                    $this->get("https://{$site}/contact", $headers)->assertOk();
                    if ($n <= 5 || ($n > 10 && $n <= 15)) {
                        $this->post("https://{$site}/send", [], $headers)->assertRedirect();
                    }
                }
            }
            $this->travel(2)->minutes();
        }

        $this->assertDatabaseCount('amyla_insights_visitors', 20);
        $command = 'insights:send --limit=20 --group=1';
        $this->artisan($command)->expectsOutput("$site $day accepted")->assertSuccessful();
        $this->assertDatabaseHas('amyla_insights_days', ['acknowledged' => 50]);
        $this->travelTo(now('UTC')->addDay()->setTime(0, 5));
        $this->artisan($command)->expectsOutput("$site $day accepted")->assertSuccessful();
        $this->assertDatabaseEmpty('amyla_insights_visitors');
        $this->assertDatabaseEmpty('amyla_insights_measurement');
        $row = DB::table('amyla_insights_days')->sole();
        $this->assertSame(51, $row->acknowledged);
        $totals = json_decode($row->totals, true, flags: JSON_THROW_ON_ERROR);
        $report = ['schema_version' => 3, 'revision' => 51, 'site' => $site, 'date' => $day, ...$totals];
        $fixture = json_decode(file_get_contents(__DIR__.'/analysis-v3.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertEquals([...$fixture, 'site' => $site, 'date' => $day, 'revision' => 51], $report);
        $this->assertSame(Delivery::Duplicate, app(Transport::class)->send($report));
    }
}
