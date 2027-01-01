<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\Delivery;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\DatabaseTestCase;

/** @phpstan-import-type Claim from DailyReports */
final class DailyReportsTest extends DatabaseTestCase
{
    private const DAY = '2026-12-26';

    private const PREVIOUS = '2026-12-25';

    private const PAGE = [
        'pages' => 'home',
        'referrers' => 'direct',
        'countries' => 'DE',
        'devices' => 'mobile',
        'browsers' => 'safari',
    ];

    private DailyReports $reports;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(self::DAY.' 12:00:00 UTC');
        $this->reports = app(DailyReports::class);
    }

    /** @return list<Claim> */
    private function pending(int $limit = 10): array
    {
        return iterator_to_array($this->reports->claim($limit), false);
    }

    /** @return Claim */
    private function nextClaim(): array
    {
        $items = $this->pending(1);
        $this->assertCount(1, $items);

        return $items[0];
    }

    public function test_sqlite_acquires_the_write_lock_before_reading_existing_totals(): void
    {
        $this->reports->record('example.org', self::DAY, self::PAGE);

        DB::enableQueryLog();
        try {
            $this->reports->record('example.org', self::DAY, self::PAGE);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertStringStartsWith('insert ', $queries[0]['query']);
        $this->assertSame(2, $this->nextClaim()['payload']['views'] ?? null);
    }

    public function test_new_visits_during_delivery_remain_pending_after_the_first_acknowledgement(): void
    {
        $this->reports->record('example.org', self::DAY, self::PAGE);
        $first = $this->nextClaim();
        $this->assertSame(1, $first['revision']);

        $this->reports->record('example.org', self::DAY, self::PAGE);
        $this->reports->record('example.org', self::DAY, [...self::PAGE, 'pages' => 'contact']);
        $this->reports->record('example.org', self::DAY);
        $this->assertSame([], $this->pending());
        $this->reports->settle($first, Delivery::Accepted);
        $this->assertDatabaseHas('amyla_insights_days', ['acknowledged' => 1, 'revision' => 4]);

        $next = $this->nextClaim();
        $this->assertSame([...$this->sample(), 'revision' => 4], $next['payload']);
        $this->reports->settle($next, Delivery::Duplicate);
        $this->assertSame([], $this->pending());
        $this->assertDatabaseCount('amyla_insights_days', 1);
    }

    public function test_a_crashed_worker_can_be_replaced_and_late_results_do_not_release_the_new_lease(): void
    {
        $this->reports->record('example.com', self::DAY);
        $old = $this->nextClaim();
        $this->travel(119)->seconds();
        $this->assertSame([], $this->pending());
        $this->travel(1)->second();
        $replacement = $this->nextClaim();
        $this->assertNotSame($old['lease'], $replacement['lease']);
        $this->assertSame($old['payload'], $replacement['payload']);

        $this->reports->settle($old, Delivery::Accepted);
        $this->assertDatabaseHas('amyla_insights_days', ['acknowledged' => 0, 'lease' => $replacement['lease']]);
        $this->reports->settle($replacement, Delivery::Duplicate);
        $this->reports->settle($old, Delivery::Conflict);
        $this->assertDatabaseHas('amyla_insights_days', ['acknowledged' => 1, 'blocked' => null, 'lease' => null]);
    }

    public function test_a_slow_batch_only_leases_the_report_currently_in_flight(): void
    {
        foreach (range(1, 5) as $offset) {
            $this->reports->record('example.org', now('UTC')->subDays($offset)->toDateString());
        }

        $delivered = 0;
        foreach ($this->reports->claim(5, true) as $claim) {
            $active = DB::table('amyla_insights_days')->whereNotNull('lease')->sole();
            $this->assertSame($claim['lease'], $active->lease);
            $this->assertSame(120, $active->available_at - now('UTC')->getTimestamp());
            $this->travel(30)->seconds();
            $this->reports->settle($claim, Delivery::Accepted);
            $delivered++;
        }

        $this->assertSame(5, $delivered);
        $this->assertSame([], $this->pending());
    }

    public function test_a_batch_skips_a_candidate_changed_after_selection(): void
    {
        $this->reports->record('example.org', self::DAY);
        $this->reports->record('example.org', self::PREVIOUS);
        foreach ($this->reports->claim(2) as $claim) {
            $this->assertSame(self::PREVIOUS, $claim['day']);
            $this->reports->record('example.org', self::DAY, self::PAGE);
        }

        $latest = $this->nextClaim();
        $this->assertSame(self::DAY, $latest['day']);
        $this->assertSame(2, $latest['revision']);
    }

    public function test_a_slow_batch_cannot_reset_another_workers_backoff_with_stale_failure_counts(): void
    {
        $this->reports->record('example.org', self::PREVIOUS);
        $this->reports->record('example.org', self::DAY);
        foreach ($this->reports->claim(2) as $claim) {
            $this->assertSame(self::PREVIOUS, $claim['day']);
            $this->reports->settle($this->nextClaim(), Delivery::Retry);
            $this->travel(60)->seconds();
        }
        $this->assertSame(1, $this->nextClaim()['failures']);
    }

    public function test_retry_delay_is_jittered_within_a_doubling_window_and_resets_after_success(): void
    {
        $this->reports->record('example.org', self::DAY, self::PAGE);
        $claim = $this->nextClaim();
        $original = $claim['payload'];
        foreach ([60, 120, 240, 480, 960, 1920, 3600, 3600] as $i => $maximum) {
            $this->reports->settle($claim, $i === 0 ? Delivery::Unavailable : Delivery::Retry);
            $seconds = DB::table('amyla_insights_days')->value('available_at') - now('UTC')->getTimestamp();
            $this->assertGreaterThanOrEqual(intdiv($maximum, 2), $seconds);
            $this->assertLessThanOrEqual($maximum, $seconds);
            $this->travel($seconds - 1)->seconds();
            $this->assertSame([], $this->pending());
            $this->travel(1)->second();
            $claim = $this->nextClaim();
            $this->assertSame($i + 1, $claim['failures']);
            $this->assertSame($original, $claim['payload']);
        }

        $this->reports->settle($claim, Delivery::Accepted);
        $this->reports->record('example.org', self::DAY);
        $this->assertSame(0, $this->nextClaim()['failures']);
    }

    public function test_pending_sites_respect_server_minimum_leases_and_scope_without_claiming_early(): void
    {
        $this->reports->record('example.org', self::PREVIOUS);
        $this->reports->settle($this->nextClaim(), Delivery::Retry, 7200);
        $available = DB::table('amyla_insights_days')->value('available_at');
        $seconds = $available - now('UTC')->getTimestamp();
        $this->assertGreaterThanOrEqual(7200, $seconds);
        $this->assertLessThanOrEqual(7230, $seconds);
        $this->reports->record('example.com', self::DAY);
        $pending = fn ($through) => $this->reports->pendingSites(Contract::sites(), $through);
        $claims = fn () => iterator_to_array($this->reports->claim(1, sites: ['example.org']));

        $this->travel($seconds - 1)->seconds();
        $this->assertSame(['example.com' => 0], $pending($available - 1));
        $this->assertSame(['example.com' => 0, 'example.org' => $available], $pending($available));
        $this->assertSame([], $claims());
        config(['insights.project' => 'different-site']);
        $this->assertSame([], $pending($available));
        config(['insights.project' => 'example-site']);

        $this->travel(1)->second();
        $retry = $claims()[0];
        $this->assertSame(self::PREVIOUS, $retry['day']);
        $this->assertSame(['example.com' => 0], $pending($available));
        $this->assertSame([], $claims());
        $this->travel(120)->seconds();
        $replacement = $claims()[0];
        $this->reports->settle($retry, Delivery::Accepted);
        $this->reports->settle($replacement, Delivery::Conflict);
        $this->assertSame([], $claims());
        $this->assertDatabaseHas('amyla_insights_days', ['day' => self::PREVIOUS, 'blocked' => 'conflict']);
        $this->assertCount(1, $this->pending());
    }

    public function test_pending_sites_are_distinct_and_ordered_by_earliest_availability(): void
    {
        $this->reports->record('example.org', self::DAY);
        $this->reports->record('example.org', self::PREVIOUS);
        $this->reports->record('example.com', self::DAY);
        foreach ($this->pending() as $claim) {
            $this->reports->settle($claim, Delivery::Retry, $claim['site'] === 'example.org' ? 100 : 200);
        }
        $through = now('UTC')->getTimestamp() + 240;
        $this->assertSame(['example.org', 'example.com'], array_keys($this->reports->pendingSites(Contract::sites(), $through)));
        config(['insights.enabled' => false]);
        $this->assertSame([], $this->reports->pendingSites(Contract::sites(), $through));
    }

    public function test_oversized_retry_hints_cannot_overflow_or_prevent_normal_expiry(): void
    {
        $this->reports->record('example.org', self::DAY);
        $this->reports->settle($this->nextClaim(), Delivery::Retry, PHP_INT_MAX);
        $this->travel(179)->days();
        $this->assertSame([], $this->reports->pendingSites(Contract::sites(), now('UTC')->getTimestamp()));
        $this->assertSame([], $this->pending());
        $this->travel(1)->day();
        $this->assertSame(1, $this->reports->prune());
    }

    public function test_conflicts_and_rejections_are_blocked_independently_until_released(): void
    {
        $this->reports->record('example.org', self::DAY);
        $this->reports->record('example.com', self::DAY);
        foreach ($this->pending() as $claim) {
            $this->reports->settle($claim, $claim['site'] === 'example.org' ? Delivery::Conflict : Delivery::Rejected);
        }
        $this->reports->record('example.org', self::DAY, self::PAGE);
        $this->travel(2)->hours();
        $this->assertSame([], $this->pending());
        $this->assertDatabaseHas('amyla_insights_days', ['site' => 'example.org', 'blocked' => 'conflict']);
        $this->assertDatabaseHas('amyla_insights_days', ['site' => 'example.com', 'blocked' => 'rejected']);
        $this->assertFalse($this->reports->unblock('example.org', self::PREVIOUS));
        $this->assertTrue($this->reports->unblock('example.org', self::DAY));
        $this->assertFalse($this->reports->unblock('example.org', self::DAY));

        $released = $this->pending();
        $this->assertCount(1, $released);
        $this->assertSame('example.org', $released[0]['site']);
        $this->assertSame(2, $released[0]['revision']);
    }

    public function test_only_completed_missing_days_can_be_declared_zero_and_later_corrected(): void
    {
        $this->assertFalse($this->reports->markZero('example.com', self::DAY));
        $this->assertFalse($this->reports->markZero('example.com', '2026-06-29'));
        $this->assertFalse($this->reports->markZero('other.test', self::PREVIOUS));
        $this->assertTrue($this->reports->markZero('example.com', self::PREVIOUS));
        $this->assertFalse($this->reports->markZero('example.com', self::PREVIOUS));

        $zero = $this->nextClaim();
        $this->assertTrue(Contract::valid($zero['payload']));
        $this->assertSame(1, $zero['payload']['schema_version']);
        $this->assertSame(0, $zero['payload']['views']);
        $this->assertSame(0, $zero['payload']['contacts']);
        $this->reports->settle($zero, Delivery::Accepted);
        $this->reports->record('example.com', self::PREVIOUS, self::PAGE);
        $this->assertFalse($this->reports->markZero('example.com', self::PREVIOUS));
        $updated = $this->nextClaim();
        $this->assertSame(2, $updated['revision']);
        $this->assertSame(1, $updated['payload']['views'] ?? null);
    }

    public function test_the_utc_retention_window_and_pruning_are_environment_scoped(): void
    {
        $oldest = '2026-06-30';
        $this->assertSame($oldest, Contract::earliest());
        $this->reports->record('example.com', $oldest);
        $this->reports->record('example.com', self::DAY);
        app()->instance('env', 'local');
        config(['app.env' => 'local']);
        $this->assertSame([], $this->pending());
        $this->reports->record('example.com', $oldest, self::PAGE);
        app()->instance('env', 'testing');
        config(['app.env' => 'testing']);
        $this->assertSame(0, $this->reports->prune());

        $this->travelTo('2026-12-27 00:00:00 UTC');
        $pending = $this->pending();
        $this->assertCount(1, $pending);
        $this->assertSame(self::DAY, $pending[0]['day']);
        $this->assertSame(1, $this->reports->prune());
        $this->assertDatabaseCount('amyla_insights_days', 2);
        $this->assertDatabaseHas('amyla_insights_days', ['environment' => 'local', 'day' => $oldest]);
    }

    public function test_disabled_capture_and_mismatched_environment_prevent_new_activity(): void
    {
        $this->reports->record('example.org', self::DAY);
        config(['insights.enabled' => false]);
        $this->reports->record('example.org', self::DAY);
        $this->assertSame([], $this->pending());
        $this->assertDatabaseHas('amyla_insights_days', ['revision' => 1]);
        config(['insights.enabled' => true]);
        app()->instance('env', 'production');
        $this->reports->record('example.org', self::DAY);
        $this->assertFalse($this->reports->markZero('example.org', self::PREVIOUS));
        $this->assertSame([], $this->pending());
        $this->assertDatabaseCount('amyla_insights_days', 1);
        $this->expectException(LogicException::class);
        $this->reports->prune();
    }

    public function test_invalid_inputs_never_create_a_row(): void
    {
        foreach ([
            ['other.test', self::DAY, null],
            ['example.org', '2026-11-31', null],
            ['example.org', '2026-12-27', null],
            ['example.org', self::DAY, ['pages' => 'home']],
            ['example.org', self::DAY, [...self::PAGE, 'pages' => '/secret']],
            ['example.org', self::DAY, [...self::PAGE, 'ip' => '192.0.2.1']],
        ] as $arguments) {
            try {
                $this->reports->record(...$arguments);
                $this->fail('Invalid input accepted');
            } catch (InvalidArgumentException) {
                $this->assertDatabaseCount('amyla_insights_days', 0);
            }
        }
    }

    public function test_stored_extra_fields_cannot_override_report_metadata_or_leave_the_database(): void
    {
        $this->reports->record('example.org', self::DAY);
        $row = DB::table('amyla_insights_days');
        $totals = json_decode($row->value('totals'), true, flags: JSON_THROW_ON_ERROR);
        $totals['site'] = 'example.com';
        $totals['revision'] = 999;
        $row->update(['totals' => json_encode($totals, JSON_THROW_ON_ERROR)]);
        $claim = $this->nextClaim();
        $this->assertSame('example.org', $claim['site']);
        $this->assertSame(1, $claim['revision']);
        $this->assertSame([], $claim['payload']);
    }

    #[TestWith([1, 'contacts'])]
    #[TestWith([2, 'events'])]
    public function test_missing_stored_counters_cannot_be_sent_or_recreated_by_an_increment(int $version, string $counter): void
    {
        config(['insights.schema_version' => $version]);
        $events = $version === 2 ? ['signup'] : [];
        $this->reports->record('example.org', self::DAY, events: $events);
        $row = DB::table('amyla_insights_days');
        $totals = json_decode($row->value('totals'), true, flags: JSON_THROW_ON_ERROR);
        unset($totals[$counter]);
        $row->update(['totals' => json_encode($totals, JSON_THROW_ON_ERROR)]);

        $this->assertSame([], $this->nextClaim()['payload']);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Invalid daily totals.');
        $this->reports->record('example.org', self::DAY, events: $events);
    }

    public function test_counter_overflow_rolls_back_without_advancing_the_revision(): void
    {
        $this->reports->record('example.org', self::DAY);
        $row = DB::table('amyla_insights_days');
        $totals = json_decode($row->value('totals'), true, flags: JSON_THROW_ON_ERROR);
        $totals['contacts'] = 4_294_967_295;
        $row->update(['totals' => json_encode($totals, JSON_THROW_ON_ERROR)]);

        try {
            $this->reports->record('example.org', self::DAY);
            $this->fail('Overflowing the v1 counter must fail');
        } catch (LogicException) {
            $claim = $this->nextClaim();
            $this->assertSame(1, $claim['revision']);
            $this->assertSame(4_294_967_295, $claim['payload']['contacts'] ?? null);
        }
    }
}
