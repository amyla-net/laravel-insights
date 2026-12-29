<?php

declare(strict_types=1);

namespace Amyla\Insights;

/** @internal One pass over visitor aggregates with a bounded set of configured groups. */
final class AnalysisSummary
{
    private array $groups = [];

    private array $metrics = [];

    private array $memberships = [];

    private array $sessions = [];

    private readonly array $bits;

    private bool $incomplete = false;

    public function __construct(private readonly array $rules)
    {
        $this->bits = AnalysisRules::bits($rules['segments']);
    }

    public function add(array $row): void
    {
        if ($this->incomplete) {
            return;
        }
        $groups = $row['analysis'] ?? null;
        if (! is_array($groups) || ! isset($groups['all']) || array_diff_key($groups, $this->rules['segments'] + ['all' => true])) {
            $this->incomplete = true;

            return;
        }
        if (! $this->collectPartitions($groups, $row['sessions'])) {
            $this->incomplete = true;

            return;
        }

        foreach ($groups as $name => $group) {
            $scope = $name === 'all' ? $row : $group;
            if (array_sum($group['hours']) !== $scope['tracked_views']
                || array_sum($group['entries']) !== $scope['sessions'] || array_sum($group['exits']) !== $scope['sessions']) {
                $this->incomplete = true;

                return;
            }
            if ($name !== 'all') {
                $this->metrics[$name] ??= new MeasurementSummary;
                $this->metrics[$name]->addCounters($group + ['version' => null]);
            }
            foreach (AnalysisContract::MAPS as $field => $denominator) {
                foreach ($group[$field] as $key => $count) {
                    $bucket = &$this->groups[$name][$field][$key];
                    $bucket['value'] = ($bucket['value'] ?? 0) + (int) $count;
                    $bucket['visitors'] = ($bucket['visitors'] ?? 0) + 1;
                    unset($bucket);
                    if (count($this->groups[$name][$field]) > 128) {
                        $this->incomplete = true;

                        return;
                    }
                }
            }
        }
    }

    private function collectPartitions(array $groups, int $sessions): bool
    {
        $counts = $groups['all']['partitions'] ?? null;
        if (! is_array($counts) || $counts === [] || count($counts) > 64 || array_sum($counts) !== $sessions) {
            return false;
        }
        $limit = 1 << count($this->bits);
        $selected = [];
        foreach ($counts as $mask => $count) {
            if (! is_int($mask) || $mask < 0 || $mask >= $limit || ! is_int($count) || $count < 1) {
                return false;
            }
            $this->sessions[$mask] = ($this->sessions[$mask] ?? 0) + $count;
            foreach ($this->bits as $name => $bit) {
                if ($mask & $bit) {
                    $selected[$name] = ($selected[$name] ?? 0) + $count;
                }
            }
        }
        foreach ($this->bits as $name => $bit) {
            if (($selected[$name] ?? 0) !== ($groups[$name]['sessions'] ?? 0)) {
                return false;
            }
        }

        // Two visitors with the same set of session memberships contribute to the same counter.
        ksort($counts, SORT_NUMERIC);
        $signature = implode(',', array_keys($counts));
        $this->memberships[$signature] = ($this->memberships[$signature] ?? 0) + 1;

        return count($this->memberships) <= 1024 && count($this->sessions) <= 1024;
    }

    private function safePartitions(array $segments): bool
    {
        $visible = array_sum(array_intersect_key($this->bits, $segments));
        $sessions = $contributors = $visitors = [];
        foreach ($this->sessions as $mask => $count) {
            $cell = $mask & $visible;
            $sessions[$cell] = ($sessions[$cell] ?? 0) + $count;
        }
        foreach ($this->memberships as $signature => $count) {
            $union = 0;
            $seen = [];
            foreach (explode(',', (string) $signature) as $mask) {
                $cell = (int) $mask & $visible;
                $union |= $cell;
                // Withheld segments can collapse several session masks into one visible cell.
                // Count a participant once per cell, however often they returned.
                if (! isset($seen[$cell])) {
                    $contributors[$cell] = ($contributors[$cell] ?? 0) + $count;
                    $seen[$cell] = true;
                }
            }
            $visitors[$union] = ($visitors[$union] ?? 0) + $count;
        }

        return min($visitors) >= 5 && min($sessions) >= 5 && min($contributors) >= 5;
    }

    private function maps(string $name, array $metrics, ?array $parent = null): array
    {
        $maps = [];
        foreach (AnalysisContract::MAPS as $field => $denominator) {
            $values = [];
            $hidden = 0;
            foreach ($this->groups[$name][$field] ?? [] as $key => $bucket) {
                $count = $bucket['value'];
                $people = $bucket['visitors'];
                if ($people < 5 || ! Contract::safeDifference($metrics['visitors'], $people)
                    || ! Contract::safeDifference($metrics[$denominator], $count)
                    || ($parent !== null && (! AnalysisContract::safeCell(
                        $parent[$denominator], $parent[$field][$key] ?? 0, $metrics[$denominator], $count
                    ) || ! AnalysisContract::safeCell(
                        $parent['visitors'], $this->groups['all'][$field][$key]['visitors'] ?? 0, $metrics['visitors'], $people
                    )))) {
                    $hidden = max($hidden, $people);

                    continue;
                }
                $values[$key] = $count;
            }
            // Five hidden requests may all belong to a single visitor who also occurs in the visible set.
            if ($field !== 'page_visitors' && (($hidden > 0 && ($parent !== null || $hidden < 5))
                || ! Contract::safeDifference($metrics[$denominator], array_sum($values)))) {
                $values = [];
            }
            ksort($values);
            $maps[$field] = $values;
        }

        return $maps;
    }

    public function disclose(array $day, array $pages): ?array
    {
        if ($this->incomplete || ! isset($this->groups['all'])) {
            return null;
        }
        $output = ['definition' => $this->rules['definition']] + $this->maps('all', $day) + ['segments' => []];
        foreach ($this->metrics as $name => $summary) {
            $segment = $summary->segment($day['funnel']['name'] ?? null);
            if ($segment === null) {
                continue;
            }
            $segment['filters'] = $this->rules['segments'][$name];
            $segment += $this->maps($name, $segment, $output + $day);
            foreach ($segment['conversions'] as $goal => $count) {
                if (! AnalysisContract::safeCell($day['visitors'], $day['conversions'][$goal] ?? 0, $segment['visitors'], $count)) {
                    unset($segment['conversions'][$goal]);
                }
            }
            if (isset($segment['funnel']) && ! AnalysisContract::safeFunnel($day, $segment)) {
                unset($segment['funnel']);
            }
            if (AnalysisContract::validSegment($segment, $day, $output, $pages)) {
                $output['segments'][$name] = $segment;
            }
        }
        if (! $this->safePartitions($output['segments'])) {
            $output['segments'] = [];
        }
        ksort($output['segments']);

        return AnalysisContract::valid($output, $day, $pages) ? $output : null;
    }
}
