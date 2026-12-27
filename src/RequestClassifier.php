<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Response;

final class RequestClassifier
{
    /** @return array{site: string, pages: string, referrers: string, countries: string, devices: string, browsers: string}|null */
    public function page(Request $request, Response $response): ?array
    {
        if (! $this->isNavigation($request) || ! $this->isHtmlPage($response)) {
            return null;
        }

        $page = $this->pageKey($request);
        if ($page === null || ($site = $this->site($request)) === null) {
            return null;
        }

        $agent = strtolower((string) $request->userAgent());

        return [
            'site' => $site,
            'pages' => $page,
            'referrers' => $this->referrer($request),
            'countries' => $this->country($request),
            'devices' => $this->device($agent),
            'browsers' => $this->browser($agent),
        ];
    }

    private function pageKey(Request $request): ?string
    {
        $route = $request->route();
        if ($route === null) {
            return null;
        }
        $name = $route->getName();
        if (Contract::version() === 1) {
            $page = $name === null ? null : (config('insights.routes', [])[$name] ?? null);

            return in_array($page, Contract::pages(), true) ? $page : null;
        }

        // Compiled unnamed routes have unstable generated names. Never resolve parameters.
        $path = '/'.ltrim($route->uri(), '/');
        $key = $name && ! str_starts_with($name, 'generated::') ? $name.' '.$path : $path;

        if (Contract::page($key)) {
            return $key;
        }

        return Contract::page($path) ? $path : null;
    }

    /** Called explicitly after the application has confirmed a successful submission, including AJAX. */
    public function contact(Request $request): ?string
    {
        $route = $request->route()?->getName();
        if ($request->getRealMethod() !== 'POST' || ! $request->isMethod('POST')
            || $route === null || ! in_array($route, config('insights.contact_routes', []), true)) {
            return null;
        }

        return $this->site($request);
    }

    private function isNavigation(Request $request): bool
    {
        return $request->getRealMethod() === 'GET' && $request->isMethod('GET')
            && $request->acceptsHtml() && ! $request->expectsJson() && ! $request->ajax()
            && ! $request->hasHeader('X-Inertia') && ! $request->hasHeader('X-PJAX')
            && $request->header('Sec-Fetch-Dest', 'document') === 'document'
            && $request->header('Sec-Fetch-Mode', 'navigate') === 'navigate';
    }

    private function isHtmlPage(Response $response): bool
    {
        $type = explode(';', (string) $response->headers->get('Content-Type'), 2)[0];

        return $response->isOk() && ! $response->headers->has('Location')
            && strcasecmp(trim($type), 'text/html') === 0
            && ! str_starts_with(strtolower((string) $response->headers->get('Content-Disposition')), 'attachment');
    }

    private function canonicalSite(string $host): ?string
    {
        if (Contract::version() === 1) {
            $site = config('insights.hosts', [])[$host] ?? null;

            return in_array($site, Contract::sites(), true) ? $site : null;
        }

        $sites = Contract::sites();
        if (in_array($host, $sites, true)) {
            return $host;
        }

        return str_starts_with($host, 'www.') && in_array(substr($host, 4), $sites, true)
            ? substr($host, 4) : null;
    }

    public function site(Request $request): ?string
    {
        try {
            $host = $request->getHost();
        } catch (SuspiciousOperationException) {
            return null;
        }

        $site = $this->canonicalSite($host);
        if ($site === null
            || (app()->isProduction() && (! $request->isSecure() || ! in_array($host, [$site, 'www.'.$site], true)))
            || $request->is(...config('insights.except', []))
            || $this->optedOut($request)
            || array_intersect(['preview', '_preview', 'preview_id', 'preview_token', 'live-preview'], $request->query->keys())) {
            return null;
        }

        foreach (['Purpose', 'Sec-Purpose', 'X-Purpose', 'X-Moz'] as $header) {
            if (preg_match('/prefetch|prerender|preview/i', (string) $request->header($header))) {
                return null;
            }
        }

        // A best-effort filter for common crawlers and monitoring agents.
        $agent = trim((string) $request->userAgent());
        if ($agent === '' || ! mb_check_encoding($agent, 'UTF-8')
            || preg_match('~bot|spider|crawl|slurp|preview|headless|lighthouse|facebookexternalhit|whatsapp|monitor|uptime|curl/|wget/|python-requests/~i', $agent)) {
            return null;
        }

        return $site;
    }

    private function optedOut(Request $request): bool
    {
        foreach (['DNT', 'Sec-GPC'] as $name) {
            foreach ($request->headers->all($name) as $value) {
                if (preg_match('/(?:^|,)\s*1\s*(?:,|$)/', (string) $value)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function referrer(Request $request): string
    {
        $raw = $request->header('Referer');
        if ($raw === null || $raw === '') {
            return 'direct';
        }

        $parts = parse_url($raw);
        if (! isset($parts['host'], $parts['scheme']) || ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return 'other';
        }

        $host = rtrim(strtolower($parts['host']), '.');
        if ($this->canonicalSite($host) !== null) {
            return 'direct';
        }

        if (Contract::version() === 2) {
            return Contract::domain($host) ? $host : 'other';
        }

        foreach (Contract::referrers() as $domain) {
            if (str_contains($domain, '.') && ($host === $domain || str_ends_with($host, '.'.$domain))) {
                return $domain;
            }
        }

        return 'other';
    }

    private function country(Request $request): string
    {
        // Only a trusted upstream integration may set the configured attribute.
        $key = config('insights.country_attribute');
        $value = is_string($key) && $key !== '' ? $request->attributes->get($key) : null;
        $country = is_string($value) ? strtoupper($value) : null;

        if (Contract::version() === 2) {
            return $country !== null && Contract::country($country) ? $country : 'other';
        }

        return in_array($country, Contract::countries(), true) ? $country : 'other';
    }

    private function device(string $agent): string
    {
        return match (true) {
            (bool) preg_match('~ipad|tablet|kindle|silk/|macintosh.*mobile/~', $agent) => 'tablet',
            (bool) preg_match('~mobile|iphone|ipod~', $agent) => 'mobile',
            str_contains($agent, 'android') => 'tablet',
            (bool) preg_match('~windows nt|macintosh|x11|cros~', $agent) => 'desktop',
            default => 'other',
        };
    }

    private function browser(string $agent): string
    {
        return match (true) {
            (bool) preg_match('~edg(e|a|ios)?/~', $agent) => 'edge',
            (bool) preg_match('~firefox/|fxios/~', $agent) => 'firefox',
            (bool) preg_match('~opr/|samsungbrowser/|opera/~', $agent) => 'other',
            (bool) preg_match('~chrome/|crios/~', $agent) => 'chrome',
            str_contains($agent, 'safari/') => 'safari',
            default => 'other',
        };
    }
}
