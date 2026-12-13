<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Issue #2232: `notifications.id` is a random UUID and `created_at` is written
 * with second precision, so a timestamp-only `since` cursor cannot advance
 * through a burst of more than `per_page` notifications created in one second.
 * This column gives the notification API a real monotonic ordering component.
 *
 * The backfill is explicit and ordered by `(created_at, id)` rather than left
 * to the physical scan order of a new identity column: the first `next_cursor`
 * a client stores must not sit above older rows that were backfilled after it.
 * Existing rows therefore get their row_number in the same order the legacy
 * `since` path returns them (same-second ties still break on the random UUID,
 * which is why the controller switches the tie-break to `seq` once available).
 *
 * A plain sequence (rather than an identity column) is deliberate: the values
 * have to be assigned only after the ordered backfill, otherwise the backfill
 * and the sequence could hand out overlapping ranges. `OWNED BY` ties the
 * sequence lifetime to the column so `down()` does not leave it behind.
 *
 * Concurrency contract (#2237): the nullable-column window, the backfill and
 * the switch to `NOT NULL` + `DEFAULT nextval(...)` run in ONE transaction,
 * and that transaction takes `ACCESS EXCLUSIVE` on the table before the first
 * schema change. A concurrent INSERT therefore either commits before the lock
 * (and is included in the backfill) or waits until the transaction commits
 * (and then gets its seq from the now-installed default). No row can be
 * inserted into the gap between the backfill and `SET DEFAULT`, so `SET NOT
 * NULL` cannot fail on a stray NULL and the table is never left half-migrated:
 * PostgreSQL DDL is transactional, so a failure rolls the whole block back.
 *
 * The lock blocks reads for the (short) duration of the backfill and index
 * build. That is acceptable because the table is retention-bounded by
 * `CleanNotificationsJob` (7 days) and small. If a deployment's table is large
 * enough that this needs a maintenance window, build the index CONCURRENTLY in
 * a separate, transactionless step first — do not widen this migration's scope.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            // ALTER TABLE ... ADD COLUMN needs ACCESS EXCLUSIVE anyway; taking
            // it explicitly up front makes the intent unmistakable and covers
            // every statement below with the same write barrier.
            DB::statement('LOCK TABLE notifications IN ACCESS EXCLUSIVE MODE');

            DB::statement('ALTER TABLE notifications ADD COLUMN seq BIGINT');

            DB::statement(<<<'SQL'
                UPDATE notifications AS n
                SET seq = ordered.rn
                FROM (
                    SELECT id, row_number() OVER (ORDER BY created_at, id) AS rn
                    FROM notifications
                ) AS ordered
                WHERE n.id = ordered.id
            SQL);

            DB::statement('CREATE SEQUENCE notifications_seq_seq');

            // `setval(..., false)` makes the next nextval() return exactly this
            // value: max(seq) + 1, or 1 on an empty table.
            DB::statement(<<<'SQL'
                SELECT setval(
                    'notifications_seq_seq',
                    COALESCE((SELECT MAX(seq) FROM notifications), 0) + 1,
                    false
                )
            SQL);

            DB::statement('ALTER SEQUENCE notifications_seq_seq OWNED BY notifications.seq');
            DB::statement("ALTER TABLE notifications ALTER COLUMN seq SET DEFAULT nextval('notifications_seq_seq')");
            DB::statement('ALTER TABLE notifications ALTER COLUMN seq SET NOT NULL');

            // The row_number backfill is dense and the sequence continues
            // above it, so every seq is unique. Pin that invariant in the
            // schema so a future writer cannot silently reuse a cursor value.
            DB::statement('CREATE UNIQUE INDEX notifications_seq_unique ON notifications (seq)');

            // Serves both the cursor predicate (`seq > ?`) and the per-user scan.
            DB::statement('CREATE INDEX notifications_user_id_seq_index ON notifications (user_id, seq)');
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            DB::statement('DROP INDEX IF EXISTS notifications_seq_unique');
            DB::statement('DROP INDEX IF EXISTS notifications_user_id_seq_index');
            DB::statement('ALTER TABLE notifications DROP COLUMN IF EXISTS seq');
            // Dropping an owned column drops its sequence too; keep the explicit
            // statement so a partially applied `up()` still rolls back cleanly.
            DB::statement('DROP SEQUENCE IF EXISTS notifications_seq_seq');
        });
    }
};
