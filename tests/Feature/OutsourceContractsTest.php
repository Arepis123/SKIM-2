<?php

namespace Tests\Feature;

use App\Livewire\Labour\OutsourceContracts;
use App\Models\ActivityLog;
use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\OutsourceRenewal;
use App\Models\Recruiter;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use App\Models\WorkerContract;
use App\Support\PlacementContracts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class OutsourceContractsTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-30'));
    }

    private function contractor(string $name): Contractor
    {
        $n = ++$this->n;

        return Contractor::create([
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => $name, 'ssm_no' => "S{$n}", 'cidb_grade' => 'G4',
            'cidb_expires_at' => '2027-12-01', 'state' => 'Selangor', 'hq_city' => 'Shah Alam', 'pic_name' => 'Encik Izzat', 'phone' => '0123456789', 'email' => 'office@example.com',
            'workers' => 0, 'status' => 'active', 'membership_status' => 'active', 'membership_expires_at' => '2027-12-01', 'registered_at' => '2026-01-01',
        ]);
    }

    /** An active outsource worker with $contractor since $since. */
    private function worker(Contractor $contractor, string $name, string $since = '2026-06-01', array $attributes = []): Worker
    {
        $worker = $contractor->workerRecords()->create($attributes + [
            'name' => $name, 'passport_no' => sprintf('BD%07d', ++$this->n), 'nationality' => 'Bangladesh', 'type' => 'outsource', 'status' => 'active',
            'substatus' => 'Hired', 'permit_expires_at' => '2027-06-01', 'entered_at' => '2025-05-30',
        ]);
        $worker->employments()->create(['contractor_id' => $contractor->id, 'started_at' => $since]);

        return $worker;
    }

    private function onContract(Worker $worker, string $from, string $until, array $attributes = []): WorkerContract
    {
        return WorkerContract::create($attributes + ['contractor_id' => $worker->contractor_id, 'worker_id' => $worker->id, 'period_months' => 12, 'starts_at' => $from, 'ends_at' => $until]);
    }

    /** An outsource batch whose workers arrived on 28 Dec 2026. */
    private function arrivedBatch(Contractor $contractor, array $names): VdrBatch
    {
        $workorder = VdrWorkorder::create(['contractor_id' => $contractor->id, 'worker_type' => 'outsource', 'workorder_no' => VdrWorkorder::nextWorkorderNo(today()), 'submitted_at' => '2026-10-01']);
        $batch = $workorder->batches()->create([
            'batch_no' => VdrBatch::nextBatchNo(), 'status' => 'arrived', 'country' => 'Indonesia', 'branch' => 'KL', 'submitted_at' => '2026-10-01', 'fwcms_submitted_at' => '2026-11-01',
            'visa_approved_at' => '2026-12-01', 'arrived_at' => '2026-12-28', 'attending_officer' => 'Nurul Nadia', 'sender_name' => 'Encik Izzat', 'sender_phone' => '0123456789',
        ]);
        $batch->workers()->createMany(array_map(fn (string $name): array => [
            'biodata_type' => 'clab_outsource', 'name' => $name, 'passport_no' => sprintf('C%07d', ++$this->n), 'nationality' => 'Indonesia',
            'recruiter_id' => Recruiter::named('PT Cahaya', 'Indonesia')->id, 'evisa_printed_at' => '2026-12-01', 'entry_date' => '2026-12-28',
        ], $names));

        return $batch->fresh();
    }

    /** An approved outsource transfer to $to. */
    private function approvedTransfer(Contractor $from, Contractor $to, array $workers): LocalTransfer
    {
        $transfer = LocalTransfer::create([
            'from_contractor_id' => $from->id, 'to_contractor_id' => $to->id, 'reference_no' => 'LT-2612-00001', 'worker_type' => 'outsource',
            'workers_count' => count($workers), 'status' => 'approved', 'submitted_at' => '2026-12-20', 'reason' => 'Project ended.',
        ]);
        $transfer->workers()->attach(array_column($workers, 'id'));

        return $transfer;
    }

    private function page(array $viewOnly = []): Testable
    {
        return Livewire::actingAs(User::factory()->create(['name' => 'Nurul Nadia', 'role' => User::ROLE_STAFF, 'view_only_modules' => $viewOnly ?: null]))->test(OutsourceContracts::class);
    }

    public function test_outsource_workers_are_listed_by_where_their_contract_stands(): void
    {
        $mega = $this->contractor('Mega Bina');
        $this->worker($mega, 'Abdul Karim');
        $this->worker($mega, 'Date Only', attributes: ['contract_expires_at' => '2027-05-31']);
        $this->onContract($this->worker($mega, 'Rahim Uddin', '2026-03-01'), '2026-03-01', '2027-02-28');
        $this->onContract($this->worker($mega, 'Sohel Rana', '2025-12-01'), '2025-12-01', '2026-11-30');
        $this->arrivedBatch($mega, ['Agus Alwi']);
        // Not on the list: Normal, no longer working, and held by CLAB
        $this->worker($mega, 'Normal Worker', attributes: ['type' => 'normal']);
        $this->worker($mega, 'Gone Worker', attributes: ['status' => 'inactive', 'substatus' => 'Runaway']);
        $this->worker(Contractor::clab(), 'Held Worker');

        $page = $this->page()
            ->assertSee(['Abdul Karim', 'Date Only', 'Expiry keyed in: 31 May 2027', 'Agus Alwi', 'Arrived 28 Dec 2026', 'Make contracts'])
            ->assertDontSee(['Rahim Uddin', 'Sohel Rana', 'Normal Worker', 'Gone Worker', 'Held Worker']);
        $this->assertSame(['none' => 3, 'renewed' => 0, 'ended' => 1, 'planned' => 0, 'running' => 1], $page->instance()->counts());

        $page->set('search', 'agus')->assertSee('Agus Alwi')->assertDontSee('Abdul Karim')
            // By the batch they came in too
            ->set('search', (string) VdrBatch::sole()->batch_no)->assertSee('Agus Alwi')->assertDontSee('Abdul Karim')
            ->set('search', '')->set('tab', 'ended')->assertSee(['Sohel Rana', '30 Nov 2026'])->assertDontSee('Abdul Karim')
            ->set('tab', 'running')->assertSee(['Rahim Uddin', '28 Feb 2027'])->assertDontSee(['Sohel Rana', 'Make contracts'])
            ->set('tab', 'unknown')->assertSet('tab', 'none');
    }

    public function test_workers_already_with_their_contractors_get_one_contract_a_contractor_to_print(): void
    {
        $mega = $this->contractor('Mega Bina');
        $teguh = $this->contractor('Teguh Jaya');
        $karim = $this->worker($mega, 'Abdul Karim');
        $rahim = $this->worker($mega, 'Rahim Uddin');
        $jamal = $this->worker($teguh, 'Jamal Hossain', '2025-12-01');
        $old = $this->onContract($jamal, '2025-12-01', '2026-11-30');

        $page = $this->page()->call('pickAll')->call('startMaking')->assertSet('startsOn', '2026-12-30')->assertSee(['Make a contract', '30 Dec 2026 to 29 Dec 2027'])
            ->call('make')->assertHasNoErrors()->assertSet('picked', [])->assertSee(['Contract made', 'Print for Mega Bina (2)']);
        $page->set('tab', 'ended')->set('picked', ["placed-{$jamal->id}"])->call('startMaking')->set('months', '6')->call('make')->assertHasNoErrors();

        $made = WorkerContract::whereKeyNot($old->id)->orderBy('id')->get();
        $this->assertSame([
            [$karim->id, $mega->id, 12, '2026-12-30', '2027-12-29'], [$rahim->id, $mega->id, 12, '2026-12-30', '2027-12-29'], [$jamal->id, $teguh->id, 6, '2026-12-30', '2027-06-29'],
        ], $made->map(fn (WorkerContract $contract) => [$contract->worker_id, $contract->contractor_id, $contract->period_months, $contract->starts_at->toDateString(), $contract->ends_at->toDateString()])->all());
        $this->assertSame('2027-12-29', $karim->fresh()->contract_expires_at->toDateString());
        $this->assertSame(['none' => 0, 'renewed' => 0, 'ended' => 0, 'planned' => 0, 'running' => 3], PlacementContracts::counts());

        // One paper a contractor, whichever of its workers it is opened by
        $this->get(route('labour.contracts.print', $made[1]))->assertOk()
            ->assertSee(['Contract for the placement of outsourced workers', 'Mega Bina', 'Abdul Karim', 'Rahim Uddin', '30 December 2026', '29 December 2027'])->assertDontSee(['Jamal Hossain', 'renewed']);
        $this->assertSame('Contract with Mega Bina (to print)', ActivityLog::where('action', 'viewed')->sole()->description);
    }

    public function test_a_contract_made_already_is_not_made_twice(): void
    {
        $karim = $this->worker($this->contractor('Mega Bina'), 'Abdul Karim');
        $page = $this->page()->set('picked', ["placed-{$karim->id}"])->call('startMaking');
        $this->onContract($karim, '2026-12-30', '2027-12-29');

        $page->call('make')->assertHasErrors('picked');
        $this->assertSame(1, WorkerContract::count());
    }

    public function test_an_arrived_vdr_worker_gets_the_batchs_planned_contract_and_waits_for_the_handover(): void
    {
        $batch = $this->arrivedBatch($this->contractor('Mega Bina'), ['Agus Alwi', 'Budi Santoso']);
        [$agus, $budi] = $batch->workers->all();

        $page = $this->page()->set('picked', ["vdr-{$agus->id}"])->call('startMaking')
            // Not before they arrived
            ->set('startsOn', '2026-12-27')->call('make')->assertHasErrors('startsOn')->assertSee('Agus Alwi can&#039;t start before 28 Dec 2026', false)
            ->set('startsOn', '2027-01-04')->call('make')->assertHasNoErrors()
            ->assertSee(route('vdr.batches.letter', [$batch, 'contract', 'part' => '20270104-12-planned']));

        $this->assertSame([12, '2027-01-04', 'Nurul Nadia'], [$agus->refresh()->contract_months, $agus->contract_starts_at->toDateString(), $agus->contract_generated_by]);
        $this->assertNull($budi->fresh()->contract_generated_at);
        $this->assertSame(['Agus Alwi'], $batch->fresh()->handoverWaiting()->pluck('name')->all());
        // No contract of theirs runs until the handover
        $this->assertSame(0, WorkerContract::count());
        $page->set('tab', 'planned')->assertSee(['Agus Alwi', 'From 04 Jan 2027'])->assertDontSee('Budi Santoso');
    }

    public function test_a_local_transfers_workers_are_ticked_and_unticked_together_for_its_one_contract(): void
    {
        $bina = $this->contractor('Bina Jaya');
        $mega = $this->contractor('Mega Bina');
        $workers = [$this->worker($bina, 'Hari Magar'), $this->worker($bina, 'Ram Rai')];
        array_map(fn (Worker $worker) => $this->onContract($worker, '2026-06-01', '2027-05-31'), $workers);
        $transfer = $this->approvedTransfer($bina, $mega, $workers);
        $keys = PlacementContracts::rows()->where('kind', 'transfer')->orderBy('source_id')->get()->map(PlacementContracts::key(...))->all();
        $this->assertCount(2, $keys);

        $page = $this->page()->assertSee('One contract for all 2')->set('picked', [$keys[0]]);
        $this->assertEqualsCanonicalizing($keys, $page->get('picked'));
        $page->set('picked', [$keys[0]])->assertSet('picked', []);

        $page->set('picked', [$keys[1]])->call('startMaking')->assertSee('Local transfer LT-2612-00001: Hari Magar and Ram Rai')->call('make')->assertHasNoErrors()->assertSee(route('local-transfers.contract', $transfer));
        $transfer->refresh();
        $this->assertSame(['2026-12-30', '2027-12-29', 'Nurul Nadia'], [$transfer->contract_starts_at->toDateString(), $transfer->contract_ends_at->toDateString(), $transfer->contract_generated_by]);
    }

    public function test_a_renewed_worker_gets_the_renewals_new_contract_and_the_one_they_are_on_ends_that_day(): void
    {
        $karim = $this->worker($this->contractor('Mega Bina'), 'Abdul Karim', '2026-01-10', ['permit_expires_at' => '2027-01-20']);
        $old = $this->onContract($karim, '2026-01-10', '2027-01-09', ['created_at' => '2026-01-10']);
        $renewal = OutsourceRenewal::create(['workorder_no' => OutsourceRenewal::nextWorkorderNo(today()), 'nationality' => 'Bangladesh', 'status' => 'completed', 'submitted_at' => '2026-11-01', 'created_by' => 'Nurul Nadia']);
        $renewal->addWorkers([$karim]);
        $line = $renewal->workers()->sole();
        $line->update(['stage' => 'completed', 'outcome' => 'renewed', 'epass_received_at' => '2026-12-28', 'new_permit_expires_at' => '2028-01-20']);
        $karim->update(['permit_expires_at' => '2028-01-20']);

        $this->page()->set('tab', 'renewed')->assertSee(['Abdul Karim', "Renewal {$renewal->workorder_no}"])
            ->set('picked', ["renewed-{$line->id}"])->call('startMaking')->assertDontSee('Ends after the new permit')
            // Past the new permit is only a warning
            ->set('startsOn', '2027-03-01')->assertSee('Ends after the new permit of Abdul Karim')
            ->set('startsOn', '2026-12-30')->call('make')->assertHasNoErrors();

        $new = WorkerContract::whereKeyNot($old->id)->sole();
        $this->assertSame([$renewal->id, '2026-12-30', '2026-12-30'], [$new->outsource_renewal_id, $new->starts_at->toDateString(), $old->fresh()->ended_at->toDateString()]);
        $this->assertSame(['none' => 0, 'renewed' => 0, 'ended' => 0, 'planned' => 0, 'running' => 1], PlacementContracts::counts());
    }

    public function test_a_contract_past_the_13_year_limit_or_over_already_is_refused(): void
    {
        // In Malaysia since 21 June 2014: may work until 20 June 2027
        $karim = $this->worker($this->contractor('Mega Bina'), 'Abdul Karim', '2025-01-01', ['entered_at' => '2014-06-21']);

        $page = $this->page()->assertSee('13-year limit 20 Jun 2027')->set('picked', ["placed-{$karim->id}"])->call('startMaking')
            ->call('make')->assertHasErrors('months')
            ->set('startsOn', '2025-01-01')->call('make')->assertHasErrors('startsOn')->assertSee('The contract would have ended already, on 31 Dec 2025.')
            ->set('startsOn', '2027-04-30')->call('make')->assertHasErrors('startsOn');
        $this->assertSame(0, WorkerContract::count());

        $page->set('startsOn', '2026-12-30')->set('months', '5')->call('make')->assertHasNoErrors();
        $this->assertSame('2027-05-29', WorkerContract::sole()->ends_at->toDateString());
    }

    public function test_a_contract_a_renewal_made_ahead_at_the_last_contractor_does_not_hide_the_one_they_are_on(): void
    {
        $bina = $this->contractor('Bina Jaya');
        $karim = $this->worker($this->contractor('Mega Bina'), 'Abdul Karim', '2026-12-01');
        $this->onContract($karim, '2027-01-15', '2028-01-14', ['contractor_id' => $bina->id, 'ended_at' => '2026-12-01']);
        $current = $this->onContract($karim, '2026-12-01', '2027-11-30');

        $this->assertSame([$current->id], WorkerContract::stillPlaced()->pluck('id')->all());
        $this->assertSame(1, PlacementContracts::counts()['running']);
    }

    public function test_only_those_who_may_change_labour_and_the_workers_own_module_make_their_contract(): void
    {
        $mega = $this->contractor('Mega Bina');
        $karim = $this->worker($mega, 'Abdul Karim');
        $agus = $this->arrivedBatch($mega, ['Agus Alwi'])->workers->sole();

        $management = User::factory()->create(['role' => User::ROLE_MANAGEMENT]);
        $contract = $this->onContract($this->worker($mega, 'Rahim Uddin'), '2026-06-01', '2027-05-31');
        $this->actingAs($management)->get(route('labour.contracts'))->assertForbidden();
        $this->actingAs($management)->get(route('labour.contracts.print', $contract))->assertForbidden();

        $this->page(['labour'])->assertSee('Abdul Karim')->assertDontSee('Make contracts')->set('tab', 'running')->assertSee('Rahim Uddin')
            ->call('make')->assertForbidden();

        // View only in VDR: the VDR worker is seen, but not ticked or made
        $page = $this->page(['vdr'])->assertSee(['Agus Alwi', 'Select Abdul Karim'])->assertDontSee('Select Agus Alwi')
            ->call('pickAll')->assertSet('picked', ["placed-{$karim->id}"]);
        $page->set('picked', ["vdr-{$agus->id}"])->call('make')->assertHasErrors('picked');
        $this->assertNull($agus->fresh()->contract_generated_at);
    }

    public function test_a_contract_made_by_a_batch_transfer_or_renewal_is_not_printed_as_one_made_here(): void
    {
        $batch = $this->arrivedBatch($mega = $this->contractor('Mega Bina'), ['Agus Alwi']);
        $contract = $this->onContract($this->worker($mega, 'Abdul Karim'), '2026-06-01', '2027-05-31', ['vdr_batch_id' => $batch->id]);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_STAFF]))->get(route('labour.contracts.print', $contract))->assertNotFound();
    }
}
