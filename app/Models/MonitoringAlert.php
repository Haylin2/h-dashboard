<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Active/resolved alert state written by `ops:check` (issue #2333).
 *
 * One row per check: `ops:check` refreshes it while a threshold is breached
 * and stamps `resolved_at` when the check returns healthy. This is the
 * in-repo alert record; emission is through Laravel's logger (the `Log`
 * facade) because the repository has no outbound notification secrets.
 *
 * @property int $id
 * @property string $check
 * @property string $severity
 * @property string $message
 * @property array<string, mixed>|null $context
 * @property Carbon $first_seen_at
 * @property Carbon $last_seen_at
 * @property Carbon|null $resolved_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class MonitoringAlert extends Model
{
    public const SEVERITY_WARNING = 'warning';

    public const SEVERITY_CRITICAL = 'critical';

    protected $fillable = [
        'check',
        'severity',
        'message',
        'context',
        'first_seen_at',
        'last_seen_at',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * Create or refresh the active alert row for one check.
     *
     * @param  array<string, mixed>  $context
     */
    public static function record(string $check, string $severity, string $message, array $context = []): self
    {
        $alert = static::query()->where('check', $check)->first();

        if ($alert === null) {
            return static::query()->create([
                'check' => $check,
                'severity' => $severity,
                'message' => $message,
                'context' => $context,
                'first_seen_at' => now(),
                'last_seen_at' => now(),
                'resolved_at' => null,
            ]);
        }

        // A new incident after a resolved one gets a fresh first_seen_at;
        // retries inside the same incident keep the original timestamp.
        if ($alert->resolved_at !== null) {
            $alert->first_seen_at = now();
        }

        $alert->forceFill([
            'severity' => $severity,
            'message' => $message,
            'context' => $context,
            'last_seen_at' => now(),
            'resolved_at' => null,
        ])->save();

        return $alert;
    }

    /**
     * Resolve the active alert for one check, returning the closed row if any.
     */
    public static function resolve(string $check): ?self
    {
        $alert = static::query()
            ->where('check', $check)
            ->whereNull('resolved_at')
            ->first();

        if ($alert === null) {
            return null;
        }

        $alert->forceFill(['resolved_at' => now()])->save();

        return $alert;
    }
}
