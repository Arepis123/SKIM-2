<?php

namespace Tests\Feature;

use App\Models\Contractor;
use App\Models\VdrBatch;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use App\Models\WorkerContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The batches recorded while a VDR batch had one arrival, one handover and one contract for all its workers. */
class VdrBatchWorkerDatesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = '2026_12_28_234654_move_arrival_handover_and_contract_to_vdr_batch_workers';

    private int $n = 0;

    /**
     * A batch as it was kept then, with a worker for each of $workers.
     *
     * @param  list<array<string, mixed>>  $workers
     */
    private function oldBatch(VdrWorkorder $workorder, string $status, array $dates, array $workers): int
    {
        $id = DB::table('vdr_batches')->insertGetId($dates + ['vdr_workorder_id' => $workorder->id, 'batch_no' => ++$this->n, 'status' => $status, 'country' => 'Nepal', 'branch' => 'KL',
            'submitted_at' => '2026-05-01', 'sender_name' => 'Encik Izzat', 'sender_phone' => '+60123456789']);
        foreach ($workers as $worker) {
            DB::table('vdr_batch_workers')->insert($worker + ['vdr_batch_id' => $id, 'name' => 'Worker '.++$this->n, 'passport_no' => "P{$this->n}", 'nationality' => 'Nepal', 'biodata_type' => 'clab', 'is_ptm' => false]);
        }

        return $id;
    }

    public function test_the_workers_get_their_batchs_dates_and_contract_and_going_back_gives_them_to_the_batch_again(): void
    {
        $contractor = Contractor::create(['clab_id' => 'CLAB000001', 'registration_no' => 'R1', 'name' => 'Mega Bina Sdn. Bhd.', 'ssm_no' => 'S1', 'cidb_grade' => 'G4', 'cidb_expires_at' => today()->addYear(),
            'state' => 'Selangor', 'hq_city' => 'Shah Alam', 'pic_name' => 'Encik Izzat', 'phone' => '+60312345678', 'email' => 'office@example.com', 'workers' => 0, 'status' => 'active', 'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01']);
        $workorder = VdrWorkorder::create(['contractor_id' => $contractor->id, 'worker_type' => 'outsource', 'workorder_no' => 'W1', 'submitted_at' => '2026-05-01']);
        $labour = Worker::create(['name' => 'Placed', 'passport_no' => 'P900', 'nationality' => 'Nepal', 'contractor_id' => $contractor->id, 'status' => 'active', 'type' => 'outsource']);
        $migration = include database_path('migrations/'.self::NAME.'.php');
        $migration->down();
        $contract = ['contract_months' => null, 'contract_starts_at' => '2026-06-10', 'contract_ends_at' => '2027-06-09', 'contract_generated_at' => '2026-06-08 09:00:00', 'contract_generated_by' => 'Nurul Nadia'];
        $handedOver = $this->oldBatch($workorder, 'handed_over', ['arrived_at' => '2026-06-01', 'handed_over_at' => '2026-06-10'] + $contract, [
            ['worker_id' => $labour->id, 'entry_date' => '2026-06-01'], ['is_ptm' => true],
        ]);
        $withEvisa = $this->oldBatch($workorder, 'submitted', ['fwcms_submitted_at' => '2026-05-05'], [['evisa_printed_at' => '2026-05-20'], []]);
        $waiting = $this->oldBatch($workorder, 'submitted', ['fwcms_submitted_at' => '2026-05-05'], [[]]);

        $migration->up();

        [$came, $ptm] = VdrBatch::find($handedOver)->workers->all();
        $this->assertSame(['2026-06-10', 12, '2026-06-10', '2027-06-09', 'Nurul Nadia'],
            [$came->handed_over_at->toDateString(), $came->contract_months, $came->contract_starts_at->toDateString(), $came->contractEndsAt()->toDateString(), $came->contract_generated_by]);
        $this->assertSame(['2026-06-01', null, null], [$ptm->ptm_at->toDateString(), $ptm->handed_over_at, $ptm->contract_generated_at]);
        $made = WorkerContract::sole();
        $this->assertSame([$labour->id, $handedOver, '2026-06-10', '2027-06-09'], [$made->worker_id, $made->vdr_batch_id, $made->starts_at->toDateString(), $made->ends_at->toDateString()]);
        $this->assertSame(['visa_approved', '2026-05-20'], [VdrBatch::find($withEvisa)->status, VdrBatch::find($withEvisa)->visa_approved_at->toDateString()]);
        $this->assertSame('submitted', VdrBatch::find($waiting)->status);
        $this->assertFalse(Schema::hasColumn('vdr_batches', 'contract_ends_at'));

        // Taken back once workers came on dates of their own: by a batch's one arrival and one handover, those still to
        // arrive or to be handed over did not turn up, and a batch that waits for no one else is complete
        $late = $this->oldBatch($workorder, 'arrived', ['arrived_at' => '2026-07-01'], [['entry_date' => '2026-07-01'], []]);
        $came = ['entry_date' => '2026-07-01', 'handed_over_at' => '2026-07-03'];
        $second = $this->oldBatch($workorder, 'handed_over', ['arrived_at' => '2026-07-01', 'handed_over_at' => '2026-07-03'], [$came, ['entry_date' => '2026-08-01'], []]);
        $allPrinted = $this->oldBatch($workorder, 'handed_over', ['arrived_at' => '2026-07-01', 'handed_over_at' => '2026-07-03'],
            [$came + ['plks_printed_at' => '2026-07-20'], $came + ['plks_printed_at' => '2026-07-25'], []]);
        $migration->down();
        $ptm = fn (int $batch) => DB::table('vdr_batch_workers')->where('vdr_batch_id', $batch)->orderBy('id')->pluck('is_ptm')->map(fn ($ptm) => (bool) $ptm)->all();
        $this->assertSame([[false, true], [false, true, true], [false, false, true]], [$ptm($late), $ptm($second), $ptm($allPrinted)]);
        $this->assertSame([['arrived', null], ['handed_over', null], ['completed', '2026-07-25']], DB::table('vdr_batches')->whereIn('id', [$late, $second, $allPrinted])->orderBy('id')->get()
            ->map(fn (object $batch) => [$batch->status, $batch->completed_at === null ? null : substr($batch->completed_at, 0, 10)])->all());
        $this->assertSame(0, DB::table('vdr_batch_workers')->where('vdr_batch_id', $waiting)->where('is_ptm', true)->count());
        $this->assertSame(['2026-06-10', '2027-06-09', 'Nurul Nadia'], [
            substr(DB::table('vdr_batches')->where('id', $handedOver)->value('contract_starts_at'), 0, 10),
            substr(DB::table('vdr_batches')->where('id', $handedOver)->value('contract_ends_at'), 0, 10),
            DB::table('vdr_batches')->where('id', $handedOver)->value('contract_generated_by'),
        ]);
        $migration->up();
    }

    /** Until 29 Dec 2026 the handover was taken for the day the workers were submitted to JIM, and the last PLKS ended a batch. */
    public function test_workers_with_a_plks_keep_the_handover_as_their_jim_date_and_an_open_batch_waits_for_their_green_cards(): void
    {
        $contractor = Contractor::create(['clab_id' => 'CLAB000001', 'registration_no' => 'R1', 'name' => 'Mega Bina Sdn. Bhd.', 'ssm_no' => 'S1', 'cidb_grade' => 'G4', 'cidb_expires_at' => today()->addYear(),
            'state' => 'Selangor', 'hq_city' => 'Shah Alam', 'pic_name' => 'Encik Izzat', 'phone' => '+60312345678', 'email' => 'office@example.com', 'workers' => 0, 'status' => 'active', 'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01']);
        $workorder = VdrWorkorder::create(['contractor_id' => $contractor->id, 'worker_type' => 'normal', 'workorder_no' => 'W1', 'submitted_at' => '2026-05-01']);
        $migration = require database_path('migrations/2026_12_29_144518_add_jim_and_green_card_to_vdr_batch_workers_table.php');
        $migration->down();
        $given = ['handed_over_at' => '2026-06-10'];
        $waiting = $this->oldBatch($workorder, 'handed_over', $given, [$given, $given]);
        $some = $this->oldBatch($workorder, 'handed_over', $given, [$given + ['plks_printed_at' => '2026-07-01'], $given]);
        $ended = $this->oldBatch($workorder, 'completed', $given + ['completed_at' => '2026-07-01'], [$given + ['plks_printed_at' => '2026-07-01']]);

        $migration->up();

        $this->assertSame(['handed_over', 'jim_received', 'completed'], DB::table('vdr_batches')->whereIn('id', [$waiting, $some, $ended])->orderBy('id')->pluck('status')->all());
        $this->assertSame([null, null, '2026-06-10', null, '2026-06-10'], DB::table('vdr_batch_workers')->orderBy('id')->pluck('jim_submitted_at')->all());

        $migration->down();
        $this->assertSame(['handed_over', 'handed_over', 'completed'], DB::table('vdr_batches')->orderBy('id')->pluck('status')->all());
        $this->assertFalse(Schema::hasColumn('vdr_batch_workers', 'proforma_invoice'));
        $migration->up();
    }
}
