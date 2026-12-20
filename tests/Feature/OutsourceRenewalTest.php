<?php

namespace Tests\Feature;

use App\Livewire\Notifications\Index as Notifications;
use App\Livewire\OutsourceRenewals\Contracts;
use App\Livewire\OutsourceRenewals\Create;
use App\Livewire\OutsourceRenewals\Index;
use App\Livewire\OutsourceRenewals\RecordEpassResult;
use App\Livewire\OutsourceRenewals\Show;
use App\Livewire\Renewals\Dashboard as RenewalDashboard;
use App\Models\ArrivalBatch;
use App\Models\Contractor;
use App\Models\OutsourceRenewal;
use App\Models\OutsourceRenewalWorker;
use App\Models\PaymentRequest;
use App\Models\PermitRenewal;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class OutsourceRenewalTest extends TestCase
{
    use RefreshDatabase;

    private function contractor(string $name): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create([
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => $name, 'ssm_no' => "S{$n}",
            'cidb_grade' => 'G4', 'cidb_expires_at' => today()->addYear(), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'Encik Izzat', 'phone' => '0123456789', 'email' => 'office@example.com', 'workers' => 0, 'status' => 'active',
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01',
        ]);
    }

    private function staff(): User
    {
        return User::factory()->create(['name' => 'Nurul Nadia', 'role' => User::ROLE_STAFF]);
    }

    /** A staff member holding a position in the approval chains (User::POSITIONS). */
    private function holding(string $position, string $name): User
    {
        return User::factory()->create(['name' => $name, 'role' => User::ROLE_STAFF, 'position' => $position]);
    }

    /** An active outsource worker placed with $contractor, whose permit expires $permitDays days from today, of the first arrival batch. */
    private function worker(Contractor $contractor, string $name, int $permitDays, array $attributes = []): Worker
    {
        static $n = 0;
        $n++;

        return $contractor->workerRecords()->create(array_merge([
            'name' => $name, 'passport_no' => "BD{$n}", 'nationality' => 'Bangladesh', 'type' => 'outsource', 'status' => 'active', 'substatus' => 'Hired',
            'permit_expires_at' => today()->addDays($permitDays), 'entered_at' => '2025-12-12',
        ], $attributes));
    }

    /**
     * A renewal of these workers at $status. Past the CEO's approval, every worker is at $status too, FOMEMA suitable,
     * with $workerAttributes (paid_at…).
     *
     * @param  list<Worker>  $workers
     */
    private function renewal(array $workers, string $status = 'draft', array $attributes = [], array $workerAttributes = []): OutsourceRenewal
    {
        $renewal = OutsourceRenewal::create(array_merge([
            'workorder_no' => OutsourceRenewal::nextWorkorderNo(today()), 'nationality' => $workers[0]->nationality, 'status' => $status,
            'submitted_at' => today()->subDays(30), 'created_by' => 'Nurul Nadia',
        ], $attributes));
        $renewal->addWorkers($workers);
        if (in_array($status, OutsourceRenewal::WORKER_STAGES, true)) {
            $renewal->workers()->update(['stage' => $status, 'fomema_status' => 'suitable', 'fomema_result_at' => today()->subDays(20)] + $workerAttributes);
        }

        return $renewal->refresh();
    }

    /** The renewal's line for $worker. */
    private function line(OutsourceRenewal $renewal, Worker $worker): OutsourceRenewalWorker
    {
        return $renewal->workers()->where('worker_id', $worker->id)->sole();
    }

    public function test_outsource_workers_are_numbered_into_arrival_batches_by_entry_date_and_a_new_date_takes_the_next_number(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $first = $this->worker($contractor, 'Abdul Karim', 30, ['entered_at' => '2025-12-12']);
        $second = $this->worker($contractor, 'Rahim Uddin', 30, ['entered_at' => '2026-01-20']);
        $sameDay = $this->worker($contractor, 'Jamal Hossain', 30, ['entered_at' => '2025-12-12']);
        $normal = $this->worker($contractor, 'Aung Min', 30, ['type' => 'normal', 'entered_at' => '2026-02-01']);

        $this->assertSame([1, 2, 1, null], [$first->arrival_batch_no, $second->arrival_batch_no, $sameDay->arrival_batch_no, $normal->arrival_batch_no]);

        // A worker who becomes outsource joins the batch of their entry date, a new one here
        $normal->update(['type' => 'outsource']);
        $this->assertSame(3, $normal->fresh()->arrival_batch_no);
        $this->assertSame(['2025-12-12', '2026-01-20', '2026-02-01'], ArrivalBatch::orderBy('no')->get()->map(fn (ArrivalBatch $batch) => $batch->entered_on->toDateString())->all());
    }

    public function test_a_batch_opens_with_its_workers_due_ticked_and_workers_of_two_nationalities_open_one_draft_each(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $due = $this->worker($contractor, 'Abdul Karim', 40);
        $atClab = $this->worker(Contractor::clab(), 'Rahim Uddin', -5);
        $notYetDue = $this->worker($contractor, 'Jamal Hossain', 200);
        $nepali = $this->worker($contractor, 'Ram Bahadur', 40, ['nationality' => 'Nepal']);
        $this->worker($contractor, 'Sohel Rana', 40, ['status' => 'inactive', 'substatus' => 'Runaway']);
        $inOpenRenewal = $this->worker($contractor, 'Karim Mia', 40);
        $this->renewal([$inOpenRenewal]);
        $otherBatch = $this->worker($contractor, 'Nur Islam', 60, ['entered_at' => '2026-03-01']);

        $page = Livewire::actingAs($this->staff())->withQueryParams(['batch' => 1])->test(Create::class)
            ->assertSet('batchNo', '1')
            ->assertSee('Jamal Hossain')
            ->assertDontSee('Sohel Rana')->assertDontSee('Karim Mia')->assertDontSee('Nur Islam');
        $this->assertEqualsCanonicalizing([(string) $due->id, (string) $atClab->id, (string) $nepali->id], $page->get('workerIds'));

        // A worker already in an open renewal is refused; one of another batch is found by search
        $page->set('workerIds', [...$page->get('workerIds'), (string) $inOpenRenewal->id])->call('submit')->assertHasErrors('workerIds');
        $page->set('search', 'Nur Islam')->assertSee('Nur Islam')
            ->set('workerIds', [(string) $due->id, (string) $atClab->id, (string) $nepali->id, (string) $otherBatch->id]);

        // Two nationalities: staff confirm before one draft each is opened
        $page->call('submit')->assertHasNoErrors()->assertNoRedirect();
        $this->assertSame(1, OutsourceRenewal::count());
        $page->call('submit', true)->assertRedirect(route('outsource-renewals.index', ['stage' => 'draft']));

        $opened = OutsourceRenewal::whereKeyNot($inOpenRenewal->id)->where('arrival_batch_no', 1)->get()->keyBy('nationality');
        $this->assertSame(['Bangladesh' => 3, 'Nepal' => 1], $opened->map->workers_count->sort()->reverse()->all());
        $this->assertSame(['draft', 'draft'], $opened->pluck('status')->values()->all());
        $this->assertEqualsCanonicalizing([$due->id, $atClab->id, $otherBatch->id], $opened['Bangladesh']->workers()->pluck('worker_id')->all());
        // A draft changes no worker's status yet
        $this->assertSame('Hired', $due->fresh()->substatus);
        $this->assertNotContains($notYetDue->id, OutsourceRenewal::workerIdsInOpenRenewals());
    }

    public function test_fomema_results_are_keyed_in_an_unfit_worker_appeals_once_and_one_still_unfit_is_sent_home_on_com(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $fit = $this->worker($contractor, 'Abdul Karim', 40);
        $unfit = $this->worker($contractor, 'Rahim Uddin', 40);
        $appealing = $this->worker($contractor, 'Jamal Hossain', 40);
        $renewal = $this->renewal([$fit, $unfit, $appealing]);
        [$fitLine, $unfitLine, $appealLine] = [$this->line($renewal, $fit), $this->line($renewal, $unfit), $this->line($renewal, $appealing)];
        $page = Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $renewal]);

        $page->call('startFomema', 'registered')
            ->assertSet('progressIds', [(string) $fitLine->id, (string) $appealLine->id, (string) $unfitLine->id])
            ->set('fomemaClinic', 'Klinik Mesra')->call('recordFomema')->assertHasNoErrors();
        $this->assertSame(['registered'], $renewal->workers()->distinct()->pluck('fomema_status')->all());
        $this->assertSame('Klinik Mesra', $fitLine->fresh()->fomema_clinic);

        $page->call('startFomema', 'suitable')->set('progressIds', [(string) $fitLine->id])->call('recordFomema')->assertHasNoErrors();
        $page->call('startFomema', 'unfit')->set('progressIds', [(string) $unfitLine->id, (string) $appealLine->id])->call('recordFomema')->assertHasNoErrors();
        // Only the unfit can appeal
        $page->call('startFomema', 'appealed')->assertSet('progressIds', [(string) $appealLine->id, (string) $unfitLine->id])
            ->set('progressIds', [(string) $fitLine->id])->call('recordFomema')->assertHasErrors('progressIds.0');
        $page->set('progressIds', [(string) $appealLine->id])->call('recordFomema')->assertHasNoErrors();
        $page->call('startFomema', 'unfit')->set('progressIds', [(string) $appealLine->id])->call('recordFomema')->assertHasNoErrors();

        // Unfit again after an appeal: no second appeal
        $this->assertSame('Unfit after appeal', $appealLine->fresh()->fomemaLabel());
        $page->call('startFomema', 'appealed')->assertSet('progressIds', [(string) $unfitLine->id]);

        // Sent home: COM is processed in e-CLAB; the worker leaves the renewal, Com-Unfit offered first
        $page->call('confirmRemove', $fitLine->id, true)->assertStatus(400);
        $page = Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $renewal->fresh()])
            ->call('confirmRemove', $unfitLine->id, true)
            ->assertSet('substatusAfter', OutsourceRenewal::COM_SUBSTATUS)->assertSet('statusAfter', 'inactive')
            ->call('sendHome')->assertHasNoErrors();
        $this->assertSame(['com', 'completed'], [$unfitLine->fresh()->outcome, $unfitLine->fresh()->stage]);
        $this->assertSame(['inactive', 'Com-Unfit'], [$unfit->fresh()->status, $unfit->fresh()->substatus]);
        $this->assertStringContainsString('Rahim Uddin (BD', $renewal->logs()->first()->remarks);
        $this->assertSame(2, $renewal->fresh()->workers()->whereNull('outcome')->count());
    }

    public function test_the_renewal_goes_for_approval_with_fomema_results_still_to_come_and_the_ceo_approval_sends_each_worker_on_to_fwcms(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $suitable = $this->worker($contractor, 'Abdul Karim', 40);
        $waiting = $this->worker($contractor, 'Rahim Uddin', 40, ['status' => 'inactive', 'substatus' => 'Leave With Notice']);
        $renewal = $this->renewal([$suitable, $waiting]);
        $this->line($renewal, $suitable)->update(['fomema_status' => 'suitable']);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $hou = $this->holding('hou_operation', 'Lim Siew Peng');
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $page = fn (User $user) => Livewire::actingAs($user)->test(Show::class, ['renewal' => $renewal->fresh()]);

        $page($this->staff())->call('startSend')->call('sendForApproval')->assertHasNoErrors();
        $this->assertSame(['in_approval', 'processed'], [$renewal->fresh()->status, $renewal->fresh()->approval_step]);

        $page($operation)->call('startStep')->call('completeStep');
        // Whoever processed it is its person in charge, and its workers are Renewal In-Progress, Active or Inactive as they were
        $this->assertSame(['finance_verified', 'Aida Kamaruddin'], [$renewal->fresh()->approval_step, $renewal->fresh()->person_in_charge]);
        $this->assertSame([PermitRenewal::IN_PROGRESS_SUBSTATUS, 'active'], [$suitable->fresh()->substatus, $suitable->fresh()->status]);
        $this->assertSame([PermitRenewal::IN_PROGRESS_SUBSTATUS, 'inactive'], [$waiting->fresh()->substatus, $waiting->fresh()->status]);

        $page($hou)->call('startStep')->assertForbidden();
        $page($finance)->call('completeStep');
        $page($hou)->call('completeStep');

        $request = $renewal->fresh()->approvalRequest;
        $this->assertSame(['ceo_approved', 'pending'], [$renewal->fresh()->approval_step, $request->status]);
        Livewire::actingAs($ceo)->test(Notifications::class)
            ->call('showRequest', $request->id)->assertSee($renewal->workorder_no)->assertSee('Verified by HOU Operation')
            ->call('approve')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame(['approved', null], [$renewal->status, $renewal->approval_step]);
        // Each worker goes on alone, the one still waiting for FOMEMA too: they follow once their result is in
        $this->assertSame(['approved', 'approved'], $renewal->workers()->pluck('stage')->all());
        $this->assertSame([], $renewal->pendingSteps()[0]['held']->all());
        $this->assertSame(['Rahim Uddin'], $renewal->pendingSteps()[0]['waiting']->pluck('name')->all());
        $this->assertSame("Outsource renewal {$renewal->workorder_no} approved by the CEO", $operation->unreadNotifications()->sole()->data['title']);
    }

    public function test_only_workers_fomema_found_suitable_go_to_fwcms_and_the_others_wait_or_are_put_on_hold_and_followed_up(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $ready = $this->worker($contractor, 'Abdul Karim', 40);
        $waiting = $this->worker($contractor, 'Rahim Uddin', 40);
        $held = $this->worker($contractor, 'Jamal Hossain', 40);
        $renewal = $this->renewal([$ready, $waiting, $held], 'approved');
        [$readyLine, $waitingLine, $heldLine] = [$this->line($renewal, $ready), $this->line($renewal, $waiting), $this->line($renewal, $held)];
        $waitingLine->update(['fomema_status' => 'registered']);
        $page = Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $renewal->fresh()]);

        $page->call('startProgress', 'approved')
            ->assertSet('fwcmsChoices', [$readyLine->id => 'submit', $heldLine->id => 'submit', $waitingLine->id => 'wait'])
            ->set("fwcmsChoices.{$waitingLine->id}", 'submit')->call('submitToFwcms')->assertHasErrors('fwcmsChoices');
        $this->assertSame([null], $renewal->workers()->distinct()->pluck('fwcms_submitted_at')->all());

        $page->set("fwcmsChoices.{$waitingLine->id}", 'wait')->set("fwcmsChoices.{$heldLine->id}", 'details_to_correct')
            ->call('submitToFwcms')->assertHasNoErrors();
        $this->assertSame(['submitted', 'approved', 'approved'], [$readyLine->fresh()->stage, $waitingLine->fresh()->stage, $heldLine->fresh()->stage]);
        $this->assertSame(['Details to correct', null], [$heldLine->fresh()->holdLabel(), $waitingLine->fresh()->hold_reason]);
        $this->assertSame('approved', $renewal->fresh()->status);

        $this->travel(OutsourceRenewal::HOLD_DAYS + 1)->days();
        $this->assertTrue(OutsourceRenewal::followUp('held')->whereKey($renewal->id)->exists());
        $this->assertTrue(OutsourceRenewal::followUp('fomema')->whereKey($renewal->id)->exists());

        // Its result in, the worker who waited goes; the one on hold stays until let go
        $page->call('startFomema', 'suitable')->set('progressIds', [(string) $waitingLine->id])->set('actionDate', today()->toDateString())
            ->call('recordFomema')->assertHasNoErrors();
        $page->call('startProgress', 'approved')
            ->assertSet('fwcmsChoices', [$waitingLine->id => 'submit', $heldLine->id => 'details_to_correct'])
            ->call('submitToFwcms')->assertHasNoErrors();
        $this->assertSame('submitted', $waitingLine->fresh()->stage);
        $this->assertFalse(OutsourceRenewal::followUp('fomema')->whereKey($renewal->id)->exists());
        // The renewal is at its least advanced worker's stage, the one on hold left out, until they are let go
        $this->assertSame('submitted', $renewal->fresh()->status);

        $page->call('releaseHold', $heldLine->id);
        $this->assertSame([null, null], [$heldLine->fresh()->hold_reason, $heldLine->fresh()->held_at]);
        $this->assertSame('approved', $renewal->fresh()->status);
    }

    public function test_the_lanjutan_payment_is_split_so_no_request_is_over_rm_50000_and_goes_through_operation_finance_hou_and_the_ceo(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $workers = collect(range(1, 49))->map(fn (int $i) => $this->worker($contractor, sprintf('Worker %02d', $i), 40));
        $renewal = $this->renewal($workers->all(), 'submitted');
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $hou = $this->holding('hou_operation', 'Lim Siew Peng');
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $page = fn (User $user) => Livewire::actingAs($user)->test(Show::class, ['renewal' => $renewal->fresh()]);

        $staffPage = $page($this->staff())->call('startProgress', 'submitted')
            ->assertSet('paymentPurpose', 'lanjutan')->assertSet('paymentAmount', '2055.00');
        $this->assertCount(49, $staffPage->get('progressIds'));
        $this->assertSame([24, 24, 1], $staffPage->instance()->paymentSplit);

        $staffPage->set('paymentAmount', '2080.50')->call('requestPayment')->assertHasNoErrors()->assertSet('tab', 'payments');
        $requests = PaymentRequest::orderBy('id')->get();
        $this->assertSame([24, 24, 1], $requests->pluck('workers_count')->all());
        $this->assertSame(['49932.00', '49932.00', '2080.50'], $requests->pluck('total_amount')->all());
        $this->assertSame(['checked'], $requests->pluck('approval_step')->unique()->values()->all());
        $this->assertSame(3, $requests->pluck('reference_no')->unique()->count());
        // The amount is offered again next time; a worker is never on two Lanjutan requests
        $this->assertSame(2080.5, PaymentRequest::defaultAmount('lanjutan'));
        $page($this->staff())->call('startPayment', 'lanjutan')->assertSet('progressIds', [])->call('requestPayment')->assertHasErrors('progressIds');

        $small = $requests->last();
        $page($finance)->call('startStep', $small->id)->assertForbidden();
        $page($operation)->call('startStep', $small->id)->call('completeStep');
        $page($finance)->call('startStep', $small->id)->call('completeStep');
        $page($hou)->call('startStep', $small->id)->call('completeStep');
        $this->assertSame(['in_approval', 'ceo_approved'], [$small->fresh()->status, $small->fresh()->approval_step]);

        Livewire::actingAs($ceo)->test(Notifications::class)
            ->call('showRequest', $small->fresh()->approvalRequest->id)->assertSee($small->reference_no)
            ->call('approve')->assertHasNoErrors();
        $this->assertSame('approved', $small->fresh()->status);
        $this->assertSame("Payment request {$small->reference_no} approved by the CEO", $finance->unreadNotifications()->sole()->data['title']);

        // Finance pay it and mark it paid: its worker waits for the ePass, the others don't move
        $page($operation)->call('startPaid', $small->id)->assertForbidden();
        $page($finance)->call('startPaid', $small->id)->set('actionNote', 'FPX2612001')->call('markPaid')->assertHasNoErrors();
        $this->assertSame(['paid', 'FPX2612001'], [$small->fresh()->status, $small->fresh()->payment_ref]);
        $this->assertSame(['paid'], $small->workers()->pluck('stage')->all());
        $this->assertSame(48, $renewal->workers()->where('stage', 'submitted')->count());
        $this->assertSame('submitted', $renewal->fresh()->status);
    }

    public function test_a_fomema_payment_request_is_approved_by_finance_alone_and_marked_paid_by_finance(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal([$this->worker($contractor, 'Abdul Karim', 40), $this->worker($contractor, 'Rahim Uddin', 40)]);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $page = fn (User $user) => Livewire::actingAs($user)->test(Show::class, ['renewal' => $renewal->fresh()]);

        $page($this->staff())->call('startPayment', 'fomema')->assertSet('paymentAmount', '')
            ->call('requestPayment')->assertHasErrors('paymentAmount')
            ->set('paymentAmount', '190')->call('requestPayment')->assertHasNoErrors();
        $request = PaymentRequest::sole();
        $this->assertSame(['fomema', 'finance_approved', '380.00'], [$request->purpose, $request->approval_step, $request->total_amount]);

        $page($operation)->call('startStep', $request->id)->assertForbidden();
        $page($finance)->call('startStep', $request->id)->call('completeStep')->assertHasNoErrors();
        $this->assertSame(['approved', null], [$request->fresh()->status, $request->fresh()->approval_step]);
        $this->assertNull($request->fresh()->approvalRequest);
        $this->assertSame("Payment request {$request->reference_no} approved by Finance", $finance->unreadNotifications()->sole()->data['title']);

        $page($finance)->call('startPaid', $request->id)->call('markPaid')->assertHasNoErrors();
        $this->assertSame('paid', $request->fresh()->status);
        // FOMEMA paid moves no worker on: the renewal still waits for its approval
        $this->assertSame([null], $renewal->workers()->distinct()->pluck('stage')->all());
    }

    public function test_the_epass_result_renews_the_permit_on_the_workers_record_and_each_worker_is_done_once_uploaded_to_eclab_or_kept_by_clab(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewed = $this->worker($contractor, 'Abdul Karim', 10);
        $notRenewed = $this->worker($contractor, 'Rahim Uddin', 10);
        $later = $this->worker($contractor, 'Jamal Hossain', 10);
        $atClab = $this->worker(Contractor::clab(), 'Nur Islam', 10);
        $renewal = $this->renewal([$renewed, $notRenewed, $later, $atClab], 'paid', workerAttributes: ['paid_at' => today()->subDays(3)]);
        $renewal->workers->each->markInProgress($renewal->approvalName(), 'Aida Kamaruddin');
        [$renewedLine, $notRenewedLine, $laterLine, $clabLine] = array_map(fn (Worker $w) => $this->line($renewal, $w), [$renewed, $notRenewed, $later, $atClab]);
        $staff = $this->staff();
        $newPermit = $renewed->permit_expires_at->copy()->addYearNoOverflow();

        Livewire::actingAs($staff)->test(RecordEpassResult::class, ['renewal' => $renewal])
            ->assertSet("permitExpiry.{$renewedLine->id}", $newPermit->toDateString())
            ->set("outcomes.{$notRenewedLine->id}", 'not_renewed')
            ->set("outcomes.{$laterLine->id}", 'pending')
            ->call('submit')->assertHasErrors(["outcomeNotes.{$notRenewedLine->id}" => 'required'])
            ->set("outcomeNotes.{$notRenewedLine->id}", 'Rejected by Immigration.')->set("substatusAfter.{$notRenewedLine->id}", 'Cancel Permit')
            ->call('submit')->assertHasNoErrors()->assertRedirect(route('outsource-renewals.show', $renewal));

        // Renewed: the new permit date on the worker's record, Hired again
        $this->assertSame([$newPermit->toDateString(), 'Hired'], [$renewed->fresh()->permit_expires_at->toDateString(), $renewed->fresh()->substatus]);
        $this->assertSame(['epass_received', 'renewed'], [$renewedLine->fresh()->stage, $renewedLine->fresh()->outcome]);
        // Not renewed: done, with the status chosen
        $this->assertSame(['completed', 'not_renewed'], [$notRenewedLine->fresh()->stage, $notRenewedLine->fresh()->outcome]);
        $this->assertSame('Cancel Permit', $notRenewed->fresh()->substatus);
        // Not in yet: still waiting
        $this->assertSame(['paid', PermitRenewal::IN_PROGRESS_SUBSTATUS], [$laterLine->fresh()->stage, $later->fresh()->substatus]);

        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()]);
        $page->call('startProgress', 'epass_received')->assertSet('progressIds', [(string) $renewedLine->id, (string) $clabLine->id])
            ->call('recordTp')->assertHasNoErrors();
        $page->call('startProgress', 'tp_received')->call('complete')->assertHasNoErrors();
        // Uploaded to e-CLAB for the contractor; kept by CLAB for a worker back with CLAB
        $this->assertSame(['eclab', 'clab'], [$renewedLine->fresh()->completed_via, $clabLine->fresh()->completed_via]);
        $this->assertSame('paid', $renewal->fresh()->status);

        Livewire::actingAs($staff)->test(RecordEpassResult::class, ['renewal' => $renewal->fresh()])->call('submit')->assertHasNoErrors();
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()]);
        $page->call('startProgress', 'epass_received')->call('recordTp');
        $page->call('startProgress', 'tp_received')->call('complete')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame(['completed', 3], [$renewal->status, $renewal->renewed_count]);
        $this->assertTrue($renewal->isDone());
    }

    public function test_closing_a_renewal_before_fwcms_cancels_its_open_payment_requests_and_frees_its_workers(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $worker = $this->worker($contractor, 'Abdul Karim', 40);
        $renewal = $this->renewal([$worker]);
        $staff = $this->staff();
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal])
            ->call('startPayment', 'fomema')->set('paymentAmount', '190')->call('requestPayment')->assertHasNoErrors();
        $this->assertNotContains($worker->id, OutsourceRenewal::eligibleWorkers()->pluck('workers.id')->all());

        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->call('startClose')->call('closeRenewal')->assertHasErrors('actionReason')
            ->set('actionReason', 'The contractor ended the contract.')->call('closeRenewal')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame(['closed', true], [$renewal->status, $renewal->isDone()]);
        $this->assertSame('cancelled', PaymentRequest::sole()->status);
        $this->assertContains($worker->id, OutsourceRenewal::eligibleWorkers()->pluck('workers.id')->all());

        // Once a worker is submitted on FWCMS it can't be closed
        $submitted = $this->renewal([$this->worker($contractor, 'Rahim Uddin', 40)], 'submitted');
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $submitted])->call('startClose')->assertStatus(400);
    }

    public function test_the_list_finds_renewals_by_batch_or_worker_and_shows_the_renewals_and_payment_requests_waiting_for_you(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $mine = $this->renewal([$this->worker($contractor, 'Abdul Karim', 40)], 'in_approval', ['approval_step' => 'finance_verified', 'approval_round' => 1, 'arrival_batch_no' => 1]);
        $other = $this->renewal([$this->worker($contractor, 'Rahim Uddin', 40, ['entered_at' => '2026-03-01'])], 'submitted', ['arrival_batch_no' => 2]);
        $other->paymentRequests()->create(['reference_no' => 'PR-2612-00001', 'purpose' => 'lanjutan', 'amount_per_worker' => 2055, 'workers_count' => 1,
            'total_amount' => 2055, 'status' => 'approved', 'requested_by' => 'Nurul Nadia']);

        $finance = $this->holding('finance', 'Chong Mei Ling');
        Livewire::actingAs($finance)->test(Index::class)
            ->assertSee('1 renewal and 1 payment request waiting for you')
            ->call('showWaiting')->assertSee($mine->workorder_no)->assertSee($other->workorder_no);

        // A payment request alone waiting for you
        $mine->update(['approval_step' => 'hou_verified']);
        Livewire::actingAs($finance)->test(Index::class)
            ->assertSee('1 payment request waiting for you')->assertSee('PR-2612-00001 (to pay)');

        Livewire::actingAs($this->staff())->test(Index::class)
            ->assertDontSee('waiting for you')
            ->set('search', 'Batch 2')->assertSee($other->workorder_no)->assertDontSee($mine->workorder_no)
            ->set('search', 'Abdul Karim')->assertSee($mine->workorder_no)->assertDontSee($other->workorder_no)
            ->set('search', '')->set('stage', 'submitted')->assertSee($other->workorder_no)->assertDontSee($mine->workorder_no);
    }

    public function test_the_renewal_dashboards_outsource_tab_shows_arrival_batches_due_outside_a_renewal(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $this->worker($contractor, 'Abdul Karim', 40);
        $this->worker($contractor, 'Rahim Uddin', -3);
        $this->renewal([$this->worker($contractor, 'Jamal Hossain', 40, ['entered_at' => '2026-01-20'])]);
        $this->worker($contractor, 'Nur Islam', 300, ['entered_at' => '2026-03-01']);
        $this->renewal([$this->worker($contractor, 'Sohel Rana', 40)], 'in_approval', ['approval_step' => 'processed', 'approval_round' => 1]);
        $atEpass = $this->renewal([$this->worker($contractor, 'Karim Mia', 40), $this->worker($contractor, 'Ram Bahadur', 40)], 'epass_received');
        $atEpass->workers()->update(['outcome' => 'renewed', 'epass_received_at' => today()]);
        $atEpass->workers()->where('name', 'Ram Bahadur')->update(['epass_received_at' => today()->startOfMonth()->subDay()]);
        foreach ([['approved', 49932], ['in_approval', 2055], ['draft', 2055], ['paid', 2055], ['cancelled', 2055]] as $i => [$status, $total]) {
            $atEpass->paymentRequests()->create(['reference_no' => sprintf('PR-2612-%05d', $i + 1), 'purpose' => 'lanjutan', 'amount_per_worker' => 2055,
                'workers_count' => 1, 'total_amount' => $total, 'status' => $status, 'requested_by' => 'Nurul Nadia']);
        }

        $batches = OutsourceRenewal::dueBatches();
        $this->assertSame([[1, 2]], $batches->map(fn (array $batch) => [$batch['no'], $batch['due']])->all());

        // On the dashboard's Outsource renewal tab, whose header opens the outsource list and a new outsource renewal
        Livewire::actingAs($this->staff())->withQueryParams(['tab' => 'outsource'])->test(RenewalDashboard::class)
            ->assertSet('tab', 'outsource')
            // Payment requests not paid yet: in approval, returned or approved (to pay); permits renewed: this month's ePass results
            ->assertSee('RM 54,042 · 1 approved')->assertSee('Not in a renewal · 1 expired')
            ->assertSee('Batch 1')->assertSee('2 workers due')->assertDontSee('Batch 2')->assertDontSee('Batch 3')
            ->assertSeeHtml(route('outsource-renewals.create', ['batch' => 1]))
            ->assertSeeHtml('href="'.route('outsource-renewals.create').'"')->assertDontSeeHtml('href="'.route('renewals.create').'"');
        $this->assertSame(['due' => 2, 'expired' => 1, 'in_approval' => 1, 'payments' => 3, 'to_pay' => 1, 'payment_total' => 54042.0, 'renewed' => 1],
            Livewire::actingAs($this->staff())->test(RenewalDashboard::class)->instance()->outsourceStats);
        // A tab the dashboard doesn't have shows the PLKS renewal
        Livewire::actingAs($this->staff())->withQueryParams(['tab' => 'green-card'])->test(RenewalDashboard::class)
            ->assertSet('tab', 'plks')->assertSeeHtml('href="'.route('renewals.create').'"');
    }

    public function test_the_outsource_tab_follows_every_worker_from_due_to_a_new_contract_and_lists_those_closest_to_their_permit_end(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10'));
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $at = fn (string $status, string $name, array $workerAttributes = []) => $this->renewal([$this->worker($contractor, $name, 40)], $status, [], $workerAttributes);
        $this->worker($contractor, 'Abdul Karim', 10);
        $this->worker($contractor, 'Rahim Uddin', -3);
        $this->worker($contractor, 'Jamal Hossain', 200);
        $at('draft', 'Sohel Rana');
        $at('in_approval', 'Karim Mia');
        $approved = $this->renewal([$waiting = $this->worker($contractor, 'Nur Islam', 40), $held = $this->worker($contractor, 'Ram Bahadur', 40), $this->worker($contractor, 'Babul Akter', 40)], 'approved');
        $this->line($approved, $waiting)->update(['fomema_status' => 'registered']);
        $this->line($approved, $held)->update(['hold_reason' => 'special_pass', 'held_at' => today()]);
        $at('submitted', 'Shahin Alam');
        $at('paid', 'Milon Hossain');
        $at('epass_received', 'Rafiq Islam', ['outcome' => 'renewed']);
        $at('tp_received', 'Kamal Uddin', ['outcome' => 'renewed']);
        // Renewed and done: the new permit is on their record
        $done = function (Worker $worker): Worker {
            $this->renewal([$worker], 'completed', [], ['outcome' => 'renewed', 'epass_received_at' => today()->subDays(5)]);
            $worker->update(['permit_expires_at' => $worker->permit_expires_at->copy()->addYearNoOverflow()]);

            return $worker;
        };
        $done($this->worker($contractor, 'Hasan Ali', 40));
        $withContract = $done($this->worker($contractor, 'Monir Hossain', 40));
        WorkerContract::create(['contractor_id' => $contractor->id, 'worker_id' => $withContract->id,
            'period_months' => 12, 'starts_at' => today(), 'ends_at' => today()->addYear()->subDay()]);
        $done($this->worker(Contractor::clab(), 'Faruk Ahmed', 40));

        // A contract made since the ePass, or a worker back with CLAB, needs no new one
        $this->assertSame([
            'due' => 2, 'draft' => 1, 'in_approval' => 1, 'fomema' => 1, 'held' => 1, 'fwcms' => 1,
            'lanjutan' => 1, 'epass' => 1, 'tp' => 1, 'eclab' => 1, 'contract' => 1,
        ], OutsourceRenewal::journeyCounts());

        $page = Livewire::actingAs($this->staff())->withQueryParams(['tab' => 'outsource'])->test(RenewalDashboard::class)
            ->assertSee('Renewed, new contract to make')
            // Not renewed yet, ending within 60 days or ended: the soonest first
            ->assertSee('the 8 soonest of 9')
            ->assertSeeInOrder(['Closest to their permit end', 'Rahim Uddin', 'Due, not in a renewal yet', 'Abdul Karim']);

        // Each month's permits, by where their workers are; the one ending in June 2027 is past the chart
        $this->assertSame([
            ['Ended', 1, 0, 0], ['Dec', 1, 0, 0], ['Jan', 0, 7, 5], ['Feb', 0, 0, 0], ['Mar', 0, 0, 0], ['Apr', 0, 0, 0], ['May', 0, 0, 0],
        ], array_map(fn (array $month) => [$month['label'], $month['waiting'], $month['renewing'], $month['renewed']], $page->instance()->permitMonths));
    }

    /**
     * A renewal done with these workers renewed: the ePass came 5 days ago and the new permit is on their record.
     *
     * @param  list<Worker>  $workers
     */
    private function renewed(array $workers): OutsourceRenewal
    {
        $renewal = $this->renewal($workers, 'completed', ['completed_at' => today()->subDays(2)], [
            'outcome' => 'renewed', 'epass_received_at' => today()->subDays(5), 'completed_at' => today()->subDays(2), 'completed_via' => 'eclab',
        ]);
        foreach ($renewal->workers as $line) {
            $line->labourWorker->update(['permit_expires_at' => $line->new_permit_expires_at]);
        }

        return $renewal;
    }

    public function test_renewed_workers_get_a_new_contract_one_for_each_contractor_and_the_one_they_were_on_ends_that_day(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20'));
        $megaBina = $this->contractor('Mega Bina Sdn. Bhd.');
        $teguhJaya = $this->contractor('Teguh Jaya Sdn. Bhd.');
        $karim = $this->worker($megaBina, 'Abdul Karim', 20, ['contract_expires_at' => '2027-01-04']);
        $rahim = $this->worker($megaBina, 'Rahim Uddin', 20);
        $jamal = $this->worker($teguhJaya, 'Jamal Hossain', 20);
        $atClab = $this->worker(Contractor::clab(), 'Nur Islam', 20);
        $old = WorkerContract::create(['contractor_id' => $megaBina->id, 'worker_id' => $karim->id,
            'period_months' => 12, 'starts_at' => '2026-01-05', 'ends_at' => '2027-01-04', 'created_at' => '2026-01-05']);
        $renewal = $this->renewed([$karim, $rahim, $jamal, $atClab]);
        $staff = $this->staff();

        // On top of the callouts: before where the renewal stands
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal])
            ->assertSeeInOrder(['New contracts to make for Abdul Karim, Jamal Hossain and Rahim Uddin', 'Completed on'])
            ->assertSee(route('outsource-renewals.contracts', ['renewal' => $renewal->id]));

        // Every renewed worker with a contractor comes ticked; one back with CLAB needs no contract
        $page = Livewire::actingAs($staff)->withQueryParams(['renewal' => $renewal->id])->test(Contracts::class)
            ->assertSee('Abdul Karim')->assertDontSee('Nur Islam')
            // The contract Abdul Karim is on: when it ends
            ->assertSee('04 Jan 2027');
        $lines = array_map(fn (Worker $w) => (string) $this->line($renewal, $w)->id, [$karim, $rahim, $jamal]);
        $this->assertEqualsCanonicalizing($lines, $page->get('workerIds'));

        // Not before the ePass came
        $page->set('startsOn', today()->subDays(6)->toDateString())->call('submit')->assertHasErrors('startsOn');
        $this->assertSame(0, WorkerContract::whereNotNull('outsource_renewal_id')->count());

        $page->set('startsOn', today()->toDateString())->set('months', '12')->call('submit')->assertHasNoErrors();

        // One contract for each contractor, a year from today
        $made = WorkerContract::whereNotNull('outsource_renewal_id')->get()->keyBy('worker_id');
        $this->assertEqualsCanonicalizing([['Mega Bina Sdn. Bhd.', 2], ['Teguh Jaya Sdn. Bhd.', 1]],
            array_map(fn (array $contract) => [$contract['contractor'], $contract['workers']], $page->get('made')));
        $this->assertSame([$teguhJaya->id, '2026-12-20', '2027-12-19', $renewal->id], [$made[$jamal->id]->contractor_id,
            $made[$jamal->id]->starts_at->toDateString(), $made[$jamal->id]->ends_at->toDateString(), $made[$jamal->id]->outsource_renewal_id]);
        $this->assertSame('2027-12-19', $karim->fresh()->contract_expires_at->toDateString());
        // The contract Abdul Karim was on ends early today
        $this->assertSame(['2026-12-20', 'Renewed: new contract from 20 Dec 2026.'], [$old->fresh()->ended_at->toDateString(), $old->fresh()->end_reason]);
        $this->assertSame(0, OutsourceRenewal::journeyCounts()['contract']);
        $this->assertSame(2, $renewal->logs()->where('remarks', 'like', 'New contract %')->count());

        // Made already: a stale page can't make it twice
        $page->set('workerIds', [$lines[0]])->call('submit')->assertHasErrors('workerIds');
        $this->assertSame(3, WorkerContract::whereNotNull('outsource_renewal_id')->count());

        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->assertDontSee('New contracts to make')
            ->assertSee(route('outsource-renewals.contract', $made[$jamal->id]));

        // Printed by any of its workers' contracts; not for a contract a renewal didn't make
        $this->actingAs($staff)->get(route('outsource-renewals.contract', $old))->assertNotFound();
        $this->actingAs($staff)->get(route('outsource-renewals.contract', $made[$rahim->id]))->assertOk()->assertDontSee('Contract no.')
            ->assertSee('Mega Bina Sdn. Bhd.')->assertSee('Abdul Karim')->assertSee('Rahim Uddin')->assertDontSee('Jamal Hossain')
            ->assertSee('20 December 2026')->assertSee('19 December 2027');
    }

    public function test_a_new_contract_running_past_a_workers_13_year_limit_is_refused_until_it_is_shortened(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20'));
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        // In Malaysia since 21 June 2014: may work until 20 June 2027
        $worker = $this->worker($contractor, 'Abdul Karim', 20, ['entered_at' => '2014-06-21']);
        $renewal = $this->renewed([$worker]);

        $page = Livewire::actingAs($this->staff())->test(Contracts::class)
            ->assertSee('13-year limit 20 Jun 2027')
            ->call('submit')->assertHasErrors('months');
        $this->assertSame(0, WorkerContract::count());

        $page->set('months', '6')->call('submit')->assertHasNoErrors();
        $this->assertSame([6, '2027-06-19'], [WorkerContract::sole()->period_months, WorkerContract::sole()->ends_at->toDateString()]);
        $this->assertSame($renewal->id, WorkerContract::sole()->outsource_renewal_id);
    }

    public function test_management_cannot_open_the_outsource_renewal_pages_and_staff_with_view_only_cannot_change_one(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal([$this->worker($contractor, 'Abdul Karim', 40)]);
        $management = User::factory()->create(['role' => User::ROLE_MANAGEMENT]);

        foreach ([route('outsource-renewals.index'), route('outsource-renewals.create'), route('outsource-renewals.contracts'), route('outsource-renewals.show', $renewal)] as $url) {
            $this->actingAs($management)->get($url)->assertForbidden();
        }
        $this->actingAs($this->staff())->get(route('outsource-renewals.show', $renewal))->assertOk()->assertSee($renewal->workorder_no);

        $viewOnly = User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['renewal']]);
        $this->actingAs($viewOnly)->get(route('outsource-renewals.show', $renewal))->assertOk();
        $this->actingAs($viewOnly)->get(route('outsource-renewals.create'))->assertForbidden();
        $this->actingAs($viewOnly)->get(route('outsource-renewals.contracts'))->assertForbidden();
        Livewire::actingAs($viewOnly)->test(Show::class, ['renewal' => $renewal])->call('startSend')->assertForbidden();
        $this->assertSame('draft', $renewal->fresh()->status);
    }
}
