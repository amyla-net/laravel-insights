<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Private, short-lived data only. Keep both tables out of regular backups.
    public function up(): void
    {
        Schema::create('amyla_insights_measurement', function (Blueprint $table): void {
            $this->scope($table);
            $table->text('encrypted_secret');
            $table->json('rules');
            $table->unsignedBigInteger('visitors')->default(0);
            $table->unsignedBigInteger('tracked_views')->default(0);
            $table->boolean('incomplete')->default(false);
            $table->primary(['environment', 'project', 'site', 'day'], 'measurement_scope');
            $table->index(['environment', 'project', 'day'], 'measurement_day');
        });
        Schema::create('amyla_insights_visitors', function (Blueprint $table): void {
            $this->scope($table);
            $table->char('visitor', 64);
            $table->json('counters');
            $table->json('visit')->nullable();
            $table->unsignedBigInteger('expires_at')->nullable();
            $table->primary(['environment', 'project', 'site', 'day', 'visitor'], 'visitor_scope');
            $table->index(['environment', 'project', 'day', 'expires_at'], 'visitor_expiry');
            $table->foreign(['environment', 'project', 'site', 'day'], 'visitor_measurement')
                ->references(['environment', 'project', 'site', 'day'])
                ->on('amyla_insights_measurement')->cascadeOnDelete();
        });
    }

    private function scope(Blueprint $table): void
    {
        $table->string('environment', 16);
        $table->string('project', 64);
        $table->string('site', 64);
        $table->date('day');
    }

    public function down(): void
    {
        Schema::dropIfExists('amyla_insights_visitors');
        Schema::dropIfExists('amyla_insights_measurement');
    }
};
