<?php

declare(strict_types=1);

namespace Amyla\Insights;

use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * @internal Only aggregate counters pass back to the delivery queue.
 * All writers take locks in order: report day, private day, visitor.
 */
final class Measurement
{
    private const DAYS = 'amyla_insights_measurement';

    private const VISITORS = 'amyla_insights_visitors';

    public function __construct(private DailyReports $reports, private RequestClassifier $classifier) {}

    private static function rules(): ?array
    {
        $goals = config('insights.measurement.goals', []);
        $funnel = config('insights.measurement.funnel');
        $exclude = config('insights.measurement.exclude_attribute');
        if (! is_array($goals) || ! array_is_list($goals) || count($goals) > 64
            || ($exclude !== null && (! is_string($exclude) || $exclude === ''))) {
            return null;
        }
        foreach ($goals as $name) {
            if (! is_string($name) || ! Contract::event($name)) {
                return null;
            }
        }
        if ($funnel !== null) {
            if (! is_array($funnel) || count($funnel) !== 3
                || ! is_string($funnel['name'] ?? null) || ! Contract::event($funnel['name'])
                || ! in_array($funnel['goal'] ?? null, $goals, true)
                || ! is_array($funnel['pages'] ?? null) || ! array_is_list($funnel['pages'])
                || count($funnel['pages']) < 1 || count($funnel['pages']) > 7) {
                return null;
            }
            foreach ($funnel['pages'] as $page) {
                if (! is_string($page) || ! Contract::page($page)) {
                    return null;
                }
            }
        }

        $rules = ['goals' => $goals, 'funnel' => $funnel];
        $analysis = config('insights.measurement.analysis');
        if ($analysis !== null) {
            $rules['analysis'] = AnalysisRules::compile($analysis);
            if ($rules['analysis'] === null) {
                return null;
            }
        }

        return $rules;
    }

    private static function installed(): bool
    {
        return Schema::hasTable(self::DAYS) && Schema::hasTable(self::VISITORS);
    }

    public static function ready(): bool
    {
        try {
            return self::installed() && self::rules() !== null && filled(config('app.key')) && app('encrypter') !== null;
        } catch (Throwable) {
            return false;
        }
    }

    private function scope(string $table, ?string $site = null, ?string $day = null): Builder
    {
        $query = DB::table($table)->useWritePdo()->where('environment', app()->environment())
            ->where('project', Contract::project());
        if ($site !== null) {
            $query->where('site', $site);
        }
        if ($day !== null) {
            $query->where('day', $day);
        }

        return $query;
    }

    /** @param  list<string>  $events */
    public function record(Request $request, string $site, DateTimeImmutable $at, ?array $dimensions, array $events): void
    {
        if (Contract::version() !== 3 || ! Insights::enabled() || ($dimensions === null && $events === [])) {
            return;
        }

        $day = $at->format('Y-m-d');
        $today = Date::today('UTC')->toDateString();
        if ($this->scope(self::DAYS)->where('day', '<', $today)->exists()) {
            // Recover from a sleeping scheduler before attributing any new visits.
            $this->purge();
        }

        $this->reports->measure($site, $day, function (array $totals) use ($request, $site, $day, $at, $dimensions, $events): array {
            if ($dimensions !== null) {
                $totals['views']++;
                foreach ($dimensions as $name => $bucket) {
                    $totals[$name][$bucket] = ($totals[$name][$bucket] ?? 0) + 1;
                }
            }
            foreach ($events as $name) {
                $totals['events'][$name] = ($totals['events'][$name] ?? 0) + 1;
            }
            if ($day === Date::today('UTC')->toDateString()) {
                $this->attribute($request, $site, $day, $at->getTimestamp(), $dimensions, $events, $totals['views']);
                $totals['measurement'] = ['state' => 'pending'];
            }

            return $totals;
        });
    }

    private function attribute(Request $request, string $site, string $day, int $time, ?array $dimensions, array $events, int $views): void
    {
        $page = $dimensions['pages'] ?? null;
        $scope = ['environment' => app()->environment(), 'project' => Contract::project(), 'site' => $site, 'day' => $day];
        $days = $this->scope(self::DAYS, $site, $day);
        $current = (clone $days)->lockForUpdate()->first();
        if (! $current) {
            // When earlier views have lost their private state, never silently
            // restart that day's estimate. No visitor state for events alone.
            if ($views !== 1 || $page === null || ($rules = self::rules()) === null) {
                return;
            }
            $days->insert($scope + [
                'encrypted_secret' => '',
                'rules' => json_encode($rules, JSON_THROW_ON_ERROR),
            ]);
        } else {
            if ($current->incomplete) {
                return;
            }
            // Keep the rules from this day's first view, even across a configuration reload.
            $rules = json_decode($current->rules, true, flags: JSON_THROW_ON_ERROR);
        }

        $ip = $this->classifier->clientAddress($request);
        if ($ip === null || ! filled(config('app.key'))) {
            return;
        }
        try {
            if (($current->encrypted_secret ?? '') === '') {
                if ($page === null || ($current->visitors ?? 0) > 0) {
                    return;
                }
                $secret = base64_encode(random_bytes(32));
                $days->update(['encrypted_secret' => Crypt::encryptString($secret)]);
            } else {
                $secret = Crypt::decryptString($current->encrypted_secret);
            }
        } catch (Throwable) {
            $days->update(['incomplete' => true]);

            return;
        }
        [$family, $major, $device] = $this->classifier->visitorClass($request);
        $visitor = hash_hmac('sha256', "visitor\0".$ip."\0".$family."\0".$major."\0".$device, $secret);
        $query = $this->scope(self::VISITORS, $site, $day)->where('visitor', $visitor);
        $row = (clone $query)->lockForUpdate()->first();
        if ($row === null && $page === null) {
            return;
        }
        if ($row === null && ($current->visitors ?? 0) > 0 && ! $this->scope(self::VISITORS, $site, $day)->exists()) {
            // The daily secret survived, but previously counted visitors disappeared.
            $days->update(['incomplete' => true]);

            return;
        }
        $visit = $row ? Visit::load($row) : Visit::start($major === null ? $family : $family.'.'.$major, $rules['funnel']);
        $marker = $page === null ? null : hash_hmac('sha256', "page\0".$request->getPathInfo(), $secret);
        $firstTouch = static fn () => AnalysisRules::firstTouch($request, $dimensions['referrers'], $rules['analysis']);
        if (! $visit->observe($time, $page, $marker, $events, $rules, $firstTouch)) {
            $days->update(['incomplete' => true]);

            return;
        }
        if ($row === null) {
            $query->insert($scope + ['visitor' => $visitor] + $visit->fields());
        } else {
            $query->update($visit->fields());
        }

        if ($page !== null) {
            $days->update([
                'tracked_views' => ($current->tracked_views ?? 0) + 1,
                'visitors' => ($current->visitors ?? 0) + (int) ($row === null),
            ]);
        }
    }

    public function closeExpired(): void
    {
        if (! Insights::storageAllowed() || ! self::installed()) {
            return;
        }
        $today = Date::today('UTC')->toDateString();
        $now = Date::now('UTC')->getTimestamp();
        $sites = $this->scope(self::VISITORS, day: $today)->where('expires_at', '<=', $now)->distinct()->pluck('site');
        foreach ($sites as $site) {
            DB::transaction(function () use ($site, $today, $now): void {
                $this->scope(self::DAYS, $site, $today)->lockForUpdate()->first();
                $visitors = $this->scope(self::VISITORS, $site, $today);
                (clone $visitors)->where('expires_at', '<=', $now)->chunkById(256, static function ($rows) use ($visitors): void {
                    foreach ($rows as $row) {
                        $visit = Visit::load($row);
                        $visit->close();
                        (clone $visitors)->where('visitor', $row->visitor)->update($visit->fields());
                    }
                }, 'visitor');
            }, attempts: 3);
        }
    }

    private function closeDay(string $site, string $day, array $totals): array
    {
        $days = $this->scope(self::DAYS, $site, $day);
        $current = (clone $days)->lockForUpdate()->first();
        $visitors = $this->scope(self::VISITORS, $site, $day);
        $totals['measurement'] = ['state' => 'unavailable'];
        if ($current && ! $current->incomplete && $current->visitors > 0) {
            $summary = new MeasurementSummary;
            $rules = json_decode($current->rules, true, flags: JSON_THROW_ON_ERROR);
            $analysis = isset($rules['analysis']) ? new AnalysisSummary($rules['analysis']) : null;
            foreach ((clone $visitors)->select(['counters', 'visit'])->cursor() as $row) {
                $visitor = Visit::load($row);
                $summary->add($visitor);
                try {
                    $analysis?->add($visitor->counters);
                } catch (\TypeError|\ErrorException) {
                    // Incomplete optional counters cannot block expiry or the independent day totals.
                    $analysis = null;
                }
            }
            $totals['measurement'] = $summary->disclose($totals['browsers'], (int) $current->visitors,
                (int) $current->tracked_views, $rules['funnel']['name'] ?? null);
            if ($totals['measurement']['state'] === 'complete' && $analysis !== null) {
                try {
                    $breakdowns = $analysis->disclose($totals['measurement'], $totals['pages']);
                } catch (\TypeError|\ErrorException) {
                    $breakdowns = null;
                }
                if ($breakdowns !== null) {
                    $totals['measurement']['analysis'] = $breakdowns;
                }
            }
        }
        $visitors->delete();
        $days->delete();

        return $totals;
    }

    public function purge(): void
    {
        if (! Insights::storageAllowed() || ! self::installed()) {
            return;
        }
        $today = Date::today('UTC')->toDateString();
        $expired = $this->scope(self::DAYS)->where('day', '<', $today);
        if ((clone $expired)->where('day', '<', Date::yesterday('UTC')->toDateString())->exists()
            || (Date::now('UTC')->format('H:i') > '00:15' && (clone $expired)->exists())) {
            try {
                Log::warning('Amyla Insights detected overdue temporary measurement data.');
            } catch (Throwable) {
                // A failed logger must not prevent expiry of sensitive state.
            }
        }
        // Query the outbox as well. If a day lost its temporary data it still needs a
        // final unavailable revision. No visitor state is ever reconstructed.
        $pending = $this->scope('amyla_insights_days')->where('day', '<', $today)
            ->where('totals->measurement->state', 'pending')->get(['site', 'day']);
        foreach ($pending as $row) {
            $this->reports->finalize($row->site, $row->day, fn (array $totals) => $this->closeDay($row->site, $row->day, $totals));
        }
        // Also remove stale data for disabled sites and abandoned or deleted outbox entries.
        $this->scope(self::VISITORS)->where('day', '<', $today)->delete();
        $expired->delete();
        $this->closeExpired();
    }
}
