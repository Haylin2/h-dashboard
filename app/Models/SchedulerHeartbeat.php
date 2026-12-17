<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Last-run evidence for the Laravel scheduler (issue #2333).
 *
 * `ops:heartbeat` upserts the `schedule` row on every scheduled minute. If the
 * cron/timer that runs `schedule:run` dies, this timestamp stops moving and
 * `ops:check` (or an external monitor reading the table) can alert on its age.
 *
 * @property int $id
 * @property string $name
 * @property Carbon $last_run_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SchedulerHeartbeat extends Model
{
    public const NAME_SCHEDULE = 'schedule';

    protected $fillable = [
        'name',
        'last_run_at',
    ];

    protected function casts(): array
    {
        return [
            'last_run_at' => 'datetime',
        ];
    }

    public static function touchSchedule(): self
    {
        return static::query()->updateOrCreate(
            ['name' => self::NAME_SCHEDULE],
            ['last_run_at' => now()],
        );
    }

    public static function scheduleLastRunAt(): ?Carbon
    {
        $heartbeat = static::query()
            ->where('name', self::NAME_SCHEDULE)
            ->first();

        return $heartbeat instanceof self ? $heartbeat->last_run_at : null;
    }
}
