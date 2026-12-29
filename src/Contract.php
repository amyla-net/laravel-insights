<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Illuminate\Support\Facades\Date;

final class Contract
{
    public const DIMENSIONS = ['pages', 'referrers', 'countries', 'devices', 'browsers'];

    // Published 0.1 configs must never opt in to new dimensions just by upgrading.
    public static function version(): int
    {
        $config = config('insights', []);
        if (array_key_exists('schema_version', $config)) {
            return in_array($config['schema_version'], [1, 2, 3], true) ? $config['schema_version'] : 0;
        }

        foreach (['pages', 'routes', 'hosts', 'contact_routes', 'referrers', 'countries'] as $key) {
            if (array_key_exists($key, $config)) {
                return 1;
            }
        }

        return 2;
    }

    public static function project(): ?string
    {
        $id = config('insights.project');

        return self::validProject($id) ? $id : null;
    }

    public static function validProject(mixed $id): bool
    {
        return is_string($id) && strlen($id) <= 64 && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $id) === 1;
    }

    public static function domain(string $host): bool
    {
        return strlen($host) <= 253 && preg_match('/\A[a-z0-9.-]+\.[a-z]{2,63}\z/', $host) === 1
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /** @return list<string> */
    private static function vocabulary(string $key, callable $accept): array
    {
        $values = config('insights.'.$key);

        if (! is_array($values) || ! array_is_list($values)) {
            return [];
        }

        return array_values(array_filter($values, static fn ($value) => is_string($value) && $accept($value)));
    }

    /** @return list<string> */
    public static function sites(): array
    {
        if (self::version() >= 2 && config('insights.sites') === null) {
            $url = config('app.url');
            $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
            $site = is_string($host) ? preg_replace('/^www\./', '', strtolower($host)) : '';

            return strlen($site) <= 64 && self::domain($site) ? [$site] : [];
        }

        return self::vocabulary('sites', static fn ($site) => strlen($site) <= 64 && self::domain($site));
    }

    /** @return list<string> */
    public static function pages(): array
    {
        return self::vocabulary('pages', static fn ($page) => preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/', $page));
    }

    /** @return list<string> */
    public static function referrers(): array
    {
        return ['direct', ...self::vocabulary('referrers', self::domain(...)), 'other'];
    }

    /** @return list<string> */
    public static function countries(): array
    {
        return [...self::vocabulary('countries', static fn ($code) => preg_match('/\A[A-Z]{2}\z/', $code)), 'other'];
    }

    /** @return array<string,list<string>> */
    private static function dimensions(int $version): array
    {
        return [
            'pages' => $version === 1 ? self::pages() : [],
            'referrers' => $version === 1 ? self::referrers() : [],
            'countries' => $version === 1 ? self::countries() : [],
            'devices' => $version === 3 ? ['desktop', 'mobile', 'other'] : ['desktop', 'mobile', 'tablet', 'other'],
            'browsers' => ['chrome', 'safari', 'firefox', 'edge', 'other'],
        ];
    }

    public static function event(string $name): bool
    {
        return strlen($name) <= 64 && preg_match('/\A[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*\z/', $name) === 1;
    }

    /** Optional route name, one space and the registered URI template. */
    public static function page(string $key): bool
    {
        if (strlen($key) > 192 || ! preg_match('~\A(?:[a-zA-Z0-9_][a-zA-Z0-9_.:-]* )?/(.*)\z~', $key, $match)) {
            return false;
        }
        if ($match[1] === '') {
            return true;
        }

        foreach (explode('/', $match[1]) as $segment) {
            if (in_array($segment, ['.', '..'], true)
                || ! preg_match('/\A(?:[a-zA-Z0-9._-]+|\{[a-zA-Z_][a-zA-Z0-9_]*\??\})\z/', $segment)) {
                return false;
            }
        }

        return true;
    }

    public static function country(string $code): bool
    {
        return $code === 'other' || preg_match('/\A[A-Z]{2}\z/', $code) === 1;
    }

    private static function accepts(int $version, string $dimension, string $key, array $allowed): bool
    {
        if ($version === 1) {
            return in_array($key, $allowed, true);
        }

        return match ($dimension) {
            'pages' => self::page($key),
            'referrers' => in_array($key, ['direct', 'other'], true) || self::domain($key),
            'countries' => self::country($key),
            'events' => self::event($key),
            default => in_array($key, $allowed, true),
        };
    }

    public static function earliest(): string
    {
        return Date::today('UTC')->subDays(179)->toDateString();
    }

    public static function validDay(string $date): bool
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && $date >= self::earliest() && $date <= Date::today('UTC')->toDateString();
    }

    private static function count(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value <= 4_294_967_295;
    }

    /** @internal The three disjoint key sets also identify pending pre-upgrade rows. */
    public static function blank(int $version): array
    {
        $totals = ['views' => 0] + ($version === 1 ? ['contacts' => 0] : ['events' => []])
            + array_fill_keys(self::DIMENSIONS, []);

        return $version === 3 ? $totals + ['measurement' => ['state' => 'pending']] : $totals;
    }

    /** @param  array<string,mixed>  $data */
    public static function valid(array $data, bool $archived = false): bool
    {
        $version = self::version();
        // A previously opted-in day must keep its original protocol on retries after midnight.
        if ($archived && $version > 0 && in_array($data['schema_version'] ?? null, [1, 2, 3], true)
            && is_string($data['date'] ?? null) && $data['date'] < Date::today('UTC')->toDateString()) {
            $version = $data['schema_version'];
        }
        $dimensions = self::dimensions($version);
        if ($version >= 2) {
            $dimensions['events'] = [];
        }
        if ($version === 0 || count($data) !== ($version === 3 ? 12 : 11)
            || ($data['schema_version'] ?? null) !== $version
            || ! is_int($data['revision'] ?? null) || $data['revision'] < 1
            || ! in_array($data['site'] ?? null, self::sites(), true)
            || ! is_string($data['date'] ?? null) || ! self::validDay($data['date'])
            || ! self::count($data['views'] ?? null) || ($version === 1 && ! self::count($data['contacts'] ?? null))) {
            return false;
        }

        foreach ($dimensions as $key => $allowed) {
            if (! is_array($data[$key] ?? null)) {
                return false;
            }
            $sum = 0;
            foreach ($data[$key] as $category => $count) {
                if (! is_string($category) || ! self::accepts($version, $key, $category, $allowed) || ! self::count($count)) {
                    return false;
                }
                $sum += $count;
            }
            if ($key !== 'events' && $sum !== $data['views']) {
                return false;
            }
        }

        return $version !== 3 || self::measurement($data);
    }

    private static function measurement(array $data): bool
    {
        $record = $data['measurement'] ?? null;
        if (! is_array($record)) {
            return false;
        }
        $state = $record['state'] ?? null;
        if (in_array($state, ['pending', 'unavailable'], true)) {
            return count($record) === 1;
        }
        if ($data['date'] >= Date::today('UTC')->toDateString()) {
            return false;
        }
        if ($state === 'suppressed') {
            return count($record) === 1;
        }
        $hasFunnel = array_key_exists('funnel', $record);
        $hasAnalysis = array_key_exists('analysis', $record);
        if ($state !== 'complete' || count($record) !== 9 + (int) $hasFunnel + (int) $hasAnalysis
            || ! self::metrics($record, $data['views'])) {
            return false;
        }
        $visitors = $record['visitors'];
        $sessions = $record['sessions'];
        $tracked = $record['tracked_views'];
        $versions = $record['browser_versions'] ?? null;
        $conversions = $record['conversions'] ?? null;
        if (! is_array($versions) || count($versions) > 64 || ! is_array($conversions) || count($conversions) > 64) {
            return false;
        }
        $families = [];
        foreach ($versions as $name => $count) {
            if (! is_string($name) || ! preg_match('/\A(chrome|safari|firefox|edge)\.[1-9][0-9]{0,2}\z/', $name, $match)
                || ! self::count($count) || $count < 5) {
                return false;
            }
            $families[$match[1]] = ($families[$match[1]] ?? 0) + $count;
        }
        foreach ($families as $family => $count) {
            if (! self::safeDifference($data['browsers'][$family] ?? 0, $count)) {
                return false;
            }
        }
        if (! self::safeDifference($tracked, array_sum($families))) {
            return false;
        }
        foreach ($conversions as $name => $count) {
            if (! is_string($name) || ! self::event($name) || ! self::count($count) || $count < 5
                || $count > ($data['events'][$name] ?? 0) || ! self::safeDifference($visitors, $count)) {
                return false;
            }
        }

        return (! $hasFunnel || self::funnel($record['funnel'], $sessions))
            && (! $hasAnalysis || AnalysisContract::valid($record['analysis'], $record, $data['pages']));
    }

    /** @internal */
    public static function metrics(array $record, int $views): bool
    {
        foreach (['visitors', 'tracked_views', 'pageviews', 'sessions', 'bounces'] as $name) {
            if (! self::count($record[$name] ?? null)) {
                return false;
            }
        }
        $visitors = $record['visitors'];
        $sessions = $record['sessions'];
        $pageviews = $record['pageviews'];
        $tracked = $record['tracked_views'];
        $bounces = $record['bounces'];
        $duration = $record['duration_seconds'] ?? null;
        if ($visitors < 5 || $visitors > $sessions || $sessions > $pageviews || $pageviews > $tracked
            || $tracked > $views || $bounces > $sessions || $pageviews < 2 * $sessions - $bounces
            || ($bounces === $sessions && $pageviews !== $sessions)
            || ! is_int($duration) || $duration < 0 || $duration > 1799 * ($pageviews - $sessions)
            || $duration > 86_399 * $visitors) {
            return false;
        }

        return true;
    }

    /** @internal */
    public static function safeDifference(int $total, int $count): bool
    {
        return $total === $count || $total - $count >= 5;
    }

    /** @internal */
    public static function funnel(mixed $funnel, int $sessions): bool
    {
        if (! is_array($funnel) || count($funnel) !== 2 || ! is_string($funnel['name'] ?? null)
            || ! self::event($funnel['name']) || ! is_array($funnel['steps'] ?? null)
            || ! array_is_list($funnel['steps']) || count($funnel['steps']) < 2 || count($funnel['steps']) > 8) {
            return false;
        }
        $previous = $sessions;
        foreach ($funnel['steps'] as $count) {
            if (! self::count($count) || $count < 5 || ! self::safeDifference($previous, $count)) {
                return false;
            }
            $previous = $count;
        }

        return true;
    }
}
