<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\RequestClassifier;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class RequestClassifierTest extends TestCase
{
    private function visit(string $uri = 'https://www.example.org/', string $name = 'home', string $method = 'GET'): Request
    {
        $request = Request::create($uri, $method);
        $route = (new Route($method, '/', static fn () => null))->name($name);
        $request->setRouteResolver(static fn () => $route);
        $request->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0 Safari/537.36');

        return $request;
    }

    private function html(int $status = 200, string $type = 'text/html; charset=UTF-8'): Response
    {
        return new Response('Example', $status, ['Content-Type' => $type]);
    }

    public function test_returns_only_contract_buckets_and_uses_the_named_route_not_the_url(): void
    {
        $request = $this->visit('https://www.example.com/private/path?email=private@example.org', 'products.index');
        $request->headers->set('Referer', 'https://www.Google.com/search?q=private');
        $request->headers->set('CF-IPCountry', 'DE');
        $request->headers->set('Accept-Language', 'de-DE');
        $request->attributes->set('resolved_country', 'ph');

        $classifier = new RequestClassifier;
        $this->assertSame([
            'site' => 'example.com',
            'pages' => 'products.index',
            'referrers' => 'google.com',
            'countries' => 'other',
            'devices' => 'desktop',
            'browsers' => 'chrome',
        ], $classifier->page($request, $this->html()));

        config(['insights.country_attribute' => 'resolved_country']);
        $this->assertSame('PH', $classifier->page($request, $this->html())['countries']);
        $request->attributes->set('resolved_country', 'private');
        $this->assertSame('other', $classifier->page($request, $this->html())['countries']);
    }

    public function test_referrers_require_a_domain_boundary_and_do_not_reveal_unlisted_hosts(): void
    {
        $request = $this->visit();
        foreach ([
            '' => 'direct',
            'https://example.org/about' => 'direct',
            'https://www.example.com/contact' => 'direct',
            'https://www.linkedin.com/path?token=private' => 'linkedin.com',
            'https://github.com.evil.example/' => 'other',
            'https://fakegoogle.com/' => 'other',
            'https://bing.com@private.example/' => 'other',
            'file://bing.com/path' => 'other',
            'private' => 'other',
        ] as $url => $expected) {
            $request->headers->set('Referer', $url);
            $this->assertSame($expected, (new RequestClassifier)->page($request, $this->html())['referrers'], $url);
        }
    }

    public static function agents(): iterable
    {
        yield ['Mozilla/5.0 (iPhone) Mobile/15 Safari/604.1', 'mobile', 'safari'];
        yield ['Mozilla/5.0 (Android) Chrome/130.0 Mobile Safari/537.36 EdgA/130', 'mobile', 'edge'];
        yield ['Mozilla/5.0 (iPad) CriOS/130.0 Mobile/15 Safari/604', 'tablet', 'chrome'];
        yield ['Mozilla/5.0 (Macintosh) Mobile/15 Safari/605', 'tablet', 'safari'];
        yield ['Mozilla/5.0 (Android) Firefox/130.0', 'tablet', 'firefox'];
        yield ['Mozilla/5.0 (X11) Chrome/124 Safari/537.36 OPR/100', 'desktop', 'other'];
        yield ['Browser für München', 'other', 'other'];
    }

    #[DataProvider('agents')]
    public function test_classifies_devices_and_browsers(string $agent, string $device, string $browser): void
    {
        $request = $this->visit();
        $request->headers->set('User-Agent', $agent);
        $page = (new RequestClassifier)->page($request, $this->html());

        $this->assertSame($device, $page['devices']);
        $this->assertSame($browser, $page['browsers']);
    }

    public function test_skips_technical_routes_previews_and_unmapped_or_invalid_hosts_and_routes(): void
    {
        $classifier = new RequestClassifier;
        foreach (['/robots.txt', '/sitemap.xml', '/admin/reports', '/telescope/requests', '/horizon/jobs', '/?preview=true'] as $path) {
            $this->assertNull($classifier->page($this->visit('https://example.org'.$path), $this->html()), $path);
        }
        foreach (['beta.example.org', 'example.org.example.org', 'localhost'] as $host) {
            $this->assertNull($classifier->page($this->visit('https://'.$host), $this->html()), $host);
        }

        $this->assertNull($classifier->page($this->visit(name: 'unlisted'), $this->html()));
        $this->assertNull($classifier->page(Request::create('https://example.org/'), $this->html()));
        $malformed = $this->visit();
        $malformed->headers->set('Host', 'host with spaces');
        $this->assertNull($classifier->page($malformed, $this->html()));
        config(['insights.hosts' => ['project.test' => 'example.org'], 'insights.routes' => ['custom.home' => 'home']]);
        $custom = $this->visit('https://project.test', 'custom.home');
        $this->assertSame('home', $classifier->page($custom, $this->html())['pages']);
        config(['insights.routes' => ['custom.home' => 'private']]);
        $this->assertNull($classifier->page($custom, $this->html()));
        config(['insights.hosts' => ['project.test' => 'private'], 'insights.routes' => ['custom.home' => 'home']]);
        $this->assertNull($classifier->page($custom, $this->html()));
    }

    public function test_counts_only_rendered_html_navigations(): void
    {
        $classifier = new RequestClassifier;
        foreach (['POST', 'HEAD', 'OPTIONS'] as $method) {
            $this->assertNull($classifier->page($this->visit(method: $method), $this->html()), $method);
        }
        foreach ([204, 301, 302, 304, 404, 500] as $status) {
            $this->assertNull($classifier->page($this->visit(), $this->html($status)));
        }
        foreach (['text/plain', 'text/html-fake', 'application/json'] as $type) {
            $this->assertNull($classifier->page($this->visit(), $this->html(type: $type)));
        }
        $attachment = $this->html();
        $attachment->headers->set('Content-Disposition', 'attachment; filename=index.html');
        $this->assertNull($classifier->page($this->visit(), $attachment));
        foreach ([
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
            'Sec-Fetch-Dest' => 'iframe',
            'Sec-Fetch-Mode' => 'cors',
            'X-Inertia' => 'true',
            'X-PJAX' => 'true',
        ] as $name => $value) {
            $request = $this->visit();
            $request->headers->set($name, $value);
            $this->assertNull($classifier->page($request, $this->html()), $name);
        }
    }

    public function test_contact_success_requires_a_configured_post_route_and_may_use_ajax(): void
    {
        $classifier = new RequestClassifier;
        $request = $this->visit('https://example.com/contact', 'contact.submit', 'POST');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $request->headers->set('Accept', 'application/json');
        $this->assertSame('example.com', $classifier->contact($request));
        $this->assertNull($classifier->page($request, $this->html()));
        $this->assertNull($classifier->contact($this->visit(name: 'contact.submit')));
        $this->assertNull($classifier->contact($this->visit(name: 'other.submit', method: 'POST')));
        $this->assertNull($classifier->contact($this->visit('https://beta.example.com/contact', 'contact.submit', 'POST')));
    }

    public static function ignoredHeaders(): iterable
    {
        yield ['DNT', '1'];
        yield ['Sec-GPC', '1'];
        yield ['Sec-GPC', '0, 1'];
        yield ['X-Moz', 'prefetch'];
        yield ['Sec-Purpose', 'prefetch;prerender'];
        yield ['Purpose', 'preview'];
        yield ['User-Agent', 'Googlebot/2.1'];
        yield ['User-Agent', 'Mozilla/5.0 HeadlessChrome/128.0'];
        yield ['User-Agent', 'curl/8.0'];
        yield ['User-Agent', ''];
        yield ['User-Agent', "invalid-\xB1"];
    }

    #[DataProvider('ignoredHeaders')]
    public function test_suppresses_automated_traffic_and_opt_outs_for_both_events(string $header, string $value): void
    {
        $classifier = new RequestClassifier;
        $request = $this->visit();
        $request->headers->set($header, $value);
        $this->assertNull($classifier->page($request, $this->html()));
        $contact = $this->visit(name: 'contact.submit', method: 'POST');
        $contact->headers->set($header, $value);
        $this->assertNull($classifier->contact($contact));
    }
}
