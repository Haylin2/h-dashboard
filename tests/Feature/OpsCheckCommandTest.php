<?php

use App\Console\Commands\OpsCheck;
use App\Console\Commands\OpsHeartbeat;
use App\Models\BackupRun;
use App\Models\MonitoringAlert;
use App\Models\SchedulerHeartbeat;
use App\Support\Ops\CertificateProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2333 — config/monitoring.php thresholds had no in-repo consumer and
 * the scheduler had no heartbeat. `ops:check` evaluates the thresholds, records
 * active alerts in `monitoring_alerts`, logs them through Laravel's logger and
 * exits non-zero while any alert is active; `ops:heartbeat` writes the
 * last-run row the scheduler check reads.
 */
covers([OpsCheck::class, OpsHeartbeat::class, MonitoringAlert::class, SchedulerHeartbeat::class, CertificateProbe::class]);

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
    config()->set([
        'monitoring.failed_jobs.enabled' => true,
        'monitoring.failed_jobs.threshold' => 1,
        'monitoring.failed_jobs.window_minutes' => 15,
        'monitoring.disk.enabled' => true,
        'monitoring.disk.path' => storage_path(),
        // The real test volume is below 100%: 101/102 keeps the baseline
        // healthy without mocking the filesystem functions.
        'monitoring.disk.warn_percent' => 101,
        'monitoring.disk.critical_percent' => 102,
        'monitoring.certificate.enabled' => false,
        'monitoring.certificate.host' => '',
        'monitoring.certificate.port' => 443,
        'monitoring.certificate.warn_days' => 21,
        'monitoring.certificate.critical_days' => 7,
        'monitoring.backup.enabled' => true,
        'monitoring.backup.max_age_hours' => 26,
        'monitoring.heartbeat.enabled' => true,
        'monitoring.heartbeat.max_age_minutes' => 5,
    ]);
});

function seedHealthyOpsState(): void
{
    Artisan::call('ops:heartbeat');

    BackupRun::create([
        'status' => BackupRun::STATUS_SUCCESS,
        'archive' => 'backup-full-test.zip',
    ]);
}

function insertFailedJob(Carbon $failedAt): void
{
    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(),
        'connection' => 'redis',
        'queue' => 'default',
        'payload' => '{}',
        'exception' => 'RuntimeException: seeded test failure',
        'failed_at' => $failedAt,
    ]);
}

test('healthy state exits zero and creates no alert', function () {
    seedHealthyOpsState();

    $this->artisan('ops:check')
        ->expectsOutputToContain('[disabled] certificate')
        ->expectsOutputToContain('all configured checks healthy')
        ->assertExitCode(0);

    expect(MonitoringAlert::query()->count())->toBe(0);
    expect(SchedulerHeartbeat::query()->where('name', SchedulerHeartbeat::NAME_SCHEDULE)->exists())->toBeTrue();
});

test('ops heartbeat records and refreshes the single scheduler row', function () {
    $this->travelTo(Carbon::parse('2026-12-17 10:00:00'));

    $this->artisan('ops:heartbeat')->assertExitCode(0);

    $heartbeat = SchedulerHeartbeat::query()->where('name', SchedulerHeartbeat::NAME_SCHEDULE)->first();

    expect($heartbeat)->not->toBeNull();
    expect($heartbeat->last_run_at->timestamp)->toBe(now()->timestamp);

    $this->travel(2)->minutes();

    $this->artisan('ops:heartbeat')->assertExitCode(0);

    expect(SchedulerHeartbeat::query()->where('name', SchedulerHeartbeat::NAME_SCHEDULE)->count())->toBe(1);
    expect($heartbeat->fresh()->last_run_at->timestamp)->toBe(now()->timestamp);
});

test('missing heartbeat is alerted and logged', function () {
    BackupRun::create([
        'status' => BackupRun::STATUS_SUCCESS,
        'archive' => 'backup-full-test.zip',
    ]);

    Log::spy();

    $this->artisan('ops:check')
        ->expectsOutputToContain('heartbeat')
        ->assertExitCode(1);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => str_contains($message, 'heartbeat'))
        ->once();

    $alert = MonitoringAlert::query()->where('check', 'heartbeat')->first();

    expect($alert)->not->toBeNull();
    expect($alert->severity)->toBe(MonitoringAlert::SEVERITY_WARNING);
    expect($alert->resolved_at)->toBeNull();
});

test('stale heartbeat is alerted after the configured age', function () {
    seedHealthyOpsState();
    $this->travel(10)->minutes();

    $this->artisan('ops:check')->assertExitCode(1);

    $alert = MonitoringAlert::query()->where('check', 'heartbeat')->first();

    expect($alert)->not->toBeNull();
    expect($alert->severity)->toBe(MonitoringAlert::SEVERITY_WARNING);
    expect($alert->context['age_minutes'])->toBeGreaterThanOrEqual(10);
    expect($alert->context['max_age_minutes'])->toBe(5);
});

test('failed jobs inside the window alert while older failures do not', function () {
    seedHealthyOpsState();

    insertFailedJob(now()->subMinutes(5));

    $this->artisan('ops:check')
        ->expectsOutputToContain('failed_jobs')
        ->assertExitCode(1);

    $alert = MonitoringAlert::query()->where('check', 'failed_jobs')->first();

    expect($alert)->not->toBeNull();
    expect($alert->context['count'])->toBe(1);
    expect($alert->context['window_minutes'])->toBe(15);

    DB::table('failed_jobs')->delete();
    insertFailedJob(now()->subMinutes(30));

    $this->artisan('ops:check')->assertExitCode(0);
    expect($alert->fresh()->resolved_at)->not->toBeNull();
});

test('failed jobs respect the configured threshold', function () {
    seedHealthyOpsState();
    insertFailedJob(now()->subMinutes(1));
    insertFailedJob(now()->subMinutes(2));

    config()->set('monitoring.failed_jobs.threshold', 3);

    $this->artisan('ops:check')->assertExitCode(0);
    expect(MonitoringAlert::query()->where('check', 'failed_jobs')->exists())->toBeFalse();

    config()->set('monitoring.failed_jobs.threshold', 2);

    $this->artisan('ops:check')->assertExitCode(1);

    $alert = MonitoringAlert::query()->where('check', 'failed_jobs')->first();

    expect($alert)->not->toBeNull();
    expect($alert->context['count'])->toBe(2);
    expect($alert->context['threshold'])->toBe(2);
});

test('disk usage records warning then critical for faked thresholds', function () {
    seedHealthyOpsState();

    config()->set('monitoring.disk.warn_percent', 0);
    config()->set('monitoring.disk.critical_percent', 102);

    $this->artisan('ops:check')->assertExitCode(1);

    $alert = MonitoringAlert::query()->where('check', 'disk')->first();

    expect($alert)->not->toBeNull();
    expect($alert->severity)->toBe(MonitoringAlert::SEVERITY_WARNING);

    config()->set('monitoring.disk.critical_percent', 0);
    Log::spy();

    $this->artisan('ops:check')->assertExitCode(1);

    $alert->refresh();

    expect($alert->severity)->toBe(MonitoringAlert::SEVERITY_CRITICAL);
    Log::shouldHaveReceived('critical')
        ->withArgs(fn (string $message): bool => str_contains($message, 'disk'))
        ->once();
});

test('an unreadable disk path is alerted instead of crashing', function () {
    seedHealthyOpsState();
    config()->set('monitoring.disk.path', storage_path('missing-ops-check-path'));

    $this->artisan('ops:check')
        ->expectsOutputToContain('disk')
        ->assertExitCode(1);

    $alert = MonitoringAlert::query()->where('check', 'disk')->first();

    expect($alert)->not->toBeNull();
    expect($alert->severity)->toBe(MonitoringAlert::SEVERITY_WARNING);
    expect($alert->message)->toContain('could not be read');
});

test('certificate check is disabled by default and warns when enabled without a host', function () {
    seedHealthyOpsState();

    $this->artisan('ops:check')
        ->expectsOutputToContain('[disabled] certificate')
        ->assertExitCode(0);

    config()->set('monitoring.certificate.enabled', true);
    config()->set('monitoring.certificate.host', '');

    $this->artisan('ops:check')
        ->expectsOutputToContain('MONITORING_CERT_HOST')
        ->assertExitCode(1);

    $alert = MonitoringAlert::query()->where('check', 'certificate')->first();

    expect($alert)->not->toBeNull();
    expect($alert->severity)->toBe(MonitoringAlert::SEVERITY_WARNING);
});

test('certificate warning and critical follow the configured day thresholds', function () {
    seedHealthyOpsState();
    config()->set('monitoring.certificate.enabled', true);
    config()->set('monitoring.certificate.host', 'tls.internal');
    config()->set('monitoring.certificate.port', 8443);

    $probe = new class extends CertificateProbe
    {
        public float $days = 10.0;

        public function daysRemaining(string $host, int $port): float
        {
            return $this->days;
        }
    };
    $this->app->instance(CertificateProbe::class, $probe);

    $this->artisan('ops:check')->assertExitCode(1);

    $alert = MonitoringAlert::query()->where('check', 'certificate')->first();

    expect($alert)->not->toBeNull();
    expect($alert->severity)->toBe(MonitoringAlert::SEVERITY_WARNING);
    expect($alert->context['days_remaining'])->toBe(10);

    $probe->days = 3.0;

    $this->artisan('ops:check')->assertExitCode(1);

    $alert->refresh();

    expect($alert->severity)->toBe(MonitoringAlert::SEVERITY_CRITICAL);
    expect($alert->context['days_remaining'])->toBe(3);

    $probe->days = 30.0;

    $this->artisan('ops:check')->assertExitCode(0);
    expect($alert->fresh()->resolved_at)->not->toBeNull();
});

test('certificate probe failures are alerted', function () {
    seedHealthyOpsState();
    config()->set('monitoring.certificate.enabled', true);
    config()->set('monitoring.certificate.host', 'tls.internal');

    $this->app->instance(CertificateProbe::class, new class extends CertificateProbe
    {
        public function daysRemaining(string $host, int $port): float
        {
            throw new RuntimeException('connection refused');
        }
    });

    $this->artisan('ops:check')->assertExitCode(1);

    $alert = MonitoringAlert::query()->where('check', 'certificate')->first();

    expect($alert)->not->toBeNull();
    expect($alert->severity)->toBe(MonitoringAlert::SEVERITY_WARNING);
    expect($alert->message)->toContain('probe failed');
    expect($alert->context['error'])->toContain('connection refused');
});

test('a stale backup is alerted and recovers when the max age is raised', function () {
    Artisan::call('ops:heartbeat');

    $backup = BackupRun::create([
        'status' => BackupRun::STATUS_SUCCESS,
        'archive' => 'backup-full-old.zip',
    ]);
    $backup->forceFill(['created_at' => now()->subHours(30)])->save();

    $this->artisan('ops:check')->assertExitCode(1);

    $alert = MonitoringAlert::query()->where('check', 'backup')->first();

    expect($alert)->not->toBeNull();
    expect($alert->severity)->toBe(MonitoringAlert::SEVERITY_WARNING);
    expect($alert->context['age_hours'])->toBeGreaterThanOrEqual(30);
    expect($alert->context['max_age_hours'])->toBe(26);

    config()->set('monitoring.backup.max_age_hours', 40);

    $this->artisan('ops:check')->assertExitCode(0);
    expect($alert->fresh()->resolved_at)->not->toBeNull();
});

test('a missing successful backup is alerted even when only failures exist', function () {
    Artisan::call('ops:heartbeat');
    BackupRun::create([
        'status' => BackupRun::STATUS_FAILURE,
        'message' => 'export failed',
    ]);

    $this->artisan('ops:check')->assertExitCode(1);

    $alert = MonitoringAlert::query()->where('check', 'backup')->first();

    expect($alert)->not->toBeNull();
    expect($alert->message)->toContain('No successful backup');
});

test('disabled checks are skipped without alerting', function () {
    config()->set('monitoring.failed_jobs.enabled', false);
    config()->set('monitoring.disk.enabled', false);
    config()->set('monitoring.backup.enabled', false);
    config()->set('monitoring.heartbeat.enabled', false);
    config()->set('monitoring.certificate.enabled', false);

    $this->artisan('ops:check')
        ->expectsOutputToContain('[disabled] failed_jobs')
        ->expectsOutputToContain('[disabled] disk')
        ->expectsOutputToContain('[disabled] backup')
        ->expectsOutputToContain('[disabled] heartbeat')
        ->expectsOutputToContain('[disabled] certificate')
        ->assertExitCode(0);

    expect(MonitoringAlert::query()->count())->toBe(0);
});

test('a repeated alert keeps one row and resolves when the check recovers', function () {
    seedHealthyOpsState();
    config()->set('monitoring.heartbeat.max_age_minutes', 60);
    insertFailedJob(now()->subMinutes(2));

    $this->artisan('ops:check')->assertExitCode(1);

    $alert = MonitoringAlert::query()->where('check', 'failed_jobs')->first();
    $firstSeen = $alert->first_seen_at;

    $this->travel(4)->minutes();

    $this->artisan('ops:check')->assertExitCode(1);

    expect(MonitoringAlert::query()->where('check', 'failed_jobs')->count())->toBe(1);
    expect($alert->fresh()->first_seen_at->timestamp)->toBe($firstSeen->timestamp);
    expect($alert->fresh()->last_seen_at->timestamp)->toBeGreaterThan($firstSeen->timestamp);

    DB::table('failed_jobs')->delete();
    Log::spy();

    $this->artisan('ops:check')->assertExitCode(0);

    expect($alert->fresh()->resolved_at)->not->toBeNull();
    Log::shouldHaveReceived('info')
        ->withArgs(fn (string $message): bool => str_contains($message, 'recovered'))
        ->once();
});
