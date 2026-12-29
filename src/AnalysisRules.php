<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Illuminate\Http\Request;

/** @internal Resolve exact, reviewed aliases. No query value or raw referrer enters visitor state. */
final class AnalysisRules
{
    private const CHANNELS = ['direct', 'organic', 'social', 'paid', 'referral', 'email', 'other'];

    private const TAGS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];

    private const PAGES = ['page', 'entry', 'exit'];

    public static function name(mixed $value): bool
    {
        return is_string($value) && $value !== 'all' && Contract::event($value);
    }

    public static function filters(mixed $filters): bool
    {
        if (! is_array($filters) || $filters === []) {
            return false;
        }
        foreach ($filters as $key => $value) {
            if (! is_string($value) || ! match (true) {
                $key === 'channel' => in_array($value, self::CHANNELS, true),
                $key === 'source', in_array($key, self::TAGS, true) => Contract::event($value),
                in_array($key, self::PAGES, true) => Contract::page($value),
                default => false,
            }) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string,int> One stable bit for each of the day's at most 16 selectors. */
    public static function bits(array $segments): array
    {
        ksort($segments);
        $bits = [];
        foreach (array_keys($segments) as $index => $name) {
            $bits[$name] = 1 << $index;
        }

        return $bits;
    }

    public static function compile(mixed $input): ?array
    {
        if (! is_array($input) || ! self::name($input['definition'] ?? null)
            || array_diff(array_keys($input), ['definition', 'segments', 'referrers', 'campaigns'])) {
            return null;
        }
        $input += ['segments' => [], 'referrers' => [], 'campaigns' => []];
        foreach (['segments' => 16, 'referrers' => 64, 'campaigns' => 64] as $key => $limit) {
            if (! is_array($input[$key]) || count($input[$key]) > $limit) {
                return null;
            }
        }
        foreach ($input['segments'] as $name => $filters) {
            if (! self::name($name) || ! self::filters($filters)) {
                return null;
            }
        }
        $referrers = [];
        foreach ($input['referrers'] as $host => $labels) {
            if (! is_string($host) || ! Contract::domain($host) || ! self::labels($labels, [])) {
                return null;
            }
            $referrers[hash('sha256', $host)] = $labels;
        }
        $campaigns = [];
        foreach ($input['campaigns'] as $campaign) {
            if (! is_array($campaign) || count($campaign) !== 2 || ! is_array($campaign['match'] ?? null)
                || $campaign['match'] === [] || ! self::labels($campaign['labels'] ?? null, $campaign['match'])) {
                return null;
            }
            foreach ($campaign['match'] as $key => $value) {
                if (! in_array($key, self::TAGS, true) || ! is_string($value)
                    || ! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,63}\z/', $value)) {
                    return null;
                }
            }
            $fingerprint = self::campaignKey($campaign['match']);
            if (isset($campaigns[$fingerprint])) {
                return null;
            }
            $campaigns[$fingerprint] = $campaign['labels'];
        }

        return ['definition' => $input['definition'], 'segments' => $input['segments'],
            'referrers' => $referrers, 'campaigns' => $campaigns];
    }

    private static function labels(mixed $labels, array $tags): bool
    {
        return self::filters($labels) && isset($labels['channel'], $labels['source'])
            && ! array_diff_key($labels, ['channel' => true, 'source' => true] + $tags);
    }

    private static function campaignKey(array $tags): string
    {
        ksort($tags);

        return hash('sha256', json_encode($tags, JSON_THROW_ON_ERROR));
    }

    public static function firstTouch(Request $request, string $referrer, array $rules): array
    {
        $other = ['channel' => 'other', 'source' => 'other'];
        // Parse just these keys once on entry. PHP's query bag silently folds duplicate
        // keys, replaces dots and expands bracket notation. None of those are accepted.
        $query = $request->server->get('QUERY_STRING', '');
        if (! is_string($query) || strlen($query) > 8192) {
            return $other;
        }
        $tags = [];
        foreach (explode('&', $query) as $pair) {
            [$key, $value] = explode('=', $pair, 2) + [1 => ''];
            $key = urldecode($key);
            if (! str_starts_with(strtolower($key), 'utm_')) {
                continue;
            }
            $value = urldecode($value);
            if (! in_array($key, self::TAGS, true) || isset($tags[$key])
                || ! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,63}\z/', $value)) {
                return $other;
            }
            $tags[$key] = $value;
        }
        if ($tags !== []) {
            return $rules['campaigns'][self::campaignKey($tags)] ?? $other;
        }

        return $rules['referrers'][hash('sha256', $referrer)] ?? match ($referrer) {
            'direct' => ['channel' => 'direct', 'source' => 'direct'],
            'other' => $other,
            'google.com', 'www.google.com' => ['channel' => 'organic', 'source' => 'google'],
            'bing.com', 'www.bing.com' => ['channel' => 'organic', 'source' => 'bing'],
            'duckduckgo.com' => ['channel' => 'organic', 'source' => 'duckduckgo'],
            default => ['channel' => 'referral', 'source' => 'other'],
        };
    }
}
