<?php

/*
|--------------------------------------------------------------------------
| Operations Monitoring & Alert Thresholds (Issues #2276, #2333)
|--------------------------------------------------------------------------
|
| This file holds the thresholds `ops:check` evaluates on the schedule, and
| that an external monitoring stack can also compare against. The readiness
| probe itself lives at /ready and checks database, Redis and the queue
| connection; these values cover alerts that need an observer: failed queue
| jobs, disk usage, certificate expiry, backup age and scheduler heartbeat.
|
| `ops:check` records active alerts in `monitoring_alerts`, logs them via
| Laravel's logger and exits non-zero; `ops:heartbeat` writes the scheduler
| last-run row `ops:check` compares against. Delivery is log + record only
| (no outbound secrets live here).
|
| Keep the defaults conservative and never put secrets here. All values are
| env-overridable so a deployment can tune them without editing code.
|
*/

$certificateHost = env('MONITORING_CERT_HOST');
$certificateHost = is_string($certificateHost) ? trim($certificateHost) : '';

return [

    'failed_jobs' => [
        'enabled' => (bool) env('MONITORING_FAILED_JOBS_ENABLED', true),
        'threshold' => (int) env('MONITORING_FAILED_JOBS_THRESHOLD', 1),
        'window_minutes' => (int) env('MONITORING_FAILED_JOBS_WINDOW_MINUTES', 15),
    ],

    'disk' => [
        'enabled' => (bool) env('MONITORING_DISK_ENABLED', true),
        'path' => env('MONITORING_DISK_PATH') ?: storage_path(),
        'warn_percent' => (int) env('MONITORING_DISK_WARN_PERCENT', 85),
        'critical_percent' => (int) env('MONITORING_DISK_CRITICAL_PERCENT', 95),
    ],

    'certificate' => [
        'enabled' => (bool) env('MONITORING_CERT_ENABLED', false),
        'host' => $certificateHost,
        'port' => (int) env('MONITORING_CERT_PORT', 443),
        'warn_days' => (int) env('MONITORING_CERT_WARN_DAYS', 21),
        'critical_days' => (int) env('MONITORING_CERT_CRITICAL_DAYS', 7),
    ],

    'backup' => [
        'enabled' => (bool) env('MONITORING_BACKUP_ENABLED', true),
        // Scheduled backup:create runs daily at 02:00; 26h allows the run to
        // miss one clock hour before alerting.
        'max_age_hours' => (int) env('MONITORING_BACKUP_MAX_AGE_HOURS', 26),
    ],

    'heartbeat' => [
        'enabled' => (bool) env('MONITORING_HEARTBEAT_ENABLED', true),
        // ops:heartbeat runs every scheduled minute; five minutes tolerates a
        // slow schedule:run without hiding a dead scheduler.
        'max_age_minutes' => (int) env('MONITORING_HEARTBEAT_MAX_AGE_MINUTES', 5),
    ],

];
