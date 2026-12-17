<?php

namespace App\Console\Commands;

use App\Models\SchedulerHeartbeat;
use Illuminate\Console\Command;

/**
 * Issue #2333 — writes the scheduler last-run row every scheduled minute.
 * Scheduled ahead of `ops:check` in bootstrap/app.php so a freshness check in
 * the same minute sees the current heartbeat. Silent on success: at one run
 * per minute an output line would drown the scheduler log.
 */
class OpsHeartbeat extends Command
{
    protected $signature = 'ops:heartbeat';

    protected $description = 'Record the scheduler heartbeat timestamp';

    public function handle(): int
    {
        SchedulerHeartbeat::touchSchedule();

        return self::SUCCESS;
    }
}
