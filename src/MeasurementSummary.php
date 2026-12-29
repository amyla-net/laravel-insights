<?php

declare(strict_types=1);

namespace Amyla\Insights;

/** @internal Disclosure controls apply before any new metrics reach the durable outbox. */
final class MeasurementSummary
{
    private const MINIMUM = 5;

    private array $totals = [
        'visitors' => 0, 'tracked_views' => 0, 'pageviews' => 0, 'sessions' => 0, 'bounces' => 0, 'duration_seconds' => 0,
    ];

    private array $requests = [];

    private array $visitors = [];

    private array $converted = [];

    private array $steps = [];

    private array $reached = [];

    private array $dropped = [];

    public function add(Visit $visitor): void
    {
        $visitor->close();
        $this->addCounters($visitor->counters);
    }

    public function addCounters(array $row): void
    {
        $this->totals['visitors']++;
        foreach (['tracked_views', 'pageviews', 'sessions', 'bounces', 'duration_seconds'] as $name) {
            $this->totals[$name] += $row[$name];
        }
        $version = $row['version'];
        if ($version !== null) {
            $this->requests[$version] = ($this->requests[$version] ?? 0) + $row['tracked_views'];
            $this->visitors[$version] = ($this->visitors[$version] ?? 0) + 1;
        }
        foreach ($row['converted'] as $name => $converted) {
            $this->converted[$name] = ($this->converted[$name] ?? 0) + 1;
        }
        $previous = $row['sessions'];
        foreach ($row['steps'] as $step => $sessions) {
            $this->steps[$step] = ($this->steps[$step] ?? 0) + $sessions;
            $this->reached[$step] = ($this->reached[$step] ?? 0) + (int) ($sessions > 0);
            $this->dropped[$step] = ($this->dropped[$step] ?? 0) + (int) ($previous > $sessions);
            $previous = $sessions;
        }
    }

    private function safeRemainder(int $total, int $count): bool
    {
        return $total === $count || $total - $count >= self::MINIMUM;
    }

    private function versions(array $browsers): array
    {
        $requests = [];
        $families = [];
        $hidden = [];
        $visitors = 0;
        foreach ($this->visitors as $version => $count) {
            $family = explode('.', $version)[0];
            if ($count < self::MINIMUM || ! str_contains($version, '.')) {
                $hidden[$family] = ($hidden[$family] ?? 0) + $count;

                continue;
            }
            $visitors += $count;
            $requests[$version] = $this->requests[$version];
            $families[$family] = ($families[$family] ?? 0) + $requests[$version];
        }
        foreach ($families as $family => $count) {
            if (! $this->safeRemainder($browsers[$family] ?? 0, $count)
                || (isset($hidden[$family]) && $hidden[$family] < self::MINIMUM)) {
                return [];
            }
        }
        if (count($requests) > 64 || ! $this->safeRemainder($this->totals['visitors'], $visitors)
            || ! $this->safeRemainder($this->totals['tracked_views'], array_sum($requests))) {
            return [];
        }

        return $requests;
    }

    private function safeFunnel(): bool
    {
        $sessions = $this->totals['sessions'];
        $people = $this->totals['visitors'];
        foreach ($this->steps as $step => $count) {
            if ($count < self::MINIMUM || $this->reached[$step] < self::MINIMUM
                || ! $this->safeRemainder($sessions, $count)
                || ! $this->safeRemainder($people, $this->reached[$step])
                || ($this->dropped[$step] > 0 && $this->dropped[$step] < self::MINIMUM)) {
                return false;
            }
            $people = $this->reached[$step];
            $sessions = $count;
        }

        return $this->steps !== [];
    }

    public function segment(?string $funnel): ?array
    {
        $out = $this->disclose([], $this->totals['visitors'], $this->totals['tracked_views'], $funnel);
        if ($out['state'] !== 'complete') {
            return null;
        }
        unset($out['state'], $out['browser_versions']);

        return $out;
    }

    public function disclose(array $browsers, int $expectedVisitors, int $expectedViews, ?string $funnel): array
    {
        if ($this->totals['visitors'] !== $expectedVisitors || $this->totals['tracked_views'] !== $expectedViews) {
            return ['state' => 'unavailable'];
        }
        if ($expectedVisitors < self::MINIMUM) {
            return ['state' => 'suppressed'];
        }

        $out = ['state' => 'complete'] + $this->totals;
        $out['browser_versions'] = $this->versions($browsers);
        $out['conversions'] = array_filter($this->converted, fn (int $count) => $count >= self::MINIMUM
            && $this->safeRemainder($expectedVisitors, $count));
        if ($funnel !== null && $this->safeFunnel()) {
            $out['funnel'] = ['name' => $funnel, 'steps' => $this->steps];
        }

        return $out;
    }
}
