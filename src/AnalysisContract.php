<?php

declare(strict_types=1);

namespace Amyla\Insights;

/** @internal Wire checks common to disclosure, durable snapshots and delivery. */
final class AnalysisContract
{
    public const MAPS = ['entries' => 'sessions', 'exits' => 'sessions', 'hours' => 'tracked_views', 'page_visitors' => 'visitors'];

    public static function valid(mixed $analysis, array $day, array $pages): bool
    {
        if (! is_array($analysis) || count($analysis) !== 6 || ! AnalysisRules::name($analysis['definition'] ?? null)
            || ! is_array($analysis['segments'] ?? null) || count($analysis['segments']) > 16
            || ! self::maps($analysis, $day, $pages)) {
            return false;
        }
        foreach ($analysis['segments'] as $name => $segment) {
            if (! AnalysisRules::name($name) || ! is_array($segment)
                || ! self::validSegment($segment, $day, $analysis, $pages)) {
                return false;
            }
        }

        return self::safeDisjoint($analysis['segments'], $day['sessions']);
    }

    // Only completed reports reach this bounded search. Sessions may visit several pages,
    // but every other selector has a single value at the session level.
    private static function safeDisjoint(array $candidates, int $remaining): bool
    {
        // Every segment has at least five sessions. When even the sum of all candidates
        // fits safely, every proper subset leaves at least five additional sessions.
        if (Contract::safeDifference($remaining, array_sum(array_column($candidates, 'sessions')))) {
            return true;
        }
        while ($candidates !== []) {
            $next = array_pop($candidates);
            if (! Contract::safeDifference($remaining, $next['sessions'])) {
                return false;
            }
            $filters = $next['filters'];
            unset($filters['page']);
            $disjoint = array_filter($candidates, static function (array $candidate) use ($filters): bool {
                $shared = array_intersect_key($filters, $candidate['filters']);

                return array_diff_assoc($shared, $candidate['filters']) !== [];
            });
            if (! self::safeDisjoint($disjoint, $remaining - $next['sessions'])) {
                return false;
            }
        }

        return true;
    }

    public static function validSegment(array $segment, array $day, array $analysis, array $pages): bool
    {
        $hasFunnel = array_key_exists('funnel', $segment);
        if (count($segment) !== 12 + (int) $hasFunnel || ! AnalysisRules::filters($segment['filters'] ?? null)
            || ! Contract::metrics($segment, $day['tracked_views']) || ! self::maps($segment, $segment, $pages, $analysis + $day)
            || ! is_array($segment['conversions'] ?? null) || count($segment['conversions']) > 64) {
            return false;
        }
        foreach (['entry', 'exit', 'page'] as $field) {
            if (isset($segment['filters'][$field]) && ! isset($pages[$segment['filters'][$field]])) {
                return false;
            }
        }
        foreach (['visitors', 'sessions'] as $field) {
            if (! Contract::safeDifference($day[$field], $segment[$field])) {
                return false;
            }
        }
        if ($segment['duration_seconds'] > $day['duration_seconds'] || $segment['pageviews'] > $day['pageviews']
            || $segment['bounces'] > $day['bounces']
            || $segment['sessions'] - $segment['bounces'] > $day['sessions'] - $day['bounces']) {
            return false;
        }
        foreach ($segment['conversions'] as $key => $count) {
            if (! is_string($key) || ! isset($day['conversions'][$key]) || ! is_int($count) || $count < 5
                || ! Contract::safeDifference($segment['visitors'], $count)
                || ! self::safeCell($day['visitors'], $day['conversions'][$key], $segment['visitors'], $count)) {
                return false;
            }
        }

        return ! $hasFunnel || self::safeFunnel($day, $segment);
    }

    /** Check both the selected count and what subtraction reveals about its complement. */
    public static function safeCell(int $total, int $bucket, int $selected, int $count): bool
    {
        return Contract::safeDifference($bucket, $count)
            && Contract::safeDifference($total - $bucket, $selected - $count);
    }

    public static function safeFunnel(array $day, array $segment): bool
    {
        $funnel = $segment['funnel'];
        if (! isset($day['funnel']) || ! Contract::funnel($funnel, $segment['sessions'])
            || $funnel['name'] !== $day['funnel']['name'] || count($funnel['steps']) !== count($day['funnel']['steps'])) {
            return false;
        }
        $total = $day['sessions'];
        $selected = $segment['sessions'];
        foreach ($funnel['steps'] as $index => $count) {
            $whole = $day['funnel']['steps'][$index];
            if (! self::safeCell($total, $whole, $selected, $count)
                || ! self::safeCell($day['sessions'], $whole, $segment['sessions'], $count)) {
                return false;
            }
            $total = $whole;
            $selected = $count;
        }

        return true;
    }

    private static function maps(array $row, array $metrics, array $pages, ?array $parent = null): bool
    {
        $selected = $parent === null ? [] : $row['filters'];
        foreach (self::MAPS as $field => $denominator) {
            $map = $row[$field] ?? null;
            if (! is_array($map) || count($map) > ($field === 'hours' ? 24 : 128)) {
                return false;
            }
            $filter = match ($field) {
                'page_visitors' => 'page',
                'entries' => 'entry',
                'exits' => 'exit',
                default => null,
            };
            if ($filter !== null && isset($selected[$filter]) && $map !== [$selected[$filter] => $metrics[$denominator]]) {
                return false;
            }
            foreach ($map as $key => $count) {
                if (! is_int($count) || $count < 5 || ! Contract::safeDifference($metrics[$denominator], $count)
                    || ($parent !== null && ! self::safeCell($parent[$denominator], $parent[$field][$key] ?? 0, $metrics[$denominator], $count))) {
                    return false;
                }
                if ($field === 'hours') {
                    if (! preg_match('/\A(?:[01][0-9]|2[0-3])\z/', (string) $key)) {
                        return false;
                    }
                } elseif (! is_string($key) || $count > ($pages[$key] ?? 0)) {
                    return false;
                }
            }
            if ($field !== 'page_visitors' && $map !== [] && ($parent === null
                ? ! Contract::safeDifference($metrics[$denominator], array_sum($map))
                : array_sum($map) !== $metrics[$denominator])) {
                return false;
            }
        }

        return true;
    }
}
