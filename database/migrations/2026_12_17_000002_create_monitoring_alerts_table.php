<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Issue #2333 — one active/resolved alert state row per evaluated check.
 *
 * `ops:check` upserts the row while a threshold is breached and stamps
 * `resolved_at` when the check is healthy again, so the table stays bounded
 * and an operator can query "what is alerting right now" without log access.
 * Alert content is counts/thresholds only — never payloads or PII.
 *
 * Deliberately NOT in `TableRegistry`: this is scheduler state, not hospital
 * data, and a restore must never replace the alert history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monitoring_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('check', 50)->unique();
            $table->string('severity', 20);
            $table->text('message');
            $table->json('context')->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index('resolved_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monitoring_alerts');
    }
};
