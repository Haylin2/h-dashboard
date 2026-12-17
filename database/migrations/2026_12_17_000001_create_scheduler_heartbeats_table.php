<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Issue #2333 — the scheduler had no last-run evidence. `ops:heartbeat`
 * upserts the single `schedule` row every minute the Laravel scheduler runs;
 * `ops:check` and external monitors compare `last_run_at` with
 * `monitoring.heartbeat.max_age_minutes`.
 *
 * Deliberately NOT in `TableRegistry`: this is scheduler state, not hospital
 * data, and a restore must never replace the run history (same rule as
 * `backup_runs`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduler_heartbeats', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50)->unique();
            $table->timestamp('last_run_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduler_heartbeats');
    }
};
