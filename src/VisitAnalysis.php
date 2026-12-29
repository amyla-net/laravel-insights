<?php

declare(strict_types=1);

namespace Amyla\Insights;

/** @internal Bounded sets and counters for one estimated visitor. No list of requests or sessions. */
final class VisitAnalysis
{
    private const MAX_BYTES = 65_536;

    public static function begin(array $filters, array $touch, string $page): array
    {
        $matches = [];
        $bits = AnalysisRules::bits($filters);
        foreach ($filters as $name => $filter) {
            $required = array_diff_key($filter, ['page' => true, 'exit' => true]);
            if (array_diff_assoc($required, $touch + ['entry' => $page]) === []) {
                $matches[$name] = [
                    'bit' => $bits[$name], 'page' => $filter['page'] ?? null, 'exit' => $filter['exit'] ?? null, 'converted' => [],
                ];
            }
        }

        return ['entry' => $page, 'exit' => $page, 'hours' => [], 'pages' => [], 'matches' => $matches];
    }

    public static function observe(array &$visit, int $time, ?string $page, array $goals): bool
    {
        if ($page !== null) {
            $visit['exit'] = $page;
            $visit['pages'][$page] = true;
            if (count($visit['pages']) > 128) {
                return false;
            }
            $hour = gmdate('H', $time);
            $visit['hours'][$hour] = ($visit['hours'][$hour] ?? 0) + 1;
            // Do not preserve the order in which the pages were first reached.
            ksort($visit['pages']);
        }
        foreach ($visit['matches'] as &$match) {
            if ($match['page'] === null || isset($visit['pages'][$match['page']])) {
                foreach ($goals as $name) {
                    $match['converted'][$name] = true;
                }
                ksort($match['converted']);
            }
        }

        return strlen(json_encode($visit, JSON_THROW_ON_ERROR)) <= self::MAX_BYTES;
    }

    public static function close(array &$totals, array $visit): void
    {
        $current = $visit['analysis'];
        $day = &$totals['analysis'];
        if (! is_array($current) || ! isset($current['entry'], $current['exit'], $current['pages'], $current['hours'], $current['matches'])) {
            $day = false;

            return;
        }
        $day['all'] ??= self::empty();
        self::maps($day['all'], $current, $current['pages']);
        $mask = 0;
        foreach ($current['matches'] as $name => $match) {
            if (($match['exit'] !== null && $match['exit'] !== $current['exit'])
                || ($match['page'] !== null && ! isset($current['pages'][$match['page']]))) {
                continue;
            }
            $mask |= $match['bit'];
            $day[$name] ??= self::empty() + [
                'tracked_views' => 0, 'pageviews' => 0, 'sessions' => 0, 'bounces' => 0, 'duration_seconds' => 0,
                'converted' => [], 'steps' => array_fill(0, count($totals['steps']), 0),
            ];
            $group = &$day[$name];
            self::maps($group, $current, $match['page'] === null ? $current['pages'] : [$match['page'] => true]);
            $group['tracked_views'] += array_sum($current['hours']);
            $group['pageviews'] += $visit['views'];
            $group['sessions']++;
            $group['bounces'] += (int) ($visit['views'] === 1);
            $group['duration_seconds'] += $visit['last'] - $visit['start'];
            $group['converted'] += $match['converted'];
            ksort($group['converted']);
            // A page selection cannot retroactively qualify an earlier conversion.
            $steps = $visit['step'];
            if ($steps > 0 && $steps === count($totals['steps']) && ! isset($match['converted'][$current['goal']])) {
                $steps--;
            }
            for ($step = 0; $step < $steps; $step++) {
                $group['steps'][$step]++;
            }
            unset($group);
        }
        // Count exact selections, including zero for a session outside every configured group.
        $partitions = &$day['all']['partitions'];
        $partitions[$mask] = ($partitions[$mask] ?? 0) + 1;
        if (count($partitions) > 64) {
            $day = false;

            return;
        }
        ksort($partitions, SORT_NUMERIC);
        ksort($day);
        foreach ($day as $stats) {
            foreach (['entries', 'exits', 'page_visitors'] as $key) {
                if (count($stats[$key]) > 128) {
                    $day = false;

                    return;
                }
            }
        }
        if (strlen(json_encode($day, JSON_THROW_ON_ERROR)) > self::MAX_BYTES) {
            $day = false;
        }
    }

    private static function empty(): array
    {
        return ['entries' => [], 'exits' => [], 'hours' => [], 'page_visitors' => []];
    }

    private static function maps(array &$group, array $visit, array $pages): void
    {
        foreach (['entries' => 'entry', 'exits' => 'exit'] as $key => $field) {
            $page = $visit[$field];
            $group[$key][$page] = ($group[$key][$page] ?? 0) + 1;
            ksort($group[$key]);
        }
        foreach ($visit['hours'] as $hour => $requests) {
            $group['hours'][$hour] = ($group['hours'][$hour] ?? 0) + $requests;
        }
        $group['page_visitors'] += $pages;
        ksort($group['page_visitors']);
        ksort($group['hours']);
    }
}
