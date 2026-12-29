<?php

namespace Tests\Feature;

use App\Models\Contractor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class DropOldApprovalTablesTest extends TestCase
{
    use RefreshDatabase;

    private const FOLDER = 'migrations/after-go-live';

    private const NAME = '2026_12_25_175807_drop_old_approval_tables';

    public function test_a_plain_migrate_never_runs_it(): void
    {
        $this->assertArrayNotHasKey(self::NAME, app('migrator')->getMigrationFiles([database_path('migrations')]));
        $this->assertArrayHasKey(self::NAME, app('migrator')->getMigrationFiles([database_path(self::FOLDER)]));
        $this->assertTrue(Schema::hasTable('old_approval_columns'));
    }

    public function test_it_deletes_the_old_approvals_only_once_every_one_is_in_the_steps_used_now(): void
    {
        $chong = User::factory()->create(['name' => 'Chong Mei Ling']);
        $contractor = Contractor::create(['clab_id' => 'CLAB000001', 'registration_no' => 'R1', 'name' => 'Mega Bina Sdn. Bhd.', 'ssm_no' => 'S1', 'cidb_grade' => 'G4', 'cidb_expires_at' => today()->addYear(),
            'state' => 'Selangor', 'hq_city' => 'Shah Alam', 'pic_name' => 'Encik Izzat', 'phone' => '+60312345678', 'email' => 'office@example.com', 'workers' => 0, 'status' => 'active', 'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01']);
        // Three renewals sent then: decided by Finance, only processed so far, and approved with no steps on record
        [$decided, $processed, $bare] = array_map(fn (int $n) => DB::table('permit_renewals')->insertGetId(['workorder_no' => "10000{$n}/12/26", 'contractor_id' => $contractor->id, 'branch' => 'KL', 'status' => 'in_approval',
            'submitted_at' => '2026-12-20', 'created_by' => 'Nurul Nadia', 'sender_name' => 'Encik Izzat', 'sender_phone' => '+60123456789']), [1, 2, 3]);
        foreach ([[$decided, 'processed'], [$decided, 'finance_verified'], [$processed, 'processed']] as [$id, $step]) {
            DB::table('old_permit_renewal_approval_steps')->insert(['permit_renewal_id' => $id, 'round' => 1, 'step' => $step, 'outcome' => 'done', 'by_name' => 'Chong Mei Ling', 'user_id' => $chong->id, 'acted_at' => now()]);
        }
        foreach ([$decided, $processed, $bare, $bare + 100] as $id) { // the last was deleted since
            DB::table('old_approval_columns')->insert(['table_name' => 'permit_renewals', 'record_id' => $id, 'old_values' => json_encode(['approval_round' => 1])]);
        }
        $step = fn (int $id, ?string $outcome = null) => DB::table('approval_request_steps')->insert(['subject_type' => 'permit_renewal', 'subject_id' => $id, 'round' => 1, 'sort' => 1, 'name' => 'Verified by Finance', 'outcome' => $outcome]);
        $migration = include database_path(self::FOLDER.'/'.self::NAME.'.php');
        $refused = function () use ($migration): string {
            try {
                $migration->up();
            } catch (RuntimeException $e) {
                return $e->getMessage();
            }

            return 'Not refused';
        };

        // As when the renewals' move to the new steps did nothing: refused, and nothing is deleted
        $this->assertStringContainsString("permit_renewals {$decided}, {$processed}, {$bare})", $refused());
        $step($processed);
        $step($bare);
        $step($decided); // its step is there, but not Finance's decision
        $this->assertStringContainsString("permit_renewals {$decided})", $refused());
        $this->assertSame([3, 4], [DB::table('old_permit_renewal_approval_steps')->count(), DB::table('old_approval_columns')->count()]);

        DB::table('approval_request_steps')->where('subject_id', $decided)->update(['outcome' => 'approved', 'decided_by_id' => $chong->id, 'decided_by_name' => $chong->name]);
        $migration->up();
        $migration->up(); // again: nothing more

        foreach (['old_vdr_approval_steps', 'old_permit_renewal_approval_steps', 'old_outsource_renewal_approval_steps', 'old_payment_request_approval_steps', 'old_approval_columns'] as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }
        // Whoever approved then still can't be deleted, only deactivated
        $this->assertTrue($chong->hasHistory());
    }
}
