<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('amyla_insights_days', function (Blueprint $table): void {
            $table->string('environment', 16);
            $table->string('site', 64);
            $table->date('day');
            $table->primary(['environment', 'site', 'day']);

            $table->json('totals');
            $table->unsignedBigInteger('revision');
            $table->unsignedBigInteger('acknowledged')->default(0);
            $table->unsignedBigInteger('available_at')->default(0);
            $table->uuid('lease')->nullable();
            $table->unsignedInteger('failures')->default(0);
            $table->string('blocked', 16)->nullable();
            $table->index(['environment', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('amyla_insights_days');
    }
};
