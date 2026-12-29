<?php

namespace Tests\Feature;

use App\Livewire\Vdr\Batches\RecordStage;
use App\Livewire\Vdr\Batches\Show as BatchShow;
use App\Livewire\Vdr\Dashboard;
use App\Models\ActivityLog;
use App\Models\Contractor;
use App\Models\OutsourceRenewal;
use App\Models\Recruiter;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use App\Models\VdrBiodata;
use App\Models\VdrQuota;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use App\Models\WorkerContract;
use App\Support\VdrProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * VDR workers' CVs, eVisas and PLKS, recorded worker by worker, and the VDR dashboard's Summary, Summary by Details and
 * Quota Approval tabs that count them.
 */
class VdrProgressTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-30 10:00');
        $this->staff = User::factory()->create(['name' => 'Nurul Nadia', 'role' => User::ROLE_STAFF]);
        $this->actingAs($this->staff);
    }

    private function workorder(string $contractor = 'Mmiit Resources', int $approved = 20): VdrWorkorder
    {
        $n = ++$this->n;
        $contractor = Contractor::create([
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => $contractor, 'ssm_no' => "S{$n}", 'cidb_grade' => 'G4',
            'cidb_expires_at' => today()->addYear(), 'state' => 'Selangor', 'hq_city' => 'Shah Alam', 'pic_name' => 'Encik Izzat', 'phone' => '0123456789',
            'email' => 'office@example.com', 'workers' => 0, 'status' => 'active', 'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01',
        ]);
        $workorder = VdrWorkorder::create(['contractor_id' => $contractor->id, 'worker_type' => 'normal', 'workorder_no' => VdrWorkorder::nextWorkorderNo(today()), 'submitted_at' => today()->subMonths(3)]);
        $workorder->quota()->create(['approval_no' => "KDN.{$n}", 'approved_count' => $approved, 'approved_at' => today()->subMonths(3), 'expires_at' => today()->addMonths(6)]);

        return $workorder;
    }

    /**
     * A batch at $status of a worker for each of $names, with $dates on the batch.
     *
     * @param  list<string>  $names
     */
    private function batch(string $status, array $names, array $dates = [], ?VdrWorkorder $workorder = null): VdrBatch
    {
        $batch = ($workorder ?? $this->workorder())->batches()->create($dates + [
            'batch_no' => VdrBatch::nextBatchNo(), 'status' => $status, 'country' => 'Indonesia', 'branch' => 'KL', 'submitted_at' => '2026-09-01',
            'attending_officer' => 'Nurul Nadia', 'sender_name' => 'Encik Izzat', 'sender_phone' => '0123456789',
        ]);
        $batch->addWorkers(array_map(fn (string $name) => VdrBiodata::create([
            'reference_no' => sprintf('BIO-26-%05d', ++$this->n), 'type' => 'clab', 'name' => $name, 'passport_no' => sprintf('C%07d', $this->n),
            'nationality' => 'Indonesia', 'recruiter_id' => Recruiter::named('PT Cahaya', 'Indonesia')->id, 'received_at' => '2026-08-20',
        ]), $names));

        return $batch->fresh();
    }

    /** A batch whose workers were all handed over on 1 Nov 2026, each with their record in Labour, and wait for their PLKS. */
    private function handedOver(array $names, string $workerType = 'normal'): VdrBatch
    {
        $workorder = $this->workorder();
        $workorder->update(['worker_type' => $workerType]);
        $batch = $this->batch('handed_over', $names, ['fwcms_submitted_at' => '2026-10-01', 'visa_approved_at' => '2026-10-10', 'arrived_at' => '2026-10-30', 'handed_over_at' => '2026-11-01'], $workorder);
        foreach ($batch->workers as $worker) {
            $labour = Worker::create(['name' => $worker->name, 'passport_no' => $worker->passport_no, 'nationality' => 'Indonesia', 'contractor_id' => $workorder->contractor_id, 'status' => 'active', 'substatus' => 'Hired', 'type' => $workerType]);
            $worker->update(['worker_id' => $labour->id, 'cv_receipt_no' => '26CV001', 'cv_printed_at' => '2026-10-10', 'entry_date' => '2026-10-30', 'handed_over_at' => '2026-11-01']);
        }

        return $batch->fresh();
    }

    private function idOf(VdrBatch $batch, string $name): int
    {
        return $batch->workers()->where('name', $name)->sole()->id;
    }

    public function test_calling_visas_are_recorded_as_they_are_printed_and_the_first_one_moves_the_batch_on(): void
    {
        $batch = $this->batch('submitted', ['Agus', 'Budi', 'Citra'], ['fwcms_submitted_at' => '2026-11-10']);
        [$agus, $budi, $citra] = $batch->workers->modelKeys();
        $record = fn () => Livewire::test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'calling-visa']);

        $record()->call('submit')->assertHasErrors('entries')->assertSee('Fill in the CV receipt of at least one worker.');
        $record()->set("entries.{$agus}", '26CV001')->set('actionDate', '2026-11-09')->call('submit')->assertHasErrors('actionDate');
        $this->assertSame('submitted', $batch->fresh()->status);

        $record()->set("entries.{$agus}", '26CV001')->set("entries.{$budi}", '26CV002')->set('actionDate', '2026-11-20')
            ->call('submit')->assertHasNoErrors()->assertRedirect(route('vdr.batches.show', $batch));
        $batch->refresh();
        $this->assertSame(['visa_approved', '2026-11-20'], [$batch->status, $batch->visa_approved_at->toDateString()]);
        $this->assertSame(['2026-11-20', '2026-11-20', null], $batch->workers->map(fn ($worker) => $worker->cv_printed_at?->toDateString())->all());
        $this->assertSame('Calling Visa approved. CVs printed for 2 workers: 2 of 3 have a visa so far.', $batch->logs()->first()->remarks);

        // The one left is listed alone, and may have the same receipt as the others
        Livewire::test(BatchShow::class, ['batch' => $batch])->assertSeeInOrder(['Next: Record Calling Visa · Citra', 'Next: Record arrival · Agus and Budi']);
        $page = $record();
        $this->assertSame([$citra], $page->instance()->workers->modelKeys());
        $page->set("entries.{$citra}", '26CV001')->set('actionDate', '2026-11-25')->call('submit')->assertHasNoErrors();
        $this->assertSame(['2026-11-20', '2026-11-25'], [$batch->fresh()->visa_approved_at->toDateString(), $batch->workers()->find($citra)->cv_printed_at->toDateString()]);

        // An insurance letter for each day visas were printed on, for its workers alone
        $this->get(route('vdr.batches.letter', [$batch, 'insurance', 'part' => '2026-11-20']))->assertOk()->assertSeeInOrder(['20 November 2026', '2 new foreign workers', 'Agus', 'Budi'])->assertDontSee('Citra');
        $this->get(route('vdr.batches.letter', [$batch, 'insurance']))->assertOk()->assertSeeInOrder(['25 November 2026', '1 new foreign worker', 'Citra'])->assertDontSee('Budi');

        // None left: the page goes back to the batch
        $record()->assertRedirect(route('vdr.batches.show', $batch));
        $page = Livewire::test(BatchShow::class, ['batch' => $batch->fresh()])->assertDontSee('Record Calling Visa')->assertSee('Record arrival');

        // They all have a visa already: eVisas recorded alongside are counted as eVisas
        $page->call('startEvisa')->set('evisaIds', [(string) $agus, (string) $budi])->call('recordEvisa')->assertHasNoErrors()
            ->call('startEvisa')->set('evisaStep', 'printed')->set('evisaIds', [(string) $agus])->call('recordEvisa')->assertHasNoErrors();
        $this->assertSame(['eVisas printed for 1 worker: 1 of 2 so far.', 'eVisas submitted for 2 workers: 2 of 3 so far.', 'CVs printed for 1 worker: all have a visa now.'],
            $batch->logs()->take(3)->pluck('remarks')->all());
    }

    public function test_a_worker_who_will_not_come_is_left_out_of_the_insurance_purchase(): void
    {
        $batch = $this->batch('visa_approved', ['Agus', 'Budi'], ['fwcms_submitted_at' => '2026-11-01', 'visa_approved_at' => '2026-11-10']);
        [$agus, $budi] = $batch->workers->modelKeys();
        $batch->workers()->update(['cv_receipt_no' => '26CV001', 'cv_printed_at' => '2026-11-10']);
        $page = Livewire::test(BatchShow::class, ['batch' => $batch->fresh()]);

        $page->call('startPtm', $budi)->call('recordArrival')->assertHasNoErrors();
        $this->get(route('vdr.batches.letter', [$batch, 'insurance']))->assertOk()->assertSeeInOrder(['1 new foreign worker', 'Agus'])->assertDontSee('Budi');

        $page->call('startPtm', $agus)->call('recordArrival')->assertHasNoErrors();
        $this->get(route('vdr.batches.letter', [$batch, 'insurance']))->assertNotFound();
    }

    public function test_a_worker_without_a_visa_cannot_arrive_but_can_be_ptm(): void
    {
        $batch = $this->batch('visa_approved', ['Agus', 'Budi'], ['fwcms_submitted_at' => '2026-11-01', 'visa_approved_at' => '2026-11-10']);
        [$agus, $budi] = $batch->workers->modelKeys();
        $batch->workers()->find($agus)->update(['cv_receipt_no' => '26CV001', 'cv_printed_at' => '2026-11-10']);

        Livewire::test(BatchShow::class, ['batch' => $batch->fresh()])
            ->call('startProgress', 'arrival')->assertSee('1 more has no visa recorded yet.')
            ->set('progressIds', [(string) $agus, (string) $budi])->call('recordArrival')->assertHasErrors('progressIds.1')
            ->set('progressIds', [(string) $agus])->call('recordArrival')->assertHasNoErrors()
            ->call('startPtm', $budi)->call('recordArrival')->assertHasNoErrors();

        $this->assertSame([[false, '2026-11-30'], [true, null]], $batch->fresh()->workers->map(fn ($worker) => [$worker->is_ptm, $worker->entry_date?->toDateString()])->all());
        $this->assertSame('arrived', $batch->fresh()->status);
    }

    public function test_evisas_are_ticked_as_submitted_then_printed_and_the_first_one_printed_moves_the_batch_on(): void
    {
        $batch = $this->batch('submitted', ['Agus', 'Budi', 'Citra'], ['fwcms_submitted_at' => '2026-11-01']);
        [$agus, $budi, $citra] = $batch->workers->modelKeys();
        $page = Livewire::test(BatchShow::class, ['batch' => $batch])->assertSee('Record eVisa')->call('startEvisa')->assertSet('evisaStep', 'submitted');

        $page->call('recordEvisa')->assertHasErrors('evisaIds')->assertSee('Tick at least one worker.');
        $page->set('evisaIds', [(string) $agus, (string) $budi])->set('actionDate', '2026-10-31')->call('recordEvisa')->assertHasErrors('actionDate')
            ->set('actionDate', '2026-11-05')->call('recordEvisa')->assertHasNoErrors();
        $this->assertSame('eVisas submitted for 2 workers: 2 of 3 so far.', $batch->logs()->first()->remarks);

        // Only a submitted eVisa can be printed, and not before it was submitted
        $page->call('startEvisa')->set('evisaStep', 'printed')->assertSet('evisaIds', []);
        $page->set('evisaIds', [(string) $citra])->call('recordEvisa')->assertHasErrors('evisaIds.0');
        $page->set('evisaIds', [(string) $agus])->set('actionDate', '2026-11-04')->call('recordEvisa')->assertHasErrors('actionDate')
            ->set('actionDate', '2026-11-12')->call('recordEvisa')->assertHasNoErrors();

        $batch->refresh();
        $this->assertSame(['visa_approved', '2026-11-12'], [$batch->status, $batch->visa_approved_at->toDateString()]);
        $this->assertSame('Visa approved. eVisas printed for 1 worker: 1 of 3 has a visa so far.', $batch->logs()->first()->remarks);
        $this->assertSame(['2026-11-05', '2026-11-05', null], $batch->workers->map(fn ($worker) => $worker->evisa_submitted_at?->toDateString())->all());
        $this->assertSame(['2026-11-12', null, null], $batch->workers->map(fn ($worker) => $worker->evisa_printed_at?->toDateString())->all());
        $page->assertSeeInOrder(['Printed 12 Nov 2026', 'Submitted 05 Nov 2026']);

        // Staff set to view only don't get to record it
        $viewOnly = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['vdr'], 'view_only_modules' => ['vdr']]);
        Livewire::actingAs($viewOnly)->test(BatchShow::class, ['batch' => $batch])->assertDontSee('Record eVisa')->call('startEvisa')->assertForbidden();
    }

    public function test_plks_are_recorded_as_they_are_issued_and_the_last_one_completes_the_batch(): void
    {
        $batch = $this->batch('handed_over', ['Agus', 'Budi', 'Dedi'], ['handed_over_at' => '2026-11-01', 'arrived_at' => '2026-10-30']);
        [$agus, $budi, $dedi] = $batch->workers->modelKeys();
        $batch->workers()->find($dedi)->update(['is_ptm' => true]);
        foreach ([$agus, $budi] as $id) {
            $worker = $batch->workers()->find($id);
            $labour = Worker::create(['name' => $worker->name, 'passport_no' => $worker->passport_no, 'nationality' => 'Indonesia', 'contractor_id' => $batch->workorder->contractor_id, 'status' => 'active', 'type' => 'normal']);
            $worker->update(['worker_id' => $labour->id, 'entry_date' => '2026-10-30', 'handed_over_at' => '2026-11-01']);
        }
        $record = fn () => Livewire::test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'plks']);

        $record()->set("entries.{$agus}", 'EP900516228180525F01')->set('actionDate', '2026-11-20')->set("permitExpiry.{$agus}", '2027-11-19')->call('submit')->assertHasNoErrors();
        $this->assertSame(['handed_over', null], [$batch->fresh()->status, $batch->fresh()->completed_at]);
        $this->assertSame(['EP900516228180525F01', null], $batch->fresh()->workers->take(2)->map(fn ($worker) => $worker->labourWorker->permit_no)->all());
        $this->assertSame('PLKS issued for 1 worker: 1 of 2 so far.', $batch->logs()->first()->remarks);
        Livewire::test(BatchShow::class, ['batch' => $batch->fresh()])->assertSee('1 issued so far, 1 to go.');

        // Keyed in later, though issued earlier: the batch was complete with the last one issued
        $record()->set("entries.{$budi}", 'EP900516228180525F02')->set('actionDate', '2026-11-18')->set("permitExpiry.{$budi}", '2027-11-17')->call('submit')->assertHasNoErrors();
        $batch->refresh();
        $this->assertSame(['completed', '2026-11-20', true], [$batch->status, $batch->completed_at->toDateString(), $batch->isDone()]);
        $this->assertSame('PLKS issued for 2 workers. Batch completed.', $batch->done_note);
    }

    public function test_a_worker_who_leaves_before_their_plks_no_longer_keeps_the_batch_open(): void
    {
        $batch = $this->handedOver(['Agus', 'Budi']);
        [$agus, $budi] = $batch->workers->modelKeys();
        $page = Livewire::test(BatchShow::class, ['batch' => $batch])->assertSeeHtml('wire:click="startNoPlks('.$budi.')"')
            ->call('startNoPlks', $budi)->assertSet('actionDate', '2026-11-30')->assertSee('No PLKS will come for Budi?')
            ->assertSee('In Labour they are still Active')->assertDontSee('The batch will be complete');

        // Why, and since when: not before the handover, nor in the future
        $page->set('actionReason', ' ')->call('recordNoPlks')->assertHasErrors(['actionReason' => 'required'])
            ->set('actionReason', 'Went home, his father is ill')->set('actionDate', '2026-10-31')->call('recordNoPlks')->assertHasErrors('actionDate')->assertSee('Budi was handed over on 01 Nov 2026.')
            ->set('actionDate', '2026-12-01')->call('recordNoPlks')->assertHasErrors('actionDate')
            ->set('actionDate', '2026-11-20')->call('recordNoPlks')->assertHasNoErrors();
        $worker = $batch->workers()->find($budi);
        $this->assertSame(['2026-11-20', 'Went home, his father is ill', 'No PLKS'], [$worker->no_plks_at->toDateString(), $worker->no_plks_reason, $worker->standing($batch)['label']]);
        $this->assertSame('No PLKS will come for Budi: Went home, his father is ill.', $batch->logs()->first()->remarks);
        $this->assertSame(['handed_over', 'active', 2], [$batch->fresh()->status, $worker->labourWorker->status, $batch->workorder->fresh()->batches()->withCount('workers')->sole()->placesUsed()]);
        $page->assertSee('None, 20 Nov 2026')->assertSee('Undo no PLKS')->assertDontSeeHtml('wire:click="startNoPlks('.$budi.')"');

        // The letter asking Immigration for their PLKS leaves him out; the Handover Letter keeps him
        $this->get(route('vdr.batches.letter', [$batch, 'pengesahan']))->assertOk()->assertSee('Agus')->assertDontSee('Budi');
        $this->get(route('vdr.batches.letter', [$batch, 'handover']))->assertOk()->assertSee('Agus')->assertSee('Budi');

        // Only Agus is waited for, and his PLKS completes the batch
        Livewire::test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'plks'])->assertSee('Agus')->assertDontSee('Budi')
            ->set("entries.{$agus}", 'EP900516228180525F01')->set("permitExpiry.{$agus}", '2027-11-14')->set('actionDate', '2026-11-15')->call('submit')->assertHasNoErrors();
        $batch->refresh();
        $this->assertSame(['completed', '2026-11-20', true], [$batch->status, $batch->completed_at->toDateString(), $batch->isDone()]);
        $this->assertSame('PLKS issued for 1 worker. Batch completed.', $batch->done_note);
        Livewire::withQueryParams(['tab' => 'details'])->test(BatchShow::class, ['batch' => $batch])->assertSee('1 worker now in Labour with their work permits (PLKS). 1 left without one.')
            ->assertSeeInOrder(['PLKS issued', '15 Nov 2026 · 1 of 2', 'No PLKS will come', '20 Nov 2026 · 1 of 2']);
    }

    public function test_the_last_worker_waited_for_with_no_plks_to_come_completes_the_batch_until_it_is_undone(): void
    {
        $batch = $this->handedOver(['Agus']);
        $agus = $batch->workers->sole()->id;
        $page = Livewire::test(BatchShow::class, ['batch' => $batch])->call('startNoPlks', $agus)->assertSee('The batch will be complete')
            ->set('actionReason', 'Ran away.')->set('actionDate', '2026-11-28')->call('recordNoPlks')->assertHasNoErrors()
            ->assertSee('None of its workers got a work permit (PLKS).')->assertDontSee('Undo no PLKS');
        $batch->refresh();
        $this->assertSame(['completed', '2026-11-28', true, false], [$batch->status, $batch->completed_at->toDateString(), $batch->isDone(), $batch->hasLetter('pengesahan')]);
        $this->assertSame('No PLKS will come for Agus: Ran away. Batch completed.', $batch->done_note);
        $page->call('undoNoPlks', $agus)->assertStatus(400);

        // It came after all: a Super Admin undoes the tick, then staff wait for it again
        Livewire::actingAs(User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]))->test(BatchShow::class, ['batch' => $batch->fresh()])
            ->call('startUndoDone')->set('undoDoneReason', 'His PLKS was issued.')->call('undoDone')->assertHasNoErrors();
        Livewire::actingAs($this->staff)->test(BatchShow::class, ['batch' => $batch->fresh()])->assertSee('Undo no PLKS')->call('undoNoPlks', $agus)->assertHasNoErrors()
            ->assertSee('Next: Record PLKS');
        $batch->refresh();
        $this->assertSame(['handed_over', null, false], [$batch->status, $batch->completed_at, $batch->isDone()]);
        $this->assertSame([null, null], array_values($batch->workers->sole()->only(['no_plks_at', 'no_plks_reason'])));
        $this->assertSame("No PLKS undone: Agus's PLKS is still to come.", $batch->logs()->first()->remarks);
    }

    public function test_no_plks_is_only_for_a_worker_waiting_for_theirs_and_not_for_view_only_staff(): void
    {
        $batch = $this->handedOver(['Agus', 'Budi', 'Citra']);
        [$agus, $budi, $citra] = $batch->workers->modelKeys();
        $batch->workers()->find($budi)->update(['plks_printed_at' => '2026-11-20']);
        $batch->workers()->find($citra)->update(['worker_id' => null, 'entry_date' => null, 'handed_over_at' => null]);
        $page = fn () => Livewire::test(BatchShow::class, ['batch' => $batch->fresh()]);
        $page()->call('startNoPlks', $budi)->assertStatus(400);
        $page()->call('startNoPlks', $citra)->assertStatus(400);
        $page()->call('undoNoPlks', $agus)->assertStatus(400);

        // A colleague records his PLKS while the window is open: it says so, and what they recorded stands
        $open = $page()->call('startNoPlks', $agus)->set('actionReason', 'Went home.');
        $batch->fresh()->recordPermits($this->staff, [$agus => ['permit_no' => 'EP900516228180525F01', 'expires_at' => '2027-11-19']], today());
        $open->call('recordNoPlks')->assertSee('Someone else has just recorded something for this worker.')->assertDontSee('No PLKS will come for Agus?');
        $this->assertNull($batch->workers()->find($agus)->no_plks_at);

        $batch->workers()->find($agus)->update(['plks_printed_at' => null]);
        $viewOnly = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['vdr'], 'view_only_modules' => ['vdr']]);
        Livewire::actingAs($viewOnly)->test(BatchShow::class, ['batch' => $batch->fresh()])->assertDontSeeHtml('startNoPlks(')->call('startNoPlks', $agus)->assertForbidden();
    }

    public function test_a_worker_with_no_plks_to_come_is_not_counted_as_waiting_for_one(): void
    {
        $batch = $this->handedOver(['Agus', 'Budi'], 'outsource');
        [$agus, $budi] = $batch->workers->modelKeys();
        $batch->workers()->update(['evisa_submitted_at' => '2026-10-05']);
        $waiting = fn (): array => array_values(array_intersect_key((new VdrProgress)->figures(), array_flip(['evisa_waiting', 'plks_processed', 'plks_waiting'])));
        $this->assertSame([[2, 2, 2], 0], [$waiting(), OutsourceRenewal::dueWorkers()->count()]);

        $batch->recordNoPlks($this->staff, $batch->workers->find($budi), 'Went home.', today());
        $this->assertSame([1, 1, 1], $waiting());
        $this->assertSame([['2026-11-01', 2, 1, 0, 1]], (new VdrProgress)->byDate('plks')->map(fn (object $row) => [$row->date->toDateString(), $row->submitted, $row->processed, $row->printed, $row->waiting])->all());
        $this->assertNull(VdrProgress::countDay($batch->workers()->find($budi), 'plks'));
        $this->assertSame([['Agus'], ['Agus']], [$batch->evisaWaiting('printed')->pluck('name')->all(), VdrBatchWorker::atStage('handed_over')->pluck('name')->all()]);

        // Still Active in Labour with no permit to come from the batch: their renewal is due, as once the batch has ended
        $this->assertSame(['Budi'], OutsourceRenewal::dueWorkers()->pluck('name')->all());

        $page = Livewire::withQueryParams(['tab' => 'details'])->test(Dashboard::class)->assertSee('· No PLKS');
        ob_start();
        $page->instance()->exportDetails()->sendContent();
        $lines = array_values(array_filter(explode("\n", ob_get_clean())));
        $this->assertSame(['', 'No PLKS'], array_map(fn (string $line) => array_combine(str_getcsv($lines[0], escape: ''), str_getcsv($line, escape: ''))['PLKS printed'], array_slice($lines, 1)));

        Livewire::test(BatchShow::class, ['batch' => $batch->fresh()])->call('sortWorkers', 'standing')->assertSeeInOrder(['Agus', 'Budi'])->call('sortWorkers', 'standing')->assertSeeInOrder(['Budi', 'Agus'])
            ->call('exportWorkers')->assertFileDownloaded();
    }

    public function test_a_passport_no_changed_in_labour_follows_to_the_open_batch(): void
    {
        $batch = $this->handedOver(['Agus', 'Budi']);
        [$agus, $budi] = $batch->workers->modelKeys();
        $labour = fn (int $id): Worker => $batch->workers()->find($id)->labourWorker;
        $kept = fn (int $id): array => [$batch->workers()->find($id)->passport_no, $batch->workers()->find($id)->biodata->passport_no];
        [$typo, $old] = [$labour($agus)->passport_no, $labour($budi)->passport_no];

        // Mistyped as a candidate: put right there too. A new passport is the batch's from now on, not the candidate's
        $labour($agus)->correctDetails(['passport_no' => 'E9000001']);
        $this->assertSame(['E9000001', 'E9000001'], $kept($agus));
        $this->assertSame(["Passport no. of Agus corrected from {$typo} to E9000001 in Labour.", 'Nurul Nadia'], array_values($batch->logs()->first()->only(['remarks', 'attend_by'])));
        $labour($budi)->update(['passport_no' => 'E9000002']);
        $this->assertSame(['E9000002', $old], $kept($budi));
        $this->assertSame("New passport E9000002 for Budi (was {$old}), from their record in Labour.", $batch->logs()->first()->remarks);
        $this->get(route('vdr.batches.letter', [$batch, 'pengesahan']))->assertOk()->assertSee('E9000001')->assertSee('E9000002')->assertDontSee($typo)->assertDontSee($old);

        // Their PLKS issued, the batch keeps the passport it was issued on, unless that no. was wrong
        $batch->recordPermits($this->staff, [$budi => ['permit_no' => 'EP900516228180525F01', 'expires_at' => '2027-11-19']], today());
        $logs = $batch->logs()->count();
        $labour($budi)->correctDetails(['passport_no' => 'E9000003']);
        $this->assertSame(['E9000003', $old], $kept($budi));
        $labour($budi)->update(['passport_no' => 'E9000004']);
        $labour($budi)->correctDetails(['passport_no' => 'E9000005']);
        $this->assertSame([['E9000003', $old], $logs + 1], [$kept($budi), $batch->logs()->count()]);

        // Once the batch has ended, it stays as it was
        $batch->recordPermits($this->staff, [$agus => ['permit_no' => 'EP900516228180525F02', 'expires_at' => '2027-11-19']], today());
        $this->assertSame('completed', $batch->fresh()->status);
        $labour($agus)->correctDetails(['passport_no' => 'E9000006']);
        $this->assertSame(['E9000001', 'E9000001'], $kept($agus));
    }

    public function test_workers_who_come_on_different_dates_are_each_handed_over_on_their_own_and_the_last_one_ends_the_batch(): void
    {
        $batch = $this->batch('submitted', ['Agus', 'Budi', 'Citra', 'Dedi'], ['fwcms_submitted_at' => '2026-10-01']);
        [$agus, $budi, $citra, $dedi] = $batch->workers->modelKeys();
        $batch->workers()->update(['cv_receipt_no' => '26CV001', 'cv_printed_at' => '2026-10-10']);
        $batch->update(['status' => 'visa_approved', 'visa_approved_at' => '2026-10-10']);
        $page = Livewire::test(BatchShow::class, ['batch' => $batch->fresh()]);
        $arrive = fn (array $ids, string $on) => $page->call('startProgress', 'arrival')->set('progressIds', array_map(strval(...), $ids))->set('actionDate', $on)->call('recordArrival')->assertHasNoErrors();

        $arrive([$agus], '2026-10-20')->assertSee('3 still to arrive');
        $page->call('startProgress', 'handover')->assertSet('progressIds', [(string) $agus])->set('actionDate', '2026-10-19')->call('handOver')->assertHasErrors('actionDate')
            ->set('actionDate', '2026-10-22')->call('handOver')->assertHasNoErrors();
        $this->assertSame(['handed_over', false], [$batch->fresh()->status, $batch->fresh()->isDone()]);

        // The next one a month later, while the first already has their PLKS
        Livewire::test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'plks'])->set("entries.{$agus}", 'EP900516228180525F01')->set('actionDate', '2026-11-10')->set("permitExpiry.{$agus}", '2027-11-09')
            ->call('submit')->assertHasNoErrors();
        $this->assertSame('handed_over', $batch->fresh()->status);
        $page = Livewire::test(BatchShow::class, ['batch' => $batch->fresh()])->assertSee('3 still to arrive');
        $arrive([$budi, $citra], '2026-11-20')->assertSee('1 still to arrive');
        $this->assertSame('2 workers arrived on 20 Nov 2026: 3 of 4 so far, 1 still to arrive.', $batch->logs()->first()->remarks);
        $page->call('startProgress', 'handover')->set('progressIds', [(string) $budi])->set('actionDate', '2026-11-21')->call('handOver')->assertHasNoErrors();

        // Each stage lists the batch while one of its workers waits there, and it keeps the first of each date
        $batch->refresh();
        $this->assertSame(['2026-10-20', '2026-10-22'], [$batch->arrived_at->toDateString(), $batch->handed_over_at->toDateString()]);
        $this->assertEquals(['submitted' => 0, 'visa_approved' => 1, 'arrived' => 1, 'handed_over' => 1], VdrBatch::stageCounts());

        // A Handover Letter for each date, with that date's workers alone
        $page->assertSee(route('vdr.batches.letter', [$batch, 'handover', 'part' => '2026-10-22']));
        $this->get(route('vdr.batches.letter', [$batch, 'handover', 'part' => '2026-10-22']))->assertOk()->assertSee('Agus')->assertDontSee('Budi');
        $this->get(route('vdr.batches.letter', [$batch, 'handover']))->assertOk()->assertSee('Budi')->assertDontSee('Agus');
        $this->get(route('vdr.batches.letter', [$batch, 'handover', 'part' => '2026-10-23']))->assertNotFound();

        // Dedi never comes; the batch ends with the last PLKS
        $page->call('startPtm', $dedi)->call('recordArrival')->assertHasNoErrors()
            ->call('startProgress', 'handover')->set('actionDate', '2026-11-22')->call('handOver')->assertHasNoErrors();
        $this->assertSame('handed_over', $batch->fresh()->status);
        Livewire::test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'plks'])->set('entries', [$budi => 'EP900516228180525F02', $citra => 'EP900516228180525F03'])
            ->set('permitExpiry', [$budi => '2027-11-24', $citra => '2027-11-24'])->set('actionDate', '2026-10-21')->call('submit')->assertHasErrors('actionDate')
            ->set('actionDate', '2026-11-25')->call('submit')->assertHasNoErrors();
        $batch->refresh();
        $this->assertSame(['completed', '2026-11-30', true], [$batch->status, $batch->completed_at->toDateString(), $batch->isDone()]);
        $this->assertSame(['2026-10-22', '2026-11-21', '2026-11-22'], Worker::orderBy('name')->get()->map(fn (Worker $worker) => $worker->employments()->sole()->started_at->toDateString())->all());

        // The PLKS dates shown are the workers' own, whenever the batch was complete
        Livewire::withQueryParams(['tab' => 'details'])->test(BatchShow::class, ['batch' => $batch])->assertSeeInOrder(['PLKS issued', '10 Nov 2026 to 25 Nov 2026 · 3 of 4']);
    }

    public function test_an_outsource_batch_goes_from_evisa_to_plks_without_a_calling_visa_and_each_contract_starts_at_its_handover(): void
    {
        $workorder = $this->workorder();
        $workorder->update(['worker_type' => 'outsource']);
        $batch = $this->batch('submitted', ['Agus', 'Budi'], ['fwcms_submitted_at' => '2026-10-01'], $workorder);
        [$agus, $budi] = $batch->workers->modelKeys();

        $page = Livewire::test(BatchShow::class, ['batch' => $batch])->assertSee('Next: Record eVisa')
            ->call('startProgress', 'visa')->set('evisaIds', [(string) $agus, (string) $budi])->set('actionDate', '2026-10-02')->call('recordEvisa')->assertHasNoErrors()
            ->call('startEvisa')->set('evisaStep', 'printed')->set('evisaIds', [(string) $agus, (string) $budi])->set('actionDate', '2026-10-08')->call('recordEvisa')->assertHasNoErrors();
        $this->assertSame([$batch->id], VdrBatch::atStage('visa_approved')->pluck('id')->all());
        foreach ([[$agus, '2026-10-20', '2026-10-22'], [$budi, '2026-11-15', '2026-11-18']] as [$id, $arrived, $handedOver]) {
            $page->call('startProgress', 'arrival')->set('progressIds', [(string) $id])->set('actionDate', $arrived)->call('recordArrival')->assertHasNoErrors()
                ->call('startProgress', 'contract')->assertSet('progressIds', [(string) $id])->set('actionDate', $handedOver)->call('generateContract')->assertHasNoErrors()
                ->call('startProgress', 'handover')->set('actionDate', $handedOver)->call('handOver')->assertHasNoErrors();
        }

        $this->assertSame([['2026-10-22', '2027-10-21'], ['2026-11-18', '2027-11-17']],
            WorkerContract::orderBy('starts_at')->get()->map(fn ($contract) => [$contract->starts_at->toDateString(), $contract->ends_at->toDateString()])->all());
        $this->assertCount(2, $batch->fresh()->letterParts('contract'));
        $page->assertSee(route('vdr.batches.letter', [$batch, 'contract', 'part' => '20261118-12-final']));

        // Just handed over, their permits still being made: neither is due for renewal, until the batch's PLKS says otherwise
        $this->assertSame(0, OutsourceRenewal::dueWorkers()->count());
        Livewire::test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'plks'])->set('entries', [$agus => 'EP900516228180525F01', $budi => 'EP900516228180525F02'])
            ->set('permitExpiry', [$agus => '2026-12-15', $budi => '2027-11-19'])->set('actionDate', '2026-11-20')->call('submit')->assertHasNoErrors();
        $this->assertSame('completed', $batch->fresh()->status);
        $this->assertSame(['Agus'], OutsourceRenewal::dueWorkers()->pluck('name')->all());
        $this->assertSame([0, 0], [$batch->workers()->whereNotNull('cv_receipt_no')->count(), $batch->workers()->whereNotNull('cv_printed_at')->count()]);
    }

    public function test_an_outsource_worker_who_leaves_before_the_handover_does_not_keep_the_batch_open(): void
    {
        $workorder = $this->workorder();
        $workorder->update(['worker_type' => 'outsource']);
        $batch = $this->batch('arrived', ['Agus', 'Budi'], ['fwcms_submitted_at' => '2026-10-01', 'visa_approved_at' => '2026-10-08', 'arrived_at' => '2026-10-20'], $workorder);
        [$agus, $budi] = $batch->workers->modelKeys();
        $batch->workers()->update(['evisa_submitted_at' => '2026-10-02', 'evisa_printed_at' => '2026-10-08', 'entry_date' => '2026-10-20']);
        $page = Livewire::test(BatchShow::class, ['batch' => $batch->fresh()])
            ->call('startProgress', 'contract')->set('progressIds', [(string) $budi])->set('contractMonths', '6')->call('generateContract')->assertHasNoErrors()
            ->call('startProgress', 'contract')->call('generateContract')->assertHasNoErrors();

        // Their contracts are of different lengths: the handover says whose ends when
        $page->call('startProgress', 'handover')->set('actionDate', '2026-10-22')->assertSeeInOrder(['Contracts from 22 Oct 2026', '6 months, to 21 Apr 2027: Budi', '1 year, to 21 Oct 2027: Agus']);

        // Budi leaves: his arrival and his contract are taken back, and he can be PTM
        $page->assertSee('Undo arrival and contract')->call('undoArrival', $budi)->assertHasNoErrors();
        $worker = $batch->workers()->find($budi);
        $this->assertSame([null, false, null], [$worker->entry_date, $worker->hasContract(), $worker->contract_months]);
        $this->assertSame('Arrival undone: Budi is still to arrive. The contract made for them is taken back.', $batch->logs()->first()->remarks);
        $this->assertSame([['Agus']], $batch->fresh()->letterParts('contract')->map(fn (array $paper) => $paper['workers']->pluck('name')->all())->values()->all());

        $page->call('startPtm', $budi)->call('recordArrival')->assertHasNoErrors()->call('startProgress', 'handover')->set('actionDate', '2026-10-22')->call('handOver')->assertHasNoErrors();
        Livewire::test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'plks'])->set("entries.{$agus}", 'EP900516228180525F01')->set("permitExpiry.{$agus}", '2027-11-19')->set('actionDate', '2026-11-20')
            ->call('submit')->assertHasNoErrors();
        $this->assertSame(['completed', true, 1], [$batch->fresh()->status, $batch->fresh()->isDone(), WorkerContract::count()]);
    }

    public function test_an_outsource_worker_on_a_calling_visa_needs_no_evisa_and_the_log_counts_whoever_has_a_visa(): void
    {
        $workorder = $this->workorder();
        $workorder->update(['worker_type' => 'outsource']);
        $batch = $this->batch('submitted', ['Agus', 'Budi', 'Citra', 'Dedi'], ['fwcms_submitted_at' => '2026-10-01'], $workorder);
        [$agus, $budi, $citra, $dedi] = $batch->workers->modelKeys();
        $said = fn () => $batch->logs()->first()->remarks;
        Livewire::test(BatchShow::class, ['batch' => $batch])->assertSee('If FWCMS reject the batch, record that instead.');

        Livewire::test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'calling-visa'])->set("entries.{$citra}", '26CV001')->set('actionDate', '2026-10-05')->call('submit')->assertHasNoErrors();
        $this->assertSame('Calling Visa approved. CVs printed for 1 worker: 1 of 4 has a visa so far.', $said());
        $this->assertSame('Calling Visa recorded for 1 worker. 3 still wait for a visa: record them once printed.', session('toast'));

        // The window opens on what those without a visa wait for
        $record = fn (string $step, array $ids, string $on) => Livewire::test(BatchShow::class, ['batch' => $batch->fresh()])->assertSee('If FWCMS refuse a worker, record them as PTM')->assertDontSee('If FWCMS reject the batch')
            ->call('startEvisa')->assertSet('evisaStep', $step)->set('evisaIds', array_map(strval(...), $ids))->set('actionDate', $on)->call('recordEvisa')->assertHasNoErrors();
        $record('submitted', [$agus, $budi, $dedi], '2026-10-06');
        $this->assertSame('eVisas submitted: all of them now.', $said());
        $record('printed', [$agus], '2026-10-08');
        $this->assertSame('eVisas printed for 1 worker: 2 of 4 have a visa so far.', $said());

        // One who will not come is not waited for
        Livewire::test(BatchShow::class, ['batch' => $batch->fresh()])->call('startPtm', $dedi)->call('recordArrival')->assertHasNoErrors();
        $record('printed', [$budi], '2026-10-09');
        $this->assertSame('eVisas printed for 1 worker: all have a visa now.', $said());
    }

    public function test_a_contract_is_dated_the_day_the_last_of_its_workers_got_theirs(): void
    {
        $workorder = $this->workorder();
        $workorder->update(['worker_type' => 'outsource']);
        $batch = $this->batch('visa_approved', ['Agus', 'Budi'], ['fwcms_submitted_at' => '2026-09-20', 'visa_approved_at' => '2026-09-25'], $workorder);
        $batch->workers()->update(['evisa_submitted_at' => '2026-09-21', 'evisa_printed_at' => '2026-09-25']);

        foreach ($batch->workers->modelKeys() as $i => $id) {
            $this->travelTo(['2026-10-01 10:00', '2026-10-08 10:00'][$i]);
            Livewire::test(BatchShow::class, ['batch' => $batch->fresh()])
                ->call('startProgress', 'arrival')->set('progressIds', [(string) $id])->call('recordArrival')->assertHasNoErrors()
                ->call('startProgress', 'contract')->set('actionDate', '2026-10-10')->call('generateContract')->assertHasNoErrors();
        }

        // One paper, as both are planned for the same period: not dated before Budi arrived
        $this->get(route('vdr.batches.letter', [$batch, 'contract']))->assertOk()->assertSeeInOrder(['08 October 2026', 'Agus', 'Budi'])->assertDontSee('01 October 2026');
        Livewire::withQueryParams(['tab' => 'details'])->test(BatchShow::class, ['batch' => $batch->fresh()])->assertSee('Generated 08 Oct 2026');
    }

    public function test_an_arrival_or_ptm_recorded_by_mistake_is_undone_until_the_worker_has_moved_on(): void
    {
        $batch = $this->batch('visa_approved', ['Agus', 'Budi'], ['visa_approved_at' => '2026-11-10']);
        [$agus, $budi] = $batch->workers->modelKeys();
        $batch->workers()->update(['cv_printed_at' => '2026-11-10']);
        $page = Livewire::test(BatchShow::class, ['batch' => $batch->fresh()])
            ->call('startProgress', 'arrival')->set('progressIds', [(string) $agus])->set('actionDate', '2026-11-20')->call('recordArrival')
            ->call('startPtm', $budi)->call('recordArrival')->assertSee(['Undo PTM', 'Undo arrival']);

        $page->call('undoArrival', $agus)->assertHasNoErrors();
        $this->assertSame(['visa_approved', null], [$batch->fresh()->status, $batch->fresh()->arrived_at]);
        $page->call('undoPtm', $budi)->assertHasNoErrors();
        $this->assertSame(['PTM undone: Budi is still to arrive.', 2], [$batch->logs()->first()->remarks, $batch->fresh()->arrivalWaiting()->count()]);

        // Handed over: too late, as they are in Labour
        $page->call('startProgress', 'arrival')->set('progressIds', [(string) $agus])->call('recordArrival')->call('startProgress', 'handover')->call('handOver')->assertHasNoErrors();
        $page->call('undoArrival', $agus)->assertStatus(400);
        $viewOnly = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['vdr'], 'view_only_modules' => ['vdr']]);
        foreach ([['undoPtm', $budi], ['startPtm', $budi], ['recordArrival']] as $call) {
            Livewire::actingAs($viewOnly)->test(BatchShow::class, ['batch' => $batch->fresh()])->call(...$call)->assertForbidden();
        }
    }

    public function test_a_step_is_refused_for_a_worker_a_colleague_has_recorded_meanwhile(): void
    {
        $batch = $this->batch('visa_approved', ['Agus', 'Budi'], ['visa_approved_at' => '2026-11-10']);
        [$agus] = $batch->workers->modelKeys();
        $batch->workers()->update(['cv_printed_at' => '2026-11-10']);
        $open = VdrBatch::with('workers')->find($batch->id);

        $batch->fresh()->recordArrival($this->staff, now()->subDay()->startOfDay(), [$agus]);

        $this->assertThrows(fn () => $open->recordArrival($this->staff, today(), [$agus]), HttpException::class);
        $this->assertSame('2026-11-29', $batch->workers()->find($agus)->entry_date->toDateString());
    }

    public function test_a_window_left_open_says_so_once_a_colleague_has_recorded_its_last_workers(): void
    {
        $batch = $this->batch('visa_approved', ['Agus', 'Budi'], ['visa_approved_at' => '2026-11-10']);
        [$agus, $budi] = $batch->workers->modelKeys();
        $batch->workers()->update(['cv_printed_at' => '2026-11-10', 'evisa_submitted_at' => '2026-11-10', 'entry_date' => '2026-11-12']);
        $handover = Livewire::test(BatchShow::class, ['batch' => $batch->fresh()])->call('startProgress', 'handover');
        $evisa = Livewire::test(BatchShow::class, ['batch' => $batch->fresh()])->call('startEvisa')->set('evisaIds', [(string) $agus]);
        $window = fn ($page, string $name): string => str($page->html())->after("data-modal=\"{$name}\"")->before('</dialog>')->toString();
        $this->assertStringContainsString('Hand workers over to', $window($handover, 'batch-handover'));

        $colleague = $batch->fresh();
        $colleague->recordEvisa($this->staff, 'printed', [$agus], today());
        $evisa->call('recordEvisa')->assertHasErrors('evisaIds.0');
        $this->assertSame('A worker ticked has moved on since. Close this and try again.', $evisa->errors()->first('evisaIds.0'));
        $this->assertStringContainsString('Record eVisa for batch', $window($evisa, 'batch-evisa'));
        $colleague->recordEvisa($this->staff, 'printed', [$budi], today());
        $colleague->handOver($this->staff, today(), [$agus, $budi]);

        $this->assertStringContainsString('Already recorded', $window($handover->call('handOver')->assertHasErrors('progressIds.0'), 'batch-handover'));
        $this->assertStringContainsString('Already recorded', $window($evisa->call('recordEvisa')->assertHasErrors('evisaIds.0'), 'batch-evisa'));
        $this->assertSame(2, Worker::count());
    }

    public function test_a_shared_reference_or_receipt_is_copied_to_the_workers_below_and_a_permit_no_never(): void
    {
        $batch = $this->batch('submitted', ['Agus', 'Budi', 'Citra'], ['fwcms_submitted_at' => '2026-11-10']);
        [$agus, $budi, $citra] = $batch->workers->modelKeys();

        Livewire::test(RecordStage::class, ['batch' => $batch, 'stage' => 'calling-visa'])
            ->set("entries.{$agus}", '26CV001')->set("entries.{$budi}", '26CV002')->call('copyDown', $budi)
            ->assertSet("entries.{$agus}", '26CV001')->assertSet("entries.{$citra}", '26CV002')
            ->call('copyDown', 0)->assertStatus(400);
        // Agus recorded by someone else meanwhile: what is filled in for him still goes to the others
        [$first, $second, $third] = array_map(fn () => Livewire::test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'calling-visa'])->set("entries.{$agus}", '26CV001'), range(1, 3));
        $second->call('submit')->assertHasNoErrors();
        $first->call('copyDown', $agus)->assertSet("entries.{$budi}", '26CV001')->call('submit')->assertHasNoErrors();
        $this->assertSame(['26CV001'], $batch->workers()->distinct()->pluck('cv_receipt_no')->all());
        $third->call('copyDown', $agus)->assertRedirect(route('vdr.batches.show', $batch));
        $this->assertSame('Nothing saved: someone else has just changed the batch, and no worker waits for this step any more.', session('toast'));

        $batch->update(['status' => 'handed_over']);
        foreach ($batch->workers()->get() as $worker) {
            $labour = Worker::create(['name' => $worker->name, 'passport_no' => $worker->passport_no, 'nationality' => 'Indonesia', 'contractor_id' => $batch->workorder->contractor_id, 'status' => 'active', 'type' => 'normal']);
            $worker->update(['entry_date' => '2026-11-12', 'handed_over_at' => '2026-11-15', 'worker_id' => $labour->id]);
        }
        Livewire::test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'plks'])->assertDontSee('to the workers below')->call('copyDown', $agus)->assertStatus(400);
    }

    public function test_a_permit_no_is_one_workers_own_and_what_someone_else_recorded_meanwhile_stands(): void
    {
        $batch = $this->batch('arrived', ['Agus', 'Budi', 'Citra'], ['fwcms_submitted_at' => '2026-10-01', 'visa_approved_at' => '2026-10-10', 'arrived_at' => '2026-10-20']);
        $batch->workers()->update(['cv_printed_at' => '2026-10-10', 'entry_date' => '2026-10-20']);
        [$agus, $budi, $citra] = $batch->workers->modelKeys();
        $batch->handOver($this->staff, today()->subMonth(), [$agus, $budi, $citra]);
        Worker::where('name', 'Budi')->update(['permit_no' => 'EP900516228180525F02']); // recorded in Labour already
        $batch->workorder->contractor->workerRecords()->create(['name' => 'Dedi', 'passport_no' => 'C7000000', 'nationality' => 'Indonesia', 'permit_no' => 'EP900516228180525F09']);
        $form = fn () => Livewire::test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'plks']);

        $form()->assertSet("entries.{$budi}", 'EP900516228180525F02')
            ->set("entries.{$agus}", 'EP900516228180525F09')->call('submit')->assertHasErrors(["entries.{$agus}" => 'unique'])->assertSee('Another worker has this permit no.')
            ->set("entries.{$agus}", 'EP001')->call('submit')->assertHasErrors(["entries.{$agus}" => 'regex'])->assertHasNoErrors("entries.{$budi}");

        // Two people record the same PLKS: the second one's other workers are saved, and they are told of the first
        [$second, $third] = [$form(), $form()];
        $second->set("entries.{$agus}", 'ep900516228180525f01');
        $third->set("entries.{$agus}", 'EP900516228180525F01')->set("entries.{$budi}", '');
        $form()->set("entries.{$agus}", 'EP900516228180525F01')->set("entries.{$budi}", '')->call('submit')->assertHasNoErrors();
        $third->call('submit')->assertHasErrors('entries')->assertSee('Nothing saved. 1 worker filled in here was left out: someone else has just recorded them.');
        // Refused first for Budi's date, it still tells of Agus once it is saved
        $second->set("permitExpiry.{$budi}", '')->call('submit')->assertHasErrors(["permitExpiry.{$budi}" => 'required']);
        $second->set("permitExpiry.{$budi}", today()->addYear()->subDay()->toDateString())->call('submit')->assertHasNoErrors();
        $this->assertSame('PLKS recorded for 1 worker. 1 worker filled in here was left out: someone else has just recorded them. 1 not issued yet: record it once issued.', session('toast'));
        $this->assertSame(['Agus' => 'EP900516228180525F01', 'Budi' => 'EP900516228180525F02', 'Citra' => null],
            $batch->fresh()->workers->mapWithKeys(fn ($worker) => [$worker->name => $worker->labourWorker->permit_no])->all());

        // Now and then one still comes with an old sticker no.
        $form()->set("entries.{$citra}", 'PF123456')->call('submit')->assertHasErrors(["entries.{$citra}" => 'regex'])->assertSee('or be an old sticker no.: PF, then 7 digits.')
            ->set("entries.{$citra}", 'pf1234567')->call('submit')->assertHasNoErrors();
        $this->assertSame(['PF1234567', 'completed'], [$batch->workers()->find($citra)->labourWorker->permit_no, $batch->fresh()->status]);
    }

    public function test_a_worker_handed_over_while_their_plks_is_being_recorded_is_filled_in_like_the_others(): void
    {
        $batch = $this->batch('arrived', ['Agus', 'Budi'], ['fwcms_submitted_at' => '2026-10-01', 'visa_approved_at' => '2026-10-10', 'arrived_at' => '2026-10-20']);
        $batch->workers()->update(['cv_printed_at' => '2026-10-10', 'entry_date' => '2026-10-20']);
        [$agus, $budi] = $batch->workers->modelKeys();
        $batch->handOver($this->staff, today()->subWeek(), [$agus]);
        $form = Livewire::test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'plks'])->assertDontSee('Budi');

        // Listed from the next time it is saved, with a year as their permit's length too
        $batch->fresh()->handOver($this->staff, today()->subDay(), [$budi]);
        $form->call('submit')->assertHasErrors('entries')->assertSee('Budi')->assertSet("permitExpiry.{$budi}", today()->addYear()->subDay()->toDateString())
            ->set("entries.{$budi}", 'EP900516228180525F02')->call('submit')->assertHasNoErrors();
        $this->assertSame([null, 'EP900516228180525F02'], $batch->fresh()->workers->map(fn ($worker) => $worker->labourWorker->permit_no)->all());
    }

    public function test_a_visa_recorded_wrongly_is_undone_until_its_worker_arrives(): void
    {
        $batch = $this->batch('submitted', ['Agus', 'Budi', 'Citra'], ['fwcms_submitted_at' => '2026-10-01']);
        [$agus, $budi, $citra] = $batch->workers->modelKeys();
        $visa = fn (int $id, string $receipt, string $on) => Livewire::test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'calling-visa'])
            ->set("entries.{$id}", $receipt)->set('actionDate', $on)->call('submit')->assertHasNoErrors();
        $page = fn () => Livewire::test(BatchShow::class, ['batch' => $batch->fresh()]);
        $standing = fn () => [$batch->fresh()->status, $batch->fresh()->visa_approved_at?->toDateString()];

        // Recorded for the wrong worker: the only visa, so the batch waits for its first one again
        $visa($citra, '26CV001', '2026-10-10');
        $page()->assertSee('Undo Calling Visa')->call('undoVisa', $citra, 'cv')->assertHasNoErrors();
        $this->assertSame(['submitted', null], $standing());
        $this->assertSame('Calling Visa of Citra undone, to be recorded again.', $batch->logs()->first()->remarks);
        $this->assertSame([null, null], [$batch->workers()->find($citra)->cv_receipt_no, $batch->workers()->find($citra)->cv_printed_at]);
        $page()->assertDontSee('Undo Calling Visa')->call('undoVisa', $citra, 'cv')->assertStatus(400);

        // Keyed in late, under the day it was keyed in: Budi came before that, and it stops no one
        $visa($agus, '26CV001', '2026-10-10');
        $visa($budi, '26CV002', '2026-11-30');
        $page()->call('startProgress', 'arrival')->set('progressIds', [(string) $budi])->set('actionDate', '2026-10-09')->call('recordArrival')->assertHasErrors('actionDate')
            ->assertSee('The batch\'s first visa was printed on 10 Oct 2026. If that date is wrong, undo that worker\'s visa and record it again.')
            ->set('actionDate', '2026-11-20')->call('recordArrival')->assertHasNoErrors()
            ->call('undoVisa', $budi, 'cv')->assertStatus(400); // here now

        // The first visa's own date was wrong: the batch's is the next one until it is recorded again
        $page()->call('undoVisa', $agus, 'cv')->assertHasNoErrors();
        $this->assertSame(['arrived', '2026-11-30'], $standing());

        // An eVisa too, once submitted
        $page()->call('startEvisa')->set('evisaIds', [(string) $citra])->set('actionDate', '2026-11-01')->call('recordEvisa')->assertHasNoErrors()
            ->assertSee('Undo eVisa')->call('undoVisa', $citra, 'evisa')->assertHasNoErrors()->assertDontSee('Undo eVisa');
        $this->assertNull($batch->workers()->find($citra)->evisa_submitted_at);

        $visa($agus, '26CV001', '2026-10-10');
        $viewOnly = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['vdr'], 'view_only_modules' => ['vdr']]);
        Livewire::actingAs($viewOnly)->test(BatchShow::class, ['batch' => $batch->fresh()])->assertDontSee('Undo Calling Visa')->call('undoVisa', $agus, 'cv')->assertForbidden();
    }

    /** Batches at every point of the way, one of them applied for two years ago. */
    private function batchesAlongTheWay(): VdrWorkorder
    {
        $workorder = $this->workorder('Tiang Utama');
        // Not submitted to FWCMS yet, and one FWCMS rejected
        $this->batch('approved', ['New One', 'New Two'], workorder: $workorder);
        $this->batch('rejected', ['Rejected One'], ['fwcms_submitted_at' => '2026-09-15'], $workorder);

        // Two CVs of three printed; one eVisa printed of two submitted, before its CV was
        $first = $this->batch('visa_approved', ['Agus', 'Budi', 'Citra'], ['fwcms_submitted_at' => '2026-09-15', 'visa_approved_at' => '2026-09-25'], $workorder);
        $first->workers()->whereIn('name', ['Agus', 'Budi'])->update(['cv_printed_at' => '2026-09-25']);
        $first->workers()->find($this->idOf($first, 'Agus'))->update(['evisa_submitted_at' => '2026-10-01', 'evisa_printed_at' => '2026-10-06']);
        $first->workers()->find($this->idOf($first, 'Citra'))->update(['evisa_submitted_at' => '2026-11-20']);

        // Handed over: one PLKS of two printed, and one worker who did not turn up
        $second = $this->batch('handed_over', ['Dedi', 'Eko', 'Fajar'], ['fwcms_submitted_at' => '2026-09-30', 'handed_over_at' => '2026-11-25'], $workorder);
        $second->workers->each->update(['cv_printed_at' => '2026-10-10']);
        $second->workers()->find($this->idOf($second, 'Fajar'))->update(['is_ptm' => true]);
        foreach (['Dedi', 'Eko'] as $name) {
            $labour = Worker::create(['name' => $name, 'passport_no' => "P{$name}", 'nationality' => 'Indonesia', 'contractor_id' => $workorder->contractor_id, 'status' => 'active', 'type' => 'normal']);
            $second->workers()->find($this->idOf($second, $name))->update(['worker_id' => $labour->id, 'entry_date' => '2026-11-20', 'handed_over_at' => '2026-11-25', 'plks_printed_at' => $name === 'Dedi' ? '2026-11-28' : null]);
        }

        // Long ago, and never printed
        $this->batch('submitted', ['Old One'], ['submitted_at' => '2024-05-01', 'fwcms_submitted_at' => '2024-05-20'], $workorder);

        return $workorder;
    }

    public function test_the_summary_counts_what_is_processed_printed_and_not_printed_and_the_days_each_date_took(): void
    {
        $this->batchesAlongTheWay();

        $progress = new VdrProgress;
        $this->assertEquals([
            'total' => 8, 'left_out' => 1, 'everyone' => 9, 'waiting' => 2, 'cv_not_processed' => 2, 'cv_processed' => 6, 'cv_printed' => 5, 'cv_waiting' => 1,
            'evisa_processed' => 2, 'evisa_printed' => 1, 'evisa_waiting' => 1, 'plks_processed' => 2, 'plks_printed' => 1, 'plks_waiting' => 1,
        ], $progress->figures());

        $rows = fn (string $step) => $progress->byDate($step)->map(fn (object $row) => [$row->date->toDateString(), $row->submitted, $row->processed, $row->printed, $row->waiting, $row->days, $row->age])->all();
        // Still waiting: counted to today. All printed: to the last print. The rejected worker was submitted, not processed.
        $this->assertSame([['2026-09-15', 4, 3, 2, 1, 76, 'urgent'], ['2026-09-30', 3, 3, 3, 0, 10, null]], $rows('cv'));
        $this->assertSame([['2026-11-20', 1, 1, 0, 1, 10, 'attention'], ['2026-10-01', 1, 1, 1, 0, 5, null]], $rows('evisa'));
        $this->assertSame([['2026-11-25', 2, 2, 1, 1, 5, 'normal']], $rows('plks'));
        $this->assertSame(['normal', 'attention', 'attention', 'urgent'], array_map(VdrProgress::age(...), [7, 8, 14, 15]));

        // A year of its own, and all time
        $this->assertSame([1, 1], [(new VdrProgress('2024'))->figures()['cv_waiting'], $progress->waitingOutside()]);
        $this->assertSame([2, 0], [(new VdrProgress('all'))->figures()['cv_waiting'], (new VdrProgress('all'))->waitingOutside()]);
        $this->assertSame(['recent', 2026, 2025, 2024, 'all'], array_keys(VdrProgress::periods()));

        Livewire::test(Dashboard::class)->assertSee('Batches in progress')->assertDontSee('CV Processed by Date Submission')
            ->set('tab', 'summary')
            ->assertSeeInOrder(['1 worker from outside this period is still waiting', 'Total workers', '8', 'CV processed', '6', 'CV printed', '5', 'CV not printed', '1', 'CV not processed', '2', 'eVisa processed', '2'])
            ->assertSeeInOrder(['CV Processed by Date Submission', '15 Sep 2026', '76 days', '30 Sep 2026', '10 days', 'Total', 'eVisa Processed by Date Submission', 'Submission JIM (PLKS)', '25 Nov 2026', '5 days'])
            ->assertSee(route('vdr.dashboard', ['tab' => 'details', 'show' => 'cv_waiting', 'on' => '2026-09-15']))
            ->set('period', '2024')->assertSee('20 May 2024')->assertDontSee('15 Sep 2026');
    }

    public function test_summary_by_details_lists_the_workers_a_figure_counts_and_exports_them(): void
    {
        $workorder = $this->batchesAlongTheWay();
        $this->batch('approved', ['Someone Else'], ['submitted_at' => '2026-10-01'], $this->workorder('Mmiit Resources'));
        $page = Livewire::withQueryParams(['tab' => 'details'])->test(Dashboard::class);
        $names = fn () => $page->instance()->workers->pluck('name')->sort()->values()->all();

        $this->assertCount(10, $names());
        $page->set('search', 'tiang')->assertSee($workorder->workorder_no);
        $this->assertCount(9, $names());
        foreach (['cv_waiting' => ['Citra'], 'evisa_processed' => ['Agus', 'Citra'], 'plks_waiting' => ['Eko'], 'cv_not_processed' => ['New One', 'New Two'], 'waiting' => ['Citra', 'Eko']] as $show => $expected) {
            $page->set('show', $show);
            $this->assertSame($expected, $names(), $show);
        }
        $page->call('clearFilters')->set('show', 'cv_printed')->set('on', '2026-09-30');
        $this->assertSame(['Dedi', 'Eko', 'Fajar'], $names());
        $page->assertSee('3 workers: CV printed, submitted on 30 Sep 2026.');

        // One date's workers no longer apply to another choice, and a made-up link shows everyone
        $page->set('show', 'cv_waiting')->assertSet('on', '')->assertSee('76 days');
        $page->set('on', 'yesterday')->assertSet('on', '')->set('show', 'nonsense')->assertSet('show', '')->set('period', '1999')->assertSet('period', 'recent');

        $page->set('show', 'cv_waiting')->call('exportDetails')->assertFileDownloaded('vdr-summary-by-details-2026-11-30.csv');
        ob_start();
        $page->instance()->exportDetails()->sendContent();
        $lines = array_values(array_filter(explode("\n", ob_get_clean())));
        $this->assertStringStartsWith("\xEF\xBB\xBFNo.,", $lines[0]);
        $this->assertCount(2, $lines);
        $row = array_combine(str_getcsv($lines[0], escape: ''), str_getcsv($lines[1], escape: ''));
        $this->assertSame([$workorder->workorder_no, 'Tiang Utama', 'Citra', '2026-09-15', '', '76', '2026-11-20', '10'],
            [$row['Workorder no.'], $row['Contractor'], $row['Worker'], $row['CV submitted'], $row['CV printed'], $row['CV count day'], $row['eVisa submitted'], $row['eVisa count day']]);
        $this->assertStringContainsString('VDR summary by details: 1 worker (CSV), Last 12 months, CV not printed', ActivityLog::where('action', 'exported')->latest('id')->first()->description);
    }

    public function test_the_quota_tabs_add_up_the_valid_quotas_of_clab_and_of_the_contractors(): void
    {
        $workorder = $this->workorder('Tiang Utama', approved: 10);
        $quota = fn (string $no, int $approved, string $expires) => VdrQuota::create(['kind' => 'clab', 'type' => 'clab', 'approval_no' => $no, 'approved_count' => $approved, 'approved_at' => '2026-01-01', 'expires_at' => $expires]);
        $valid = $quota('KDN-VALID', 50, '2027-01-31');
        $quota('KDN-EXPIRED', 500, '2026-11-29');
        $this->batch('submitted', ['Agus', 'Budi'], ['fwcms_submitted_at' => '2026-11-01', 'clab_quota_id' => $valid->id], $workorder);

        $this->assertSame(['quotas' => 1, 'total' => 50, 'used' => 2, 'balance' => 48], VdrQuota::totals('clab'));
        $this->assertSame(['quotas' => 1, 'total' => 10, 'used' => 2, 'balance' => 8], VdrQuota::totals('client'));

        Livewire::test(Dashboard::class)->set('tab', 'quota-clab')
            ->assertSeeInOrder(['Total quota', '50', 'Used', '2', 'Balance', '48', 'KDN-VALID', 'Any contractor'])->assertDontSee('KDN-EXPIRED')
            ->set('tab', 'quota-majikan')
            ->assertSeeInOrder(['Total quota', '10', 'Used', '2', 'Balance', '8', $workorder->quota->approval_no, 'Tiang Utama'])->assertDontSee('KDN-VALID')
            ->set('tab', 'made-up')->assertSet('tab', 'overview');
    }
}
