<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('amyla_insights_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->string('environment', 16);
            $table->string('project', 64);
            $table->string('site', 253);
            $table->date('day');
            $table->json('payload');
            $table->uuid('lease')->nullable();
            $table->unsignedBigInteger('available_at')->default(0);
            $table->unsignedInteger('failures')->default(0);
            $table->index(['environment', 'project', 'site', 'available_at', 'id'], DB::getTablePrefix().'insights_events_due');
        });
    }

    public function down(): void
    {
        // Even a writer-side emptiness check can race a new event. Keep the migration recorded.
        throw new LogicException('Automatic rollback of amyla_insights_events is disabled. Leave the table in place when reverting the application.');
    }
};
