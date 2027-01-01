<?php

declare(strict_types=1);

use Amyla\Insights\Contract;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @param  Closure(): void  $change */
    private function changeSchema(Closure $change): void
    {
        // ALTER TABLE implicitly commits on MySQL, leaving nothing for Laravel to commit.
        if (DB::connection() instanceof MySqlConnection) {
            $change();

            return;
        }

        DB::transaction($change);
    }

    public function up(): void
    {
        $this->changeSchema(function (): void {
            $days = DB::table('amyla_insights_days')->useWritePdo();
            $existing = $days->exists();
            $project = Contract::project();

            // Never silently assign a previous deployment's reports to a new receiver.
            if ($existing && ($project === null || config('insights.legacy_project') !== $project
                || (clone $days)->whereNotIn('site', Contract::sites())->exists())) {
                throw new RuntimeException('Verify existing sites and set insights.legacy_project to the original project before migrating.');
            }

            Schema::table('amyla_insights_days', function (Blueprint $table): void {
                $table->string('project', 64)->nullable();
                $table->dropIndex(['environment', 'day']);
            });

            if ($existing) {
                $days->update(['project' => $project]);
            }

            Schema::table('amyla_insights_days', function (Blueprint $table): void {
                $table->string('project', 64)->nullable(false)->change();
                $table->dropPrimary();
                $table->primary(['environment', 'project', 'site', 'day']);
                $table->index(['environment', 'project', 'day']);
            });
        });
    }

    public function down(): void
    {
        $this->changeSchema(function (): void {
            if (DB::table('amyla_insights_days')->useWritePdo()->distinct()->count('project') > 1) {
                throw new RuntimeException('Cannot remove project ownership from a shared outbox.');
            }

            Schema::table('amyla_insights_days', function (Blueprint $table): void {
                $table->dropIndex(['environment', 'project', 'day']);
                $table->dropPrimary();
                $table->primary(['environment', 'site', 'day']);
                $table->dropColumn('project');
                $table->index(['environment', 'day']);
            });
        });
    }
};
