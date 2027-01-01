<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\DatabaseDailyReports;
use Amyla\Insights\Insights;
use Amyla\Insights\Transport;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\DatabaseTestCase;

final class ConfigurationTest extends DatabaseTestCase
{
    public function test_the_default_store_is_independent_of_the_application_cache(): void
    {
        config(['cache.default' => 'array']);
        $this->assertSame('database', config('insights.driver'));
        $this->assertInstanceOf(DatabaseDailyReports::class, app(DailyReports::class));
        app(DailyReports::class)->record('example.org', $this->sample()['date']);
        Cache::flush();
        $this->assertCount(1, app(DailyReports::class)->pending());
    }

    public function test_an_unknown_driver_never_falls_back_to_the_database(): void
    {
        $reports = app(DailyReports::class);
        foreach (['redis', 'file', '', null, false, [], DatabaseDailyReports::class] as $driver) {
            config(['insights.driver' => $driver]);
            $this->assertFalse(Insights::storageAllowed());
            $this->assertFalse(Insights::enabled());
            $reports->record('example.org', $this->sample()['date']);
        }
        $this->assertDatabaseEmpty('amyla_insights_days');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported Amyla Insights driver');
        app(DailyReports::class);
    }

    public function test_the_default_origin_does_not_enable_a_project_or_delivery(): void
    {
        $defaults = require __DIR__.'/../../config/insights.php';
        config(['insights' => $defaults]);
        $this->assertFalse(config('insights.enabled'));
        $this->assertFalse(config('insights.send_enabled'));
        $this->assertArrayNotHasKey('live_enabled', $defaults);
        $this->assertFalse(Insights::enabled());
        $this->assertNull(Contract::project());
        $this->assertSame('https://insights.amyla.net', config('insights.live_origin'));
        $this->assertSame(2, Contract::version());
        foreach (['hosts', 'routes', 'pages', 'contact_routes', 'referrers', 'countries'] as $key) {
            $this->assertArrayNotHasKey($key, $defaults);
        }
        $this->assertSame([], Contract::sites());
        config(['insights.enabled' => true, 'insights.send_enabled' => true]);
        $this->assertFalse(Insights::storageAllowed());
        $this->assertFalse(app(Transport::class)->ready());
    }

    public function test_invalid_project_ids_disable_storage_and_delivery(): void
    {
        Http::fake();
        config(['insights.send_enabled' => true, 'insights.token' => 'web_'.str_repeat('c', 64)]);
        foreach ([null, false, 1, [], '', 'a/b', 'a%2fb', '..', 'a?test', 'a#b', "shop\n", 'Shop', '-shop', 'a--b', str_repeat('a', 65)] as $id) {
            config(['insights.project' => $id]);
            $this->assertFalse(Insights::enabled());
            $this->assertFalse(app(Transport::class)->ready());
            app(DailyReports::class)->record('example.org', $this->sample()['date']);
        }
        $this->assertDatabaseEmpty('amyla_insights_days');
        Http::assertNothingSent();
    }

    public function test_each_project_has_its_own_day_leases_delivery_and_retention(): void
    {
        $this->freezeTime();
        $reports = app(DailyReports::class);
        $day = $this->sample()['date'];
        $reports->record('example.org', $day);
        config([
            'insights.project' => 'second-shop-2',
            'insights.send_enabled' => true,
            'insights.token' => 'web_'.str_repeat('d', 64),
        ]);
        $this->assertSame([], $reports->pending());
        $this->assertSame([], iterator_to_array($reports->claim(5)));
        $reports->record('example.org', $day);
        $this->assertDatabaseCount('amyla_insights_days', 2);
        Http::fake(fn () => Http::response(['status' => 'accepted']));
        $this->pendingCommand('insights:send')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === 'http://127.0.0.1:8001/api/v1/apps/second-shop-2/analytics/daily'
            && $request->data()['contacts'] === 1 && ! isset($request->data()['project']));
        $this->assertDatabaseHas('amyla_insights_days', ['project' => 'example-site', 'acknowledged' => 0]);
        $this->assertDatabaseHas('amyla_insights_days', ['project' => 'second-shop-2', 'acknowledged' => 1]);
        $this->travel(180)->days();
        $this->assertSame(1, $reports->prune());
        $this->assertSame('example-site', DB::table('amyla_insights_days')->sole()->project);
    }

    public function test_the_receiver_vocabulary_is_explicit_and_never_derived_from_a_request(): void
    {
        config([
            'insights.sites' => ['news.example.test', '127.0.0.1', 'localhost', 'shop:123', 'user@example.org', str_repeat('a', 61).'.test'],
            'insights.pages' => ['post.view', 'a?b', '/stories', 'private@example.org', '1', false, str_repeat('a', 65)],
            'insights.referrers' => ['search.example.test', 'foo', 'https://google.com', null],
            'insights.countries' => ['GB', 'us', 'CA-ON', 'other', 42],
        ]);
        $this->assertSame(['news.example.test'], Contract::sites());
        $this->assertSame(['post.view'], Contract::pages());
        $this->assertSame(['direct', 'search.example.test', 'other'], Contract::referrers());
        $this->assertSame(['GB', 'other'], Contract::countries());
        $this->assertFalse(Contract::valid($this->sample()));
        $this->assertTrue(Contract::valid([
            ...$this->sample(), 'site' => 'news.example.test', 'pages' => ['post.view' => 3],
            'referrers' => ['search.example.test' => 3], 'countries' => ['GB' => 3],
        ]));
        config(['insights.pages' => 'post.view', 'insights.sites' => ['wrong' => 'example.com']]);
        $this->assertSame([], Contract::pages());
        $this->assertSame([], Contract::sites());
    }
}
