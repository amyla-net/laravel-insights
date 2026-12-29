<?php

declare(strict_types=1);

namespace Amyla\Insights;

/**
 * Temporary counters for one estimated visitor on one UTC day.
 * Active state keeps a last-page marker and bounded aggregates for reviewed filters.
 *
 * @internal
 */
final class Visit
{
    private const IDLE = 1800;

    private function __construct(public array $counters, public ?array $visit) {}

    public static function start(?string $version, ?array $funnel): self
    {
        return new self([
            'version' => $version, 'tracked_views' => 0, 'pageviews' => 0,
            'sessions' => 0, 'bounces' => 0, 'duration_seconds' => 0, 'converted' => [],
            'steps' => $funnel ? array_fill(0, count($funnel['pages']) + 1, 0) : [],
        ], null);
    }

    public static function load(object $row): self
    {
        return new self(json_decode($row->counters, true, flags: JSON_THROW_ON_ERROR),
            $row->visit === null ? null : json_decode($row->visit, true, flags: JSON_THROW_ON_ERROR));
    }

    public function fields(): array
    {
        return [
            'counters' => json_encode($this->counters, JSON_THROW_ON_ERROR),
            'visit' => $this->visit === null ? null : json_encode($this->visit, JSON_THROW_ON_ERROR),
            'expires_at' => $this->visit === null ? null : $this->visit['last'] + self::IDLE,
        ];
    }

    /** @param  list<string>  $events */
    public function observe(int $time, ?string $page, ?string $marker, array $events, array $rules, ?callable $firstTouch = null): bool
    {
        if ($this->visit !== null) {
            if ($time < $this->visit['seen']) {
                // Out-of-order commits cannot be replayed without storing a browsing history.
                return false;
            }
            if ($time - $this->visit['last'] >= self::IDLE) {
                $this->close();
            }
        }
        $funnel = $rules['funnel'];
        if ($page !== null) {
            $this->counters['tracked_views']++;
            if ($this->visit === null) {
                $this->visit = ['start' => $time, 'last' => $time, 'marker' => null, 'views' => 0, 'step' => 0];
                if (isset($rules['analysis']) && $firstTouch !== null && ($this->counters['analysis'] ?? null) !== false) {
                    $this->visit['analysis'] = VisitAnalysis::begin($rules['analysis']['segments'], $firstTouch(), $page);
                    $this->visit['analysis']['goal'] = $funnel['goal'] ?? null;
                }
            }
            // Reloads count as requests but never extend the session or advance a funnel.
            if ($marker === null || $marker !== $this->visit['marker']) {
                $this->visit['marker'] = $marker;
                $this->visit['last'] = $time;
                $this->visit['views']++;
                if (($funnel['pages'][$this->visit['step']] ?? null) === $page) {
                    $this->visit['step']++;
                }
            }
        }
        if ($this->visit !== null) {
            $this->visit['seen'] = $time;
            $goals = array_intersect($events, $rules['goals']);
            if (isset($this->visit['analysis']) && ! VisitAnalysis::observe($this->visit['analysis'], $time, $page, $goals)) {
                unset($this->visit['analysis']);
                $this->counters['analysis'] = false;
            }
            foreach ($goals as $event) {
                $this->counters['converted'][$event] = true;
                if ($funnel !== null && $event === $funnel['goal'] && $this->visit['step'] === count($funnel['pages'])) {
                    $this->visit['step']++;
                }
            }
        }

        return true;
    }

    public function close(): void
    {
        if ($this->visit === null) {
            return;
        }

        if (isset($this->visit['analysis'])) {
            try {
                VisitAnalysis::close($this->counters, $this->visit);
            } catch (\TypeError|\ErrorException) {
                // Incomplete optional session state must never change the independent base counters.
                $this->counters['analysis'] = false;
            }
        }
        $this->counters['sessions']++;
        $this->counters['pageviews'] += $this->visit['views'];
        $this->counters['duration_seconds'] += $this->visit['last'] - $this->visit['start'];
        if ($this->visit['views'] === 1) {
            $this->counters['bounces']++;
        }
        for ($step = 0; $step < $this->visit['step']; $step++) {
            $this->counters['steps'][$step]++;
        }
        $this->visit = null;
    }
}
