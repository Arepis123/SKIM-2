<?php

namespace Tests\Feature;

use App\Models\Contractor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RetiredApprovalColumnsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_old_columns_and_tables_go_with_a_copy_kept_and_come_back_as_they_were(): void
    {
        // A database of its own: SQLite makes a table anew to drop a column, which it can't inside a test's transaction
        config(['database.connections.scratch' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]]);
        foreach (DB::table('sqlite_master')->whereNotNull('sql')->where('name', 'not like', 'sqlite_%')->orderByRaw("type = 'index'")->pluck('sql') as $sql) {
            DB::connection('scratch')->statement($sql);
        }

        DB::usingConnection('scratch', function (): void {
            $migration = include database_path('migrations/2026_12_24_203606_retire_old_approval_columns_and_tables.php');
            $migration->down();

            $hou = User::factory()->create(['position' => 'hou_operation']);
            $gone = User::factory()->create(['position' => 'operation']);
            $noStep = User::factory()->create();
            $contractor = Contractor::create(['clab_id' => 'CLAB000001', 'registration_no' => 'R1', 'name' => 'Mega Bina Sdn. Bhd.', 'ssm_no' => 'S1', 'cidb_grade' => 'G4', 'cidb_expires_at' => today()->addYear(),
                'state' => 'Selangor', 'hq_city' => 'Shah Alam', 'pic_name' => 'Encik Izzat', 'phone' => '+60312345678', 'email' => 'office@example.com', 'workers' => 0, 'status' => 'active', 'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01']);
            $transfer = DB::table('local_transfers')->insertGetId(['from_contractor_id' => $contractor->id, 'to_contractor_id' => $contractor->id, 'reference_no' => 'LT-1', 'workers_count' => 1, 'status' => 'rejected',
                'submitted_at' => '2026-12-20', 'hou_outcome' => 'rejected', 'hou_user_id' => $hou->id, 'hou_by' => 'Lim Siew Peng', 'hou_at' => '2026-12-21 09:00:00', 'hou_note' => 'No quota left.']);
            $renewal = DB::table('permit_renewals')->insertGetId(['workorder_no' => '100001/12/26', 'contractor_id' => $contractor->id, 'branch' => 'KL', 'status' => 'submitted', 'submitted_at' => '2026-12-20', 'created_by' => 'Nurul Nadia',
                'sender_name' => 'Encik Izzat', 'sender_phone' => '+60123456789', 'approval_round' => 2, 'sent_by_id' => $gone->id]);
            DB::table('permit_renewal_approval_steps')->insert(['permit_renewal_id' => $renewal, 'round' => 1, 'step' => 'finance_verified', 'outcome' => 'done', 'by_name' => 'Chong Mei Ling', 'user_id' => $hou->id, 'acted_at' => now()]);
            $request = DB::table('approval_requests')->insertGetId(['subject_type' => 'local_transfer', 'subject_id' => $transfer, 'requested_by' => $hou->id, 'requested_at' => '2026-12-20 09:00:00', 'reached_ceo_at' => '2026-12-21 09:00:00', 'status' => 'rejected']);
            $records = fn (): array => array_map(fn (array $of) => (array) DB::table($of[0])->find($of[1]),
                [['users', $hou->id], ['users', $noStep->id], ['local_transfers', $transfer], ['permit_renewals', $renewal], ['approval_requests', $request], ['permit_renewal_approval_steps', 1]]);
            $before = $records();

            $migration->up();
            $migration->up(); // again: nothing more

            $this->assertFalse(Schema::hasColumn('users', 'position') || Schema::hasColumn('local_transfers', 'hou_by') || Schema::hasColumn('permit_renewals', 'sent_by_id')
                || Schema::hasColumn('approval_requests', 'reached_ceo_at') || Schema::hasTable('permit_renewal_approval_steps'));
            // Only what was filled in is copied, and the steps done stay with their renewal
            $this->assertSame(['approval_requests', 'local_transfers', 'permit_renewals', 'users', 'users'], DB::table('old_approval_columns')->orderBy('table_name')->pluck('table_name')->all());
            $this->assertSame([$renewal], DB::table('old_permit_renewal_approval_steps')->pluck('permit_renewal_id')->all());
            // Someone with a step from then is still only deactivated, not deleted
            $this->assertSame([true, false], [$hou->fresh()->hasHistory(), $noStep->fresh()->hasHistory()]);

            // Back as it was, but for the sender deleted meanwhile
            DB::table('users')->where('id', $gone->id)->delete();
            $migration->down();
            $before[3]['sent_by_id'] = null;
            $after = $records();
            array_walk($before, fn (array &$record) => ksort($record));
            array_walk($after, fn (array &$record) => ksort($record));
            $this->assertSame($before, $after);
        });
    }
}
