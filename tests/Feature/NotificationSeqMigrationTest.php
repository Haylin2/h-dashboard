<?php

namespace Tests\Feature;

use App\Models\Notification;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2232 / PR #2237 — the notification cursor `seq` column.
 *
 * The migration is the risky half of the change: it has to add a nullable
 * column, backfill it, then flip it to NOT NULL + default while the application
 * may still be writing notifications. This test pins the three properties the
 * PR review asked for:
 *
 *   - the backfill is deterministic and complete (no NULL seq survives);
 *   - the sequence continues strictly above the backfilled range and the
 *     schema pins NOT NULL + uniqueness;
 *   - `up()` runs inside a transaction that holds ACCESS EXCLUSIVE, so a
 *     concurrent writer cannot slip into the nullable window.
 */
class NotificationSeqMigrationTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    private const MIGRATION = '2026_12_13_000001_add_seq_to_notifications_table.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedLookupTables();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/'.self::MIGRATION);
    }

    /** Re-create the pre-#2232 world: no seq column, sequence or index. */
    private function dropSeq(): void
    {
        DB::statement('DROP INDEX IF EXISTS notifications_seq_unique');
        DB::statement('DROP INDEX IF EXISTS notifications_user_id_seq_index');
        DB::statement('ALTER TABLE notifications DROP COLUMN IF EXISTS seq');
        DB::statement('DROP SEQUENCE IF EXISTS notifications_seq_seq');
    }

    /**
     * A second connection to the same PostgreSQL database. RefreshDatabase
     * keeps the test on one connection inside a transaction, so a lock probe
     * from "another writer" needs its own session.
     */
    private function secondConnection(): Connection
    {
        config(['database.connections.pgsql_second' => config('database.connections.pgsql')]);
        DB::purge('pgsql_second');

        return DB::connection('pgsql_second');
    }

    /**
     * @param  array<int, array{id: string, created_at: string}>  $rows
     */
    private function insertNotifications(int $userId, array $rows): void
    {
        foreach ($rows as $row) {
            DB::table('notifications')->insert([
                'id' => $row['id'],
                'user_id' => $userId,
                'type' => 'test',
                'title' => 'n',
                'is_read' => false,
                'created_at' => $row['created_at'],
                'updated_at' => $row['created_at'],
            ]);
        }
    }

    public function test_up_backfills_every_existing_row_in_created_at_then_id_order(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $this->dropSeq();

        // Insertion order deliberately disagrees with created_at, and two rows
        // share a second, so a scan-order or created_at-only backfill would be
        // caught here.
        $this->insertNotifications($user->id, [
            ['id' => '00000000-0000-0000-0000-000000000003', 'created_at' => '2026-01-01 10:00:00'],
            ['id' => '00000000-0000-0000-0000-000000000001', 'created_at' => '2026-01-01 09:00:00'],
            ['id' => '00000000-0000-0000-0000-000000000002', 'created_at' => '2026-01-01 10:00:00'],
        ]);

        $this->migration()->up();

        $rows = DB::table('notifications')->orderBy('seq')->get(['id', 'seq']);

        $this->assertSame(
            [
                '00000000-0000-0000-0000-000000000001',
                '00000000-0000-0000-0000-000000000002',
                '00000000-0000-0000-0000-000000000003',
            ],
            $rows->pluck('id')->all(),
            'Backfill must follow (created_at, id), not physical scan order.',
        );
        $this->assertSame([1, 2, 3], $rows->pluck('seq')->map(fn ($seq): int => (int) $seq)->all());
        $this->assertSame(0, DB::table('notifications')->whereNull('seq')->count(), 'No row may keep a NULL seq.');
    }

    public function test_the_sequence_continues_strictly_above_the_backfilled_range(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $this->dropSeq();
        $this->insertNotifications($user->id, [
            ['id' => '00000000-0000-0000-0000-000000000001', 'created_at' => '2026-01-01 09:00:00'],
            ['id' => '00000000-0000-0000-0000-000000000002', 'created_at' => '2026-01-01 09:01:00'],
        ]);

        $this->migration()->up();

        $this->assertSame(2, (int) DB::table('notifications')->max('seq'));

        // Insert without naming seq: the installed DEFAULT must take over
        // where the backfill stopped, not collide with the row_number range.
        $first = Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'after one',
            'is_read' => false,
        ]);
        $second = Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'after two',
            'is_read' => false,
        ]);

        // The DB default assigns seq server-side; reload to read it back.
        $first->refresh();
        $second->refresh();

        $this->assertSame(3, (int) $first->seq);
        $this->assertSame(4, (int) $second->seq);
        $this->assertSame(
            DB::table('notifications')->count(),
            (int) DB::table('notifications')->distinct()->count('seq'),
            'Every seq value must be unique.',
        );
    }

    public function test_up_pins_not_null_default_and_uniqueness_in_the_catalog(): void
    {
        // RefreshDatabase already ran the migration during bootstrap; read the
        // committed catalog rather than re-running into the test transaction.
        $column = DB::selectOne(<<<'SQL'
            SELECT is_nullable, column_default
            FROM information_schema.columns
            WHERE table_name = 'notifications' AND column_name = 'seq'
        SQL);

        $this->assertNotNull($column);
        $this->assertSame('NO', $column->is_nullable);
        $this->assertStringContainsString('nextval', (string) $column->column_default);

        $index = DB::selectOne(<<<'SQL'
            SELECT indexdef
            FROM pg_indexes
            WHERE tablename = 'notifications' AND indexname = 'notifications_seq_unique'
        SQL);
        $this->assertNotNull($index, 'seq must carry a unique index.');
        $this->assertStringContainsString('UNIQUE', $index->indexdef);
    }

    public function test_an_explicit_null_seq_is_rejected(): void
    {
        // Run the violating write on the second connection so the failed
        // statement aborts *that* session, not the test's transaction.
        $other = $this->secondConnection();

        try {
            $other->table('notifications')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => 1,
                'type' => 'test',
                'title' => 'null seq',
                'is_read' => false,
                'seq' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('A NULL seq must be rejected by the NOT NULL constraint.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('seq', $e->getMessage());
            $this->assertStringContainsString('null', strtolower($e->getMessage()));
        } finally {
            $other->disconnect();
        }
    }

    public function test_up_holds_an_access_exclusive_lock_against_concurrent_writers(): void
    {
        $this->dropSeq();

        // Runs inside the RefreshDatabase transaction, so the ACCESS EXCLUSIVE
        // lock taken by up() is still held when the probe below executes.
        $this->migration()->up();

        $other = $this->secondConnection();
        $other->statement("SET lock_timeout = '750ms'");

        try {
            // INSERT/UPDATE/DELETE acquire ROW EXCLUSIVE, which conflicts with
            // the migration's ACCESS EXCLUSIVE lock.
            $other->statement('LOCK TABLE notifications IN ROW EXCLUSIVE MODE');
            $this->fail('up() must hold ACCESS EXCLUSIVE on notifications until its transaction ends.');
        } catch (QueryException $e) {
            $this->assertStringContainsString(
                'lock',
                strtolower($e->getMessage()),
                'A concurrent writer must time out on the migration lock, not proceed.',
            );
        } finally {
            $other->disconnect();
        }
    }

    public function test_down_removes_seq_and_up_can_run_again(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $this->migration()->down();

        $this->assertFalse(Schema::hasColumn('notifications', 'seq'));
        $this->assertNull(
            DB::selectOne("SELECT to_regclass('notifications_seq_seq') AS seq")->seq,
            'down() must drop the backing sequence.',
        );
        $this->assertNull(
            DB::selectOne("SELECT to_regclass('notifications_user_id_seq_index') AS idx")->idx,
            'down() must drop the query index.',
        );

        $this->migration()->up();

        $this->assertTrue(Schema::hasColumn('notifications', 'seq'));

        $notification = Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'roundtrip',
            'is_read' => false,
        ]);
        $notification->refresh();

        $this->assertSame(1, (int) $notification->seq);
    }
}
