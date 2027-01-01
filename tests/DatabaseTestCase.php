<?php

declare(strict_types=1);

namespace Tests;

use Amyla\Insights\EventOutbox;
use Amyla\Insights\TrackingEvent;
use Illuminate\Support\Facades\DB;

/** @phpstan-import-type Event from TrackingEvent */
abstract class DatabaseTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $migration = require __DIR__.'/../database/migrations/2026_12_26_000001_create_amyla_insights_days_table.php';
        $migration->up();
        $scope = require __DIR__.'/../database/migrations/2026_12_26_000002_scope_amyla_insights_days_by_project.php';
        $scope->up();
        config(['insights.enabled' => true, 'insights.send_enabled' => false]);
    }

    /** @return list<Event> */
    protected function storedEvents(): array
    {
        $events = [];
        foreach (DB::table(EventOutbox::TABLE)->orderBy('id')->pluck('payload') as $payload) {
            $event = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($event) || ! TrackingEvent::valid($event)) {
                $this->fail('Invalid event in the outbox.');
            }
            $events[] = $event;
        }

        return $events;
    }
}
