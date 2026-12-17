<?php

namespace App\Console\Commands;

use App\Models\BackupRun;
use App\Models\MonitoringAlert;
use App\Models\SchedulerHeartbeat;
use App\Support\Ops\CertificateProbe;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Issue #2333 — config/monitoring.php shipped thresholds that nothing read.
 *
 * This scheduled command evaluates every configured check (failed jobs in the
 * window, disk usage, TLS certificate expiry when enabled, last successful
 * backup age and the scheduler heartbeat), records the active alert state in
 * `monitoring_alerts`, emits each alert through Laravel's logger and exits
 * non-zero while any check is alerting.
 *
 * Delivery is deliberately log + database record only: the repository has no
 * outbound notification secrets and picking a pager/bell recipient is an owner
 * decision. Point log shipping or an external monitor at `monitoring_alerts`
 * and `scheduler_heartbeats` without changing this command.
 */
class OpsCheck extends Command
{
    protected $signature = 'ops:check';

    protected $description = 'Evaluate config/monitoring.php alert thresholds and the scheduler heartbeat';

    /** @var list<string> */
    private array $alerts = [];

    public function handle(CertificateProbe $certificateProbe): int
    {
        // The Artisan command object is reused across calls in one process;
        // never let an earlier invocation's alerts leak into this one.
        $this->alerts = [];

        $this->checkFailedJobs();
        $this->checkDisk();
        $this->checkCertificate($certificateProbe);
        $this->checkBackup();
        $this->checkHeartbeat();

        if ($this->alerts !== []) {
            $this->warn(sprintf('ops:check: %d alert(s) active.', count($this->alerts)));

            return self::FAILURE;
        }

        $this->info('ops:check: all configured checks healthy.');

        return self::SUCCESS;
    }

    private function checkFailedJobs(): void
    {
        $check = 'failed_jobs';

        if (! (bool) config('monitoring.failed_jobs.enabled', true)) {
            $this->skip($check);

            return;
        }

        $threshold = max(1, (int) config('monitoring.failed_jobs.threshold', 1));
        $windowMinutes = max(1, (int) config('monitoring.failed_jobs.window_minutes', 15));

        $count = DB::table('failed_jobs')
            ->where('failed_at', '>=', now()->subMinutes($windowMinutes))
            ->count();

        $message = sprintf(
            '%d failed job(s) in the last %d minutes (threshold %d).',
            $count,
            $windowMinutes,
            $threshold,
        );

        if ($count < $threshold) {
            $this->healthy($check, $message);

            return;
        }

        $this->recordAlert($check, MonitoringAlert::SEVERITY_WARNING, $message, [
            'count' => $count,
            'threshold' => $threshold,
            'window_minutes' => $windowMinutes,
        ]);
    }

    private function checkDisk(): void
    {
        $check = 'disk';

        if (! (bool) config('monitoring.disk.enabled', true)) {
            $this->skip($check);

            return;
        }

        $path = (string) (config('monitoring.disk.path') ?: storage_path());
        $warnPercent = (int) config('monitoring.disk.warn_percent', 85);
        $criticalPercent = (int) config('monitoring.disk.critical_percent', 95);

        $total = @disk_total_space($path);
        $free = @disk_free_space($path);

        if ($total === false || $free === false || $total <= 0) {
            $this->recordAlert($check, MonitoringAlert::SEVERITY_WARNING, 'Disk usage could not be read for the configured path.', [
                'path' => $path,
            ]);

            return;
        }

        $usedPercent = round((($total - $free) / $total) * 100, 2);
        $message = sprintf(
            'Disk usage is %.2f%% (warning %d%%, critical %d%%).',
            $usedPercent,
            $warnPercent,
            $criticalPercent,
        );

        $context = [
            'used_percent' => $usedPercent,
            'warn_percent' => $warnPercent,
            'critical_percent' => $criticalPercent,
            'path' => $path,
        ];

        if ($usedPercent >= $criticalPercent) {
            $this->recordAlert($check, MonitoringAlert::SEVERITY_CRITICAL, $message, $context);

            return;
        }

        if ($usedPercent >= $warnPercent) {
            $this->recordAlert($check, MonitoringAlert::SEVERITY_WARNING, $message, $context);

            return;
        }

        $this->healthy($check, $message);
    }

    private function checkCertificate(CertificateProbe $certificateProbe): void
    {
        $check = 'certificate';

        if (! (bool) config('monitoring.certificate.enabled', false)) {
            $this->skip($check);

            return;
        }

        $host = trim((string) config('monitoring.certificate.host', ''));
        $port = (int) config('monitoring.certificate.port', 443);
        $warnDays = (int) config('monitoring.certificate.warn_days', 21);
        $criticalDays = (int) config('monitoring.certificate.critical_days', 7);

        if ($host === '' || $port < 1 || $port > 65535) {
            $this->recordAlert(
                $check,
                MonitoringAlert::SEVERITY_WARNING,
                'Certificate check is enabled but MONITORING_CERT_HOST/MONITORING_CERT_PORT is not configured.',
                [
                    'host_configured' => $host !== '',
                    'port' => $port,
                ],
            );

            return;
        }

        try {
            $days = $certificateProbe->daysRemaining($host, $port);
        } catch (Throwable $exception) {
            $this->recordAlert(
                $check,
                MonitoringAlert::SEVERITY_WARNING,
                sprintf('Certificate probe failed for %s:%d.', $host, $port),
                [
                    'host' => $host,
                    'port' => $port,
                    'error' => mb_substr($exception->getMessage(), 0, 200),
                ],
            );

            return;
        }

        $roundedDays = round($days, 1);
        $message = sprintf(
            'Certificate for %s has %.1f day(s) remaining (warning below %d, critical below %d).',
            $host,
            $roundedDays,
            $warnDays,
            $criticalDays,
        );
        $context = [
            'host' => $host,
            'port' => $port,
            'days_remaining' => $roundedDays,
            'warn_days' => $warnDays,
            'critical_days' => $criticalDays,
        ];

        if ($days < $criticalDays) {
            $this->recordAlert($check, MonitoringAlert::SEVERITY_CRITICAL, $message, $context);

            return;
        }

        if ($days < $warnDays) {
            $this->recordAlert($check, MonitoringAlert::SEVERITY_WARNING, $message, $context);

            return;
        }

        $this->healthy($check, $message);
    }

    private function checkBackup(): void
    {
        $check = 'backup';

        if (! (bool) config('monitoring.backup.enabled', true)) {
            $this->skip($check);

            return;
        }

        $maxAgeHours = max(1, (int) config('monitoring.backup.max_age_hours', 26));

        $run = BackupRun::query()
            ->where('status', BackupRun::STATUS_SUCCESS)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if ($run === null || $run->created_at === null) {
            $this->recordAlert($check, MonitoringAlert::SEVERITY_WARNING, 'No successful backup has been recorded.', [
                'max_age_hours' => $maxAgeHours,
            ]);

            return;
        }

        $ageSeconds = max(0, now()->timestamp - $run->created_at->timestamp);
        $ageHours = round($ageSeconds / 3600, 2);
        $message = sprintf(
            'Last successful backup was %.2f hour(s) ago (max %d hour(s)).',
            $ageHours,
            $maxAgeHours,
        );

        if ($ageSeconds >= $maxAgeHours * 3600) {
            $this->recordAlert($check, MonitoringAlert::SEVERITY_WARNING, $message, [
                'age_hours' => $ageHours,
                'max_age_hours' => $maxAgeHours,
                'last_success_at' => $run->created_at->toIso8601String(),
                'archive' => $run->archive,
            ]);

            return;
        }

        $this->healthy($check, $message);
    }

    private function checkHeartbeat(): void
    {
        $check = 'heartbeat';

        if (! (bool) config('monitoring.heartbeat.enabled', true)) {
            $this->skip($check);

            return;
        }

        $maxAgeMinutes = max(1, (int) config('monitoring.heartbeat.max_age_minutes', 5));
        $lastRunAt = SchedulerHeartbeat::scheduleLastRunAt();

        if ($lastRunAt === null) {
            $this->recordAlert($check, MonitoringAlert::SEVERITY_WARNING, 'No scheduler heartbeat has been recorded.', [
                'max_age_minutes' => $maxAgeMinutes,
            ]);

            return;
        }

        $ageSeconds = max(0, now()->timestamp - $lastRunAt->timestamp);
        $ageMinutes = round($ageSeconds / 60, 1);
        $context = [
            'age_minutes' => $ageMinutes,
            'max_age_minutes' => $maxAgeMinutes,
            'last_run_at' => $lastRunAt->toIso8601String(),
        ];

        if ($ageSeconds > $maxAgeMinutes * 60) {
            $this->recordAlert(
                $check,
                MonitoringAlert::SEVERITY_WARNING,
                sprintf(
                    'Scheduler heartbeat is %.1f minute(s) old (max %d minute(s)).',
                    $ageMinutes,
                    $maxAgeMinutes,
                ),
                $context,
            );

            return;
        }

        $this->healthy(
            $check,
            sprintf('Scheduler heartbeat is %.1f minute(s) old (max %d minute(s)).', $ageMinutes, $maxAgeMinutes),
        );
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function recordAlert(string $check, string $severity, string $message, array $context = []): void
    {
        MonitoringAlert::record($check, $severity, $message, $context);
        $this->alerts[] = $check;

        $logContext = ['check' => $check, 'severity' => $severity] + $context;

        if ($severity === MonitoringAlert::SEVERITY_CRITICAL) {
            Log::critical("ops:check {$check}: {$message}", $logContext);
            $this->error("  [critical] {$check}: {$message}");

            return;
        }

        Log::warning("ops:check {$check}: {$message}", $logContext);
        $this->warn("  [warning] {$check}: {$message}");
    }

    private function healthy(string $check, string $message): void
    {
        $resolved = MonitoringAlert::resolve($check);

        if ($resolved !== null) {
            Log::info("ops:check {$check}: recovered", [
                'check' => $check,
                'previous_severity' => $resolved->severity,
            ]);
        }

        $this->line("  [ok] {$check}: {$message}");
    }

    private function skip(string $check): void
    {
        $resolved = MonitoringAlert::resolve($check);

        if ($resolved !== null) {
            Log::info("ops:check {$check}: recovered", [
                'check' => $check,
                'previous_severity' => $resolved->severity,
                'disabled' => true,
            ]);
        }

        $this->line("  [disabled] {$check}");
    }
}
