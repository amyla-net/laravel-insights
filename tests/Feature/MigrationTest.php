<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class MigrationTest extends TestCase
{
    private const SCOPE_MIGRATION = __DIR__.'/../../database/migrations/2026_12_26_000002_scope_amyla_insights_days_by_project.php';

    protected function setUp(): void
    {
        parent::setUp();
        $create = require __DIR__.'/../../database/migrations/2026_12_26_000001_create_amyla_insights_days_table.php';
        $create->up();
        DB::table('amyla_insights_days')->insert([
            'environment' => 'local', 'site' => 'example.org', 'day' => '2026-03-01',
            'totals' => '{"views":0,"contacts":3,"pages":[],"referrers":[],"countries":[],"devices":[],"browsers":[]}',
            'revision' => 3, 'acknowledged' => 2, 'failures' => 1, 'available_at' => 12345,
        ]);
    }

    public function test_an_upgrade_requires_explicit_ownership_and_preserves_delivery_state(): void
    {
        $scope = require self::SCOPE_MIGRATION;
        $table = 'amyla_insights_days';
        $before = (array) DB::table($table)->sole();
        foreach ([[null, ['example.org']], ['wrong', ['example.org']], ['example-site', ['example.com']]] as [$owner, $sites]) {
            config(['insights.legacy_project' => $owner, 'insights.sites' => $sites]);
            try {
                $scope->up();
                $this->fail('Legacy rows need a verified project and sites.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('insights.legacy_project', $error->getMessage());
            }
            $this->assertFalse(Schema::hasColumn($table, 'project'));
            $this->assertSame($before, (array) DB::table($table)->sole());
        }

        config(['insights.legacy_project' => 'example-site', 'insights.sites' => ['example.org']]);
        $scope->up();
        $this->assertDatabaseHas($table, $before + ['project' => 'example-site']);
        $this->assertTrue(Schema::hasIndex($table, ['environment', 'project', 'site', 'day'], 'primary'));
        $this->assertTrue(Schema::hasIndex($table, ['environment', 'project', 'day']));
        $scope->down();
        $this->assertFalse(Schema::hasColumn($table, 'project'));
        $this->assertSame($before, (array) DB::table($table)->sole());
        $this->assertTrue(Schema::hasIndex($table, ['environment', 'day']));
    }

    public function test_a_rollback_cannot_join_different_projects(): void
    {
        $scope = require self::SCOPE_MIGRATION;
        config(['insights.legacy_project' => 'example-site']);
        $scope->up();
        $table = 'amyla_insights_days';
        DB::table($table)->insert([...(array) DB::table($table)->sole(), 'project' => 'second-shop']);
        try {
            $scope->down();
            $this->fail('A shared table must retain its project key.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('shared outbox', $error->getMessage());
        }
        $this->assertTrue(Schema::hasColumn($table, 'project'));
        $this->assertDatabaseCount($table, 2);
    }
}
