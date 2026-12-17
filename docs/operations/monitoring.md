# Readiness, Alerting and Sentry Operations

Issue #2276 closes the operational monitoring gap from the #2268 audit:
`/up` remains a boot check, a real `/ready` probe checks the runtime
dependencies, alert thresholds live in `config/monitoring.php`, and Sentry is
documented for production activation without turning it on by default. Issue
#2333 adds the in-repo scheduled runner (`ops:check`) and scheduler heartbeat
that consume those thresholds.

## Readiness and liveness

| Endpoint | Purpose | Healthy response | Depends on DB/Redis/queue? |
|---|---|---|---|
| `/up` | Liveness / boot check | `200`, `{"status":"up"}` with `Accept: application/json` | No |
| `/ready` | Readiness probe | `200`, `{"status":"ok","checks":{...}}` | Yes |

`GET /ready` is registered outside the `web` middleware group (no session or
cookie work before the Redis check) and checks:

- `database` — `SELECT 1` on the default database connection;
- `redis` — `PING` on the default Redis connection;
- `queue` — size of the default queue connection (in production this is Redis).

A failing check answers **503** with generic booleans only:

```json
{"status":"unavailable","checks":{"database":true,"redis":false,"queue":true}}
```

The response never includes exception messages, SQLSTATEs, hostnames,
credentials, DSNs, paths or stack traces — even when `APP_DEBUG=true`. Keep the
probe public (or restrict it at the reverse proxy) and use it from the load
balancer or an uptime checker:

```bash
curl -fsS http://127.0.0.1/ready
curl -fsS -H 'Accept: application/json' http://127.0.0.1/up
```

Liveness must stay a shallow boot check: if the database is down, `/ready`
returns 503 while `/up` still returns 200 so the process is not restarted
pointlessly. During `artisan down` the maintenance middleware answers `/ready`
with 503; `/up` remains reachable.

## Alert configuration

`config/monitoring.php` is the single source of truth for the thresholds the
in-repo `ops:check` command evaluates (and an external monitoring stack can
read). All keys are env-overridable; defaults are conservative and contain no
secrets.

| Alert | Config keys / env | Default | Meaning |
|---|---|---|---|
| Failed queue jobs | `monitoring.failed_jobs.threshold`, `MONITORING_FAILED_JOBS_THRESHOLD` | `1` | Alert when failed jobs in the window reach this count |
| Failed-job window | `monitoring.failed_jobs.window_minutes`, `MONITORING_FAILED_JOBS_WINDOW_MINUTES` | `15` | Look-back window in minutes |
| Disk warning | `monitoring.disk.warn_percent`, `MONITORING_DISK_WARN_PERCENT` | `85` | Warning at this used percentage |
| Disk critical | `monitoring.disk.critical_percent`, `MONITORING_DISK_CRITICAL_PERCENT` | `95` | Critical at this used percentage |
| Disk path | `monitoring.disk.path`, `MONITORING_DISK_PATH` | `storage_path()` | Filesystem/volume to watch |
| Certificate | `monitoring.certificate.enabled`, `MONITORING_CERT_ENABLED` | `false` | Enable after configuring the TLS host/port |
| Certificate host/port | `MONITORING_CERT_HOST`, `MONITORING_CERT_PORT` | empty / `443` | Hostname served by the certificate |
| Certificate warning | `monitoring.certificate.warn_days`, `MONITORING_CERT_WARN_DAYS` | `21` | Warn when fewer days remain |
| Certificate critical | `monitoring.certificate.critical_days`, `MONITORING_CERT_CRITICAL_DAYS` | `7` | Critical when fewer days remain |
| Backup check | `monitoring.backup.enabled`, `MONITORING_BACKUP_ENABLED` | `true` | Enable the last-successful-backup check |
| Backup max age | `monitoring.backup.max_age_hours`, `MONITORING_BACKUP_MAX_AGE_HOURS` | `26` | Alert when the newest successful `backup_runs` row is this old (or missing) |
| Heartbeat check | `monitoring.heartbeat.enabled`, `MONITORING_HEARTBEAT_ENABLED` | `true` | Enable the scheduler heartbeat check |
| Heartbeat max age | `monitoring.heartbeat.max_age_minutes`, `MONITORING_HEARTBEAT_MAX_AGE_MINUTES` | `5` | Alert when `scheduler_heartbeats.last_run_at` is older |

Set the matching variables in `.env`, then rebuild the cached config
(`php artisan config:clear && php artisan optimize`). Never put outbound
notification secrets in `config/monitoring.php`; delivery is log + database
record only.

## Scheduled check and heartbeat (#2333)

`bootstrap/app.php` schedules the in-repo runner:

| Command | Cadence | What it does |
|---|---|---|
| `ops:heartbeat` | every minute (`withoutOverlapping(5)`) | Upserts the single `scheduler_heartbeats` row `name = 'schedule'` with `last_run_at = now()` |
| `ops:check` | every five minutes (`withoutOverlapping(10)`) | Evaluates every enabled threshold and the heartbeat age; exits `1` while any alert is active, `0` when healthy |

What `ops:check` evaluates:

- **failed jobs** — counts `failed_jobs.failed_at` inside `window_minutes`,
  warning when the count reaches `threshold`. Payloads and exception traces are
  never read or logged.
- **disk** — used percentage of `disk.path`: warning at `warn_percent`,
  critical at `critical_percent`; an unreadable path warns.
- **certificate** — only when enabled and a host is configured; connects to
  `host:port` with TLS verification, critical below `critical_days`, warning
  below `warn_days`, and warns on probe failure. Disabled by default, so offline
  deployments make no outbound probe.
- **backup** — newest `backup_runs` row with `status = 'success'`; alerts when
  missing or older than `max_age_hours`.
- **heartbeat** — `scheduler_heartbeats` row `schedule`; alerts when missing or
  older than `max_age_minutes`.

### Alert delivery and records

Alert delivery stays inside existing channels only:

- **Log** — `Log::warning` / `Log::critical` per alert (`Log::info` on
  recovery), written to the standard Laravel log stack.
- **Record** — one row per check in `monitoring_alerts` (`check`, `severity`,
  `message`, `context`, `first_seen_at`, `last_seen_at`, `resolved_at`).
  `ops:check` upserts the active row while a threshold is breached and stamps
  `resolved_at` once the check is healthy again. Context contains only
  counts, thresholds, ages and configured endpoints — never payloads or PII.

No bell, email, pager or Sentry event is sent by the command; choosing an
on-call destination is an owner decision. Route the log lines through your log
shipper or alert on the tables:

```sql
-- active alerts
SELECT check, severity, message, first_seen_at, last_seen_at
FROM monitoring_alerts
WHERE resolved_at IS NULL
ORDER BY CASE severity WHEN 'critical' THEN 0 ELSE 1 END, check;

-- scheduler heartbeat (stale past MONITORING_HEARTBEAT_MAX_AGE_MINUTES)
SELECT name, last_run_at FROM scheduler_heartbeats WHERE name = 'schedule';
```

Run the checks manually at any time (output and exit code are safe to inspect):

```bash
php artisan ops:heartbeat
php artisan ops:check
```

## Cron / systemd timer (do not discard output)

The install guide's scheduler cron pipes `schedule:run` to `logger` instead of
`/dev/null`, so `ops:check`'s alert lines reach syslog/journald. If the host
has no syslog, redirect to a rotated file instead.

For a systemd timer, create
`/etc/systemd/system/h-dashboard-schedule.service`:

```ini
[Unit]
Description=h-dashboard Laravel scheduler
After=network.target postgresql.service redis.service

[Service]
Type=oneshot
User=dashboard
WorkingDirectory=/home/dashboard/h-dashboard
ExecStart=/usr/bin/php artisan schedule:run
```

and `/etc/systemd/system/h-dashboard-schedule.timer`:

```ini
[Unit]
Description=Run h-dashboard scheduler every minute

[Timer]
OnCalendar=*-*-* *:*:00
AccuracySec=1s
Persistent=false

[Install]
WantedBy=timers.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now h-dashboard-schedule.timer
journalctl -u h-dashboard-schedule.service -f   # output goes to journald
```

If the scheduler itself dies, its scheduled `ops:check` dies with it. Add an
independent monitor: alert externally when `scheduler_heartbeats.last_run_at`
is older than the heartbeat threshold, or run `php artisan ops:check` from a
separate cron/timer (output to `logger` or a rotated file, never `/dev/null`).

### Failed jobs

```sql
SELECT count(*) FROM failed_jobs
WHERE failed_at >= now() - interval '15 minutes';
```

Compare the count with `MONITORING_FAILED_JOBS_THRESHOLD` (1 by default);
`ops:check` performs this query and records/logs the alert. Inspect a sample
with `php artisan queue:failed --json` (do not paste payloads or exception
traces into a ticket — they can contain personal data).

### Disk

```bash
df -Pk "$MONITORING_DISK_PATH" | awk 'NR==2 {gsub("%","",$5); print $5}'
```

Alert at `MONITORING_DISK_WARN_PERCENT` (85) and page at
`MONITORING_DISK_CRITICAL_PERCENT` (95). `storage/logs/laravel.log` and the
local backup archives under `storage/app/private/backup/` share this volume.
`ops:check` reads the same percentages via PHP's disk free/total functions.

### Certificate expiry

Enable the check with `MONITORING_CERT_ENABLED=true` and set
`MONITORING_CERT_HOST` (plus `MONITORING_CERT_PORT` if not 443). `ops:check`
then probes the certificate and compares its remaining days with
`MONITORING_CERT_WARN_DAYS` (21) and `MONITORING_CERT_CRITICAL_DAYS` (7). To
reproduce the probe manually:

```bash
openssl s_client -connect "$MONITORING_CERT_HOST:$MONITORING_CERT_PORT" \
  -servername "$MONITORING_CERT_HOST" </dev/null 2>/dev/null \
  | openssl x509 -noout -checkend $((MONITORING_CERT_WARN_DAYS * 86400))
```

A non-zero exit means the certificate expires within the warning window; repeat
with `MONITORING_CERT_CRITICAL_DAYS` for the critical alert.

## Sentry activation

Sentry is installed but **disabled by default**: `SENTRY_LARAVEL_DSN` is empty
in the shipped templates and `config/sentry.php` keeps `send_default_pii` false.
With an empty DSN no external request is made (offline deployments stay
offline).

To enable it in production:

1. Create a Sentry project and put its DSN in `.env` (never commit it; keep
   `.env` mode `600`):

   ```ini
   SENTRY_LARAVEL_DSN=https://<key>@<host>/<project>
   SENTRY_TRACES_SAMPLE_RATE=0.2
   SENTRY_PROFILES_SAMPLE_RATE=0.1
   ```

2. Keep `send_default_pii` **false** in `config/sentry.php`; the app sends
   exception context, not patient/person PII.
3. Rebuild cached config and send a test event:

   ```bash
   php artisan config:clear && php artisan optimize
   php artisan sentry:test
   ```

`Integration::handles()` in `bootstrap/app.php` captures unhandled exceptions,
and explicit `report($e)` calls (for example backup bookkeeping failures) reach
Sentry once the DSN is set. Disable by clearing `SENTRY_LARAVEL_DSN` and
rebuilding the config.
