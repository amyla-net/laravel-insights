<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Composer\InstalledVersions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Throwable;

/**
 * @internal Per-site observations. Cache loss must never affect event settlement.
 *
 * @phpstan-type PreviousRun array{requests: int, acknowledged_events: int, failed_requests: int, duration_ms: int}
 * @phpstan-type Metadata array{
 *     package_version: string, run_id: string, sent_at: string, batch_number: int,
 *     pending_before: int, retry_pending: int, oldest_pending_age_seconds: int,
 *     heartbeat: bool, scheduled_at?: string, previous_run?: PreviousRun
 * }
 */
final class DeliveryRun
{
    private const QUIET_SECONDS = 6 * 3600;

    /**
     * @var array<string, array{
     *     id: string, start: int, previous: PreviousRun|null,
     *     requests: int, acknowledged_events: int, failed_requests: int
     * }>
     */
    private array $runs = [];

    public private(set) bool $continueAfterRejection = false;

    /** @param  array<string, int>  $schedule  Target timestamps by site. */
    public function __construct(private readonly array $schedule = []) {}

    private static function key(string $site): string
    {
        return 'amyla:insights:delivery:'.hash('sha256', implode("\0", [
            app()->environment(), Contract::project(), config('insights.origin'), $site,
        ]));
    }

    /** Start the quiet period at the first managed slot, including on an empty install. */
    public static function heartbeatAt(string $site, int $slot): int
    {
        $key = self::key($site).':due';
        try {
            $due = Cache::get($key);
            if ($due === null) {
                Cache::add($key, $slot + self::QUIET_SECONDS, 7 * 86400);
                $due = Cache::get($key);
            }

            // Redis can return an integer timestamp as a decimal string.
            if (is_string($due) && ctype_digit($due)) {
                return (int) $due;
            }

            return is_int($due) ? $due : PHP_INT_MAX;
        } catch (Throwable) {
            return PHP_INT_MAX;
        }
    }

    public function reserveHeartbeat(string $site): bool
    {
        if (config('insights.schedule') !== true || ! isset($this->schedule[$site]) || isset($this->runs[$site])
            || self::heartbeatAt($site, $this->schedule[$site]) > Date::now('UTC')->getTimestamp()) {
            return false;
        }
        try {
            return Cache::add(self::key($site).':heartbeat', true, 60);
        } catch (Throwable) {
            return false;
        }
    }

    private function version(): string
    {
        // Never disclose a private branch name or commit.
        try {
            $version = InstalledVersions::getPrettyVersion('amyla/laravel-insights');
        } catch (Throwable) {
            return 'unknown';
        }

        return preg_match('/\Av?(\d{1,5}\.\d{1,5}\.\d{1,5})\z/', $version ?? '', $matches) ? $matches[1] : 'dev';
    }

    /** @return Metadata */
    public function meta(string $site, int $pending, int $retries, int $age, bool $heartbeat = false): array
    {
        if (! isset($this->runs[$site])) {
            try {
                $previous = Cache::get(self::key($site).':previous');
            } catch (Throwable) {
                $previous = null;
            }
            $this->runs[$site] = [
                'id' => (string) Str::uuid(), 'start' => hrtime(true), 'previous' => $previous,
                'requests' => 0, 'acknowledged_events' => 0, 'failed_requests' => 0,
            ];
        }
        $run = $this->runs[$site];
        $meta = [
            'package_version' => $this->version(), 'run_id' => $run['id'],
            'sent_at' => Date::now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'batch_number' => $run['requests'] + 1,
            'pending_before' => min(4_294_967_295, $pending),
            'retry_pending' => min(4_294_967_295, $retries),
            'oldest_pending_age_seconds' => min(4_294_967_295, max(0, $age)),
            'heartbeat' => $heartbeat,
        ];
        if (isset($this->schedule[$site])) {
            $meta['scheduled_at'] = Date::createFromTimestampUTC($this->schedule[$site])->format('Y-m-d\TH:i:s.u\Z');
        }
        if ($run['previous'] !== null) {
            $meta['previous_run'] = $run['previous'];
        }

        return $meta;
    }

    public function record(string $site, DeliveryAttempt $attempt): void
    {
        if ($attempt->result === Delivery::Deferred) {
            return;
        }
        $this->continueAfterRejection = $attempt->split;
        $run = &$this->runs[$site];
        $run['requests']++;
        $run['acknowledged_events'] += count($attempt->acknowledged);
        $run['failed_requests'] += (int) ($attempt->result !== Delivery::Accepted);
        $key = self::key($site);
        try {
            if ($attempt->result === Delivery::Accepted) {
                // Use the assigned second so HTTP latency cannot skip the sixth-hour slot.
                $at = $this->schedule[$site] ?? Date::now('UTC')->getTimestamp();
                Cache::put($key.':due', $at + self::QUIET_SECONDS, 7 * 86400);
            }
            Cache::put($key.':previous', [
                'requests' => $run['requests'], 'acknowledged_events' => $run['acknowledged_events'],
                'failed_requests' => $run['failed_requests'], 'duration_ms' => intdiv(hrtime(true) - $run['start'], 1_000_000),
            ], 7 * 86400);
        } catch (Throwable) {
            // Observations are best effort. Never replay a confirmed batch for telemetry.
        }
    }
}
