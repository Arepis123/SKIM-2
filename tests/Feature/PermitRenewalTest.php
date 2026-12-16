<?php

namespace Tests\Feature;

use App\Livewire\Notifications\Index as Notifications;
use App\Livewire\Renewals\Create;
use App\Livewire\Renewals\Dashboard as RenewalDashboard;
use App\Livewire\Renewals\Index;
use App\Livewire\Renewals\RecordJimResult;
use App\Livewire\Renewals\Show;
use App\Models\Contractor;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalLog;
use App\Models\User;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use App\Notifications\ApprovalRequested;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PermitRenewalTest extends TestCase
{
    use RefreshDatabase;

    private function contractor(string $name, array $attributes = []): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create($attributes + [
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

    /** A staff member holding a position in the approval chain (User::POSITIONS). */
    private function holding(string $position, string $name): User
    {
        return User::factory()->create(['name' => $name, 'role' => User::ROLE_STAFF, 'position' => $position]);
    }

    /** An active Normal worker of $contractor whose permit expires $permitDays days from today (negative: already expired). */
    private function worker(Contractor $contractor, string $name, int $permitDays, array $attributes = []): Worker
    {
        static $n = 0;
        $n++;

        return $contractor->workerRecords()->create(array_merge([
            'name' => $name, 'passport_no' => "P{$n}", 'nationality' => 'Myanmar', 'type' => 'normal', 'status' => 'active', 'substatus' => 'Hired',
            'permit_expires_at' => today()->addDays($permitDays), 'entered_at' => today()->subYears(7)->addDays($permitDays),
        ], $attributes));
    }

    /** A renewal of these workers, at $status, with its documents and receipt in. */
    private function renewal(Contractor $contractor, array $workers, string $status = 'draft', array $attributes = []): PermitRenewal
    {
        $renewal = PermitRenewal::create(array_merge([
            'workorder_no' => PermitRenewal::nextWorkorderNo(today()), 'contractor_id' => $contractor->id, 'branch' => 'KL', 'status' => $status,
            'submitted_at' => today()->subDays(10), 'person_in_charge' => 'Nurul Nadia', 'created_by' => 'Nurul Nadia', 'sender_name' => 'Encik Izzat', 'sender_phone' => '012',
            'documents_received' => collect(PermitRenewal::REQUIRED_DOCUMENTS)->map(fn () => ['on' => today()->subDays(10)->toDateString(), 'by' => 'Nurul Nadia'])->all(),
            'receipt_no' => 'OR100001-KL',
        ], $attributes));
        $renewal->addWorkers($workers);

        return $renewal->refresh();
    }

    public function test_the_counter_takes_any_active_normal_worker_with_warnings_and_refuses_only_one_already_in_a_renewal(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $expired = $this->worker($contractor, 'Aung Min', -20);
        $validLonger = $this->worker($contractor, 'Thura Oo', 60);
        $pastLimit = $this->worker($contractor, 'Soe Naing', 3, ['entered_at' => today()->subYears(14)]);
        $noPermitDate = $this->worker($contractor, 'Ko Ko', 0, ['permit_expires_at' => null]);
        $this->worker($contractor, 'Zaw Lin', -5, ['type' => 'outsource']);
        $this->worker($contractor, 'Hla Win', -5, ['status' => 'inactive', 'substatus' => 'Runaway']);
        $inAnother = $this->worker($contractor, 'Min Thu', 2);
        $this->renewal($contractor, [$inAnother], 'submitted');

        $page = Livewire::actingAs($this->staff())->test(Create::class)
            ->set('contractorId', (string) $contractor->id)
            ->assertSet('senderName', 'Encik Izzat')
            ->assertSee('Aung Min')->assertSee('Thura Oo')
            ->assertDontSee('Zaw Lin')->assertDontSee('Hla Win')
            ->assertSee('Already in a renewal')->assertSee('Past the 13-year limit')->assertSee('No permit date on record');

        $page->set('workerIds', [(string) $inAnother->id])->call('submit')->assertHasErrors('workerIds.0');
        $page->set('workerIds', [])->call('submit')->assertHasErrors(['workerIds' => 'required']);
        $this->assertSame(1, PermitRenewal::count());

        // Warnings don't stop it: e-CLAB, not SKIM, decides who renews at the counter
        $page->set('workerIds', [(string) $expired->id, (string) $validLonger->id, (string) $pastLimit->id, (string) $noPermitDate->id])->call('submit')->assertHasNoErrors();
        $renewal = PermitRenewal::latest('id')->first();
        $this->assertSame(4, $renewal->workers_count);
        $line = $renewal->workers->firstWhere('worker_id', $noPermitDate->id);
        $this->assertSame([null, today()->addYear()->toDateString()], [$line->permit_expires_at, $line->new_permit_expires_at->toDateString()]);
    }

    public function test_only_an_expired_clab_membership_stops_a_renewal(): void
    {
        $lapsed = $this->contractor('Tiang Utama Bhd.', ['membership_expires_at' => today()->subDay()]);
        $worker = $this->worker($lapsed, 'Aung Min', -3);

        Livewire::actingAs($this->staff())->test(Create::class)
            ->set('contractorId', (string) $lapsed->id)
            ->assertSee('Membership expired')
            ->set('workerIds', [(string) $worker->id])
            ->call('submit')->assertHasErrors('contractorId');
        $this->assertSame(0, PermitRenewal::count());

        // A draft whose contractor's membership has since expired can't be sent for approval
        $draft = $this->renewal($lapsed, [$worker]);
        $this->assertStringContainsString("Tiang Utama Bhd.'s CLAB membership expired on", $draft->sendProblem());
        Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $draft])->call('startSend')->assertStatus(400);
    }

    public function test_a_counter_application_is_saved_as_a_draft_with_the_next_workorder_no_and_a_year_on_each_permit(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $worker = $this->worker($contractor, 'Aung Min', -3, ['next_of_kin_name' => 'U Tin', 'next_of_kin_relationship' => 'Father']);
        $vdrWorkorder = VdrWorkorder::create(['contractor_id' => $contractor->id, 'worker_type' => 'normal', 'workorder_no' => VdrWorkorder::nextWorkorderNo(today()), 'submitted_at' => today()]);

        Livewire::actingAs($this->staff())->test(Create::class, [])
            ->set('contractorId', (string) $contractor->id)
            ->set('documents', ['passport', 'fomema'])
            ->set('fees', ['clab'])
            ->set('workerIds', [(string) $worker->id])
            ->call('submit')
            ->assertHasNoErrors()
            ->assertRedirect(route('renewals.show', PermitRenewal::sole()));

        $renewal = PermitRenewal::sole();
        $line = $renewal->workers->sole();
        // One sequence of workorder numbers with VDR, as in legacy
        $this->assertSame(((int) $vdrWorkorder->workorder_no + 1).'/'.today()->format('m/y'), $renewal->workorder_no);
        // The permit had expired: a Special Pass workorder
        $this->assertSame(['draft', 'special_pass', 1, ['clab']], [$renewal->status, $renewal->workorder_type, $renewal->workers_count, $renewal->fees]);
        $this->assertSame(['passport', 'fomema'], array_keys($renewal->documents_received));
        $this->assertSame([$worker->id, 'U Tin', 8], [$line->worker_id, $line->next_of_kin_name, $line->renewal_year]);
        $this->assertTrue($line->new_permit_expires_at->equalTo($worker->permit_expires_at->copy()->addYear()));
        $this->assertSame('Special Pass application received at the counter as a draft with 1 worker.', $renewal->logs()->value('remarks'));
    }

    public function test_the_workorder_type_follows_the_workers_until_staff_choose_and_a_mismatch_only_warns(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $valid = $this->worker($contractor, 'Thura Oo', 30);
        $expired = $this->worker($contractor, 'Aung Min', -5);
        $page = Livewire::actingAs($this->staff())->test(Create::class)->set('contractorId', (string) $contractor->id);

        $page->set('workerIds', [(string) $valid->id])->assertSet('workorderType', 'plks')
            ->set('workerIds', [(string) $valid->id, (string) $expired->id])->assertSet('workorderType', 'special_pass')
            // Applied for before that permit expired: no Special Pass
            ->set('submittedAt', today()->subDays(6)->toDateString())->assertSet('workorderType', 'plks')
            ->set('submittedAt', today()->toDateString())->assertSet('workorderType', 'special_pass');

        // Staff choose: it no longer follows the workers, and a type that doesn't fit is a warning, not a stop
        $page->set('workorderType', 'plks')
            ->assertSee("1 worker's permit had expired by the date submitted: a Special Pass workorder is needed.")
            ->set('workerIds', [(string) $expired->id])->assertSet('workorderType', 'plks')
            ->call('submit')->assertHasNoErrors();
        $renewal = PermitRenewal::sole();
        $this->assertSame('plks', $renewal->workorder_type);

        // In the draft the type can still be changed; once sent on, it can't
        $staff = $this->staff();
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal])
            ->assertSee('Check the workorder type: Normal/PLKS')
            ->set('workorderType', 'special_pass')
            ->assertDontSee('Check the workorder type');
        $this->assertSame(['special_pass', 'Workorder type changed to Special Pass.'], [$renewal->fresh()->workorder_type, $renewal->logs()->value('remarks')]);

        $submitted = $this->renewal($contractor, [$valid], 'submitted');
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $submitted])->set('workorderType', 'special_pass')->assertStatus(400);
    }

    public function test_a_draft_is_sent_for_approval_only_with_every_document_and_the_official_receipt(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)], attributes: ['documents_received' => null, 'receipt_no' => null]);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $renewal])->call('startSend')->assertStatus(400);

        $page = Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $renewal]);
        foreach (array_keys(PermitRenewal::REQUIRED_DOCUMENTS) as $key) {
            $page->set("received.{$key}", today()->toDateString());
        }
        $this->assertSame('Key in the official receipt no. first.', $renewal->fresh()->sendProblem());

        $page->set('receiptNo', 'OR100002-KL')->call('startSend')->call('sendForApproval');

        $renewal->refresh();
        $this->assertSame(['in_approval', 'received', 'OR100002-KL'], [$renewal->status, $renewal->approval_step, $renewal->receipt_no]);
        $this->assertSame("PLKS renewal {$renewal->workorder_no} is waiting for you: Received by Operation", $operation->notifications()->sole()->data['title']);
    }

    public function test_finance_verify_before_hou_operation_and_the_ceo_approves_through_management(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)], 'in_approval', ['approval_step' => 'received', 'approval_round' => 1]);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $hou = $this->holding('hou_operation', 'Lim Siew Peng');
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $page = fn (User $user) => Livewire::actingAs($user)->test(Show::class, ['renewal' => $renewal]);

        $page($operation)->call('completeStep');
        $page($operation)->call('completeStep');
        $this->assertSame('finance_verified', $renewal->fresh()->approval_step);
        $page($hou)->call('completeStep')->assertForbidden();
        $page($finance)->call('completeStep');
        $page($hou)->call('completeStep');

        $request = $renewal->fresh()->approvalRequest;
        $this->assertSame(['ceo_approved', 'pending'], [$renewal->fresh()->approval_step, $request->status]);
        // The list's details leave out the workorder number: it is the reference
        $this->assertSame(['who' => 'Mega Bina Sdn. Bhd.', 'what' => '1 permit'], $request->brief());
        $renewal->update(['workorder_type' => 'special_pass']);
        $this->assertSame('1 permit · Special Pass', $request->fresh()->brief()['what']);
        $renewal->update(['workorder_type' => 'plks']);
        $this->assertSame(1, $ceo->notifications()->where('type', ApprovalRequested::class)->count());
        Livewire::actingAs($operation)->withQueryParams(['tab' => 'approval'])->test(Show::class, ['renewal' => $renewal->fresh()])->assertSet('tab', 'approval')
            ->assertSeeInOrder(['4. Verified by HOU Operation', 'Done', 'Lim Siew Peng', '5. Approved by CEO', 'Waiting', 'The CEO']);

        Livewire::actingAs($ceo)->test(Notifications::class)
            ->call('showRequest', $request->id)->assertSee('Mega Bina Sdn. Bhd.')->assertSee('Verified by HOU Operation')
            ->call('approve')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame(['approved', null], [$renewal->status, $renewal->approval_step]);
        $this->assertSame(['received', 'processed', 'finance_verified', 'hou_verified', 'ceo_approved'], $renewal->roundSteps()->keys()->all());
        $this->assertSame("PLKS renewal {$renewal->workorder_no} approved by the CEO", $operation->unreadNotifications()->sole()->data['title']);
    }

    public function test_a_step_waits_only_for_holders_who_open_renewal(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)], 'in_approval', ['approval_step' => 'processed', 'approval_round' => 1]);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $vdrFinance = $this->holding('finance', 'Siti Hajar');
        $vdrFinance->update(['modules' => ['vdr']]);

        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal])->call('completeStep');

        $this->assertSame('finance_verified', $renewal->fresh()->approval_step);
        $this->assertSame(1, $finance->notifications()->count());
        $this->assertSame(0, $vdrFinance->notifications()->count());
        $this->assertSame(0, PermitRenewal::waitingFor($vdrFinance)->count());
        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->assertSee('Chong Mei Ling can do this step.')->assertDontSee('Siti Hajar');
    }

    public function test_jims_result_renews_the_permit_on_the_workers_record_and_at_the_counter_the_contractor_is_told_before_the_passports_go_back(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewed = $this->worker($contractor, 'Aung Min', -15, ['substatus' => 'Permit Expired', 'passport_expires_at' => today()->addMonths(3)]);
        $refused = $this->worker($contractor, 'Kyaw Zin', 4);
        $oldPassport = $renewed->passport_no;
        $renewal = $this->renewal($contractor, [$renewed, $refused], 'approved');
        $staff = $this->staff();
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal]);
        $newPermit = today()->addMonths(11)->toDateString();

        // A new passport is given in the draft, and saved on the worker's record only once JIM renew the permit
        $renewal->workers[0]->update(['new_passport_no' => 'MP900001', 'new_passport_expires_at' => today()->addYears(5)]);

        $page->call('startProgress')->set('actionNote', 'Batch 12')->call('submitToJim')->assertHasNoErrors();
        $this->assertSame(['submitted', 'Batch 12'], [$renewal->fresh()->status, $renewal->fresh()->jim_submission_note]);

        // JIM's result is recorded on a page of its own, which goes back to the renewal
        [$first, $second] = $renewal->workers->modelKeys();
        $page->assertSee(route('renewals.jim-result', $renewal));
        Livewire::actingAs($staff)->test(RecordJimResult::class, ['renewal' => $renewal->fresh()])
            ->assertSet('outcomes', [$first => 'renewed', $second => 'renewed'])
            ->set("permitExpiry.{$first}", $newPermit)
            ->set("outcomes.{$second}", 'not_renewed')
            ->call('submit')->assertHasErrors("outcomeNotes.{$second}")
            ->set("outcomeNotes.{$second}", 'FOMEMA unsuitable.')
            ->call('submit')->assertHasNoErrors()
            ->assertRedirect(route('renewals.show', $renewal));
        $this->get(route('renewals.jim-result', $renewal))->assertRedirect(route('renewals.show', $renewal));
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()]);

        $this->assertSame(['jim_received', 1], [$renewal->fresh()->status, $renewal->fresh()->renewed_count]);
        $renewed->refresh();
        $this->assertSame([$newPermit, 'MP900001', $oldPassport, 'Hired'],
            [$renewed->permit_expires_at->toDateString(), $renewed->passport_no, $renewed->old_passport_no, $renewed->substatus]);
        $this->assertSame(today()->addDays(4)->toDateString(), $refused->fresh()->permit_expires_at->toDateString());

        $page->call('startProgress')->call('recordTp')->assertHasNoErrors()->assertSee('Next: Tell the contractor');
        foreach (['handOver', 'uploadToEclab'] as $notYet) {
            Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])->call($notYet)->assertStatus(400);
        }

        $page->call('startProgress')->set('toldVia', 'phone')->call('tellContractor')->assertHasNoErrors();
        $this->assertSame(['contractor_told', 'phone', $staff->name], [$renewal->fresh()->status, $renewal->fresh()->contractor_told_via, $renewal->fresh()->contractor_told_by]);
        $this->assertSame('Contractor told by phone the ePass is ready. Passports ready to collect.', $renewal->logs()->value('remarks'));
        $this->assertFalse($renewal->fresh()->isDone());

        $page->call('startProgress')->set('handoverType', 'courier')->set('actionNote', 'EX123')->call('handOver')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame(['completed', 'courier', 'EX123', today()->toDateString(), $staff->name],
            [$renewal->status, $renewal->handover_type, $renewal->courier_tracking_no, $renewal->completed_at->toDateString(), $renewal->completed_by]);
        $this->assertSame('Passports sent back by reverse courier (EX123). Renewal completed.', $renewal->logs()->value('remarks'));
        $this->assertSame([$staff->name, 'Passports sent back by reverse courier (EX123). Renewal completed.'], [$renewal->done_by, $renewal->done_note]);
    }

    public function test_a_renewal_from_eclab_needs_only_its_payment_ref_and_is_completed_by_uploading_the_epass_and_tp_to_eclab(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $workers = [$this->worker($contractor, 'Aung Min', 20)];
        $draft = $this->renewal($contractor, $workers, attributes: ['eclab_no' => 'eCLAB-2921', 'documents_received' => null, 'receipt_no' => null]);

        // No counter documents: only the payment's ref. no. is needed before it is sent for approval
        $this->assertSame('Key in the e-CLAB payment ref. no. first.', $draft->sendProblem());
        Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $draft])->set('tab', 'documents')
            ->assertSee('Paid in e-CLAB')->assertSee('Not needed')->assertDontSee('Original passport')->assertDontSee('Jabatan Imigresen')
            ->set('receiptNo', 'OR-L-123456-1234')->assertHasNoErrors();
        $this->assertNull($draft->fresh()->sendProblem());
        foreach (['received.passport' => today()->toDateString(), 'fees' => ['clab']] as $field => $value) {
            Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $draft->fresh()])->set($field, $value)->assertStatus(400);
        }
        $this->assertSame(['OR-L-123456-1234', null, null], [$draft->fresh()->receipt_no, $draft->fresh()->fees, $draft->fresh()->documents_received]);

        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin', 20)], 'jim_received', ['eclab_no' => 'eCLAB-2922', 'jim_received_at' => today()->subDay()]);
        $staff = $this->staff();
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal]);

        $page->call('startProgress')->call('recordTp')->assertHasNoErrors()->assertSee('Next: Upload to e-CLAB');
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])->call('tellContractor')->assertStatus(400);
        $page->call('startProgress')->call('uploadToEclab')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame(['completed', today()->toDateString(), $staff->name, null], [$renewal->status, $renewal->completed_at->toDateString(), $renewal->completed_by, $renewal->handover_type]);
        $this->assertSame('ePass and CIDB temporary pass uploaded to e-CLAB (eCLAB-2922). Renewal completed.', $renewal->logs()->value('remarks'));
        $this->assertSame([$staff->name, 'ePass and CIDB temporary pass uploaded to e-CLAB (eCLAB-2922). Renewal completed.'], [$renewal->done_by, $renewal->done_note]);
    }

    public function test_in_the_draft_a_worker_is_changed_or_taken_out_and_closing_frees_the_workers_for_another_renewal(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $staying = $this->worker($contractor, 'Aung Min', -3);
        $leaving = $this->worker($contractor, 'Kyaw Zin', 2);
        $renewal = $this->renewal($contractor, [$staying, $leaving]);
        [$first, $second] = $renewal->workers->modelKeys();
        $page = Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $renewal]);

        $page->call('editWorker', $first)
            ->assertSet('lastPermitDate', today()->subDays(3)->toDateString())
            ->set('newPassportNo', 'mp900001')->set('newPermitDate', today()->subDays(5)->toDateString())
            ->call('saveWorker')->assertHasErrors(['newPassportExpiry', 'newPermitDate'])
            // Cleared with the date picker's x, which sends null along with the save, as the browser does
            ->update(calls: [['method' => 'saveWorker', 'params' => [], 'path' => '']], updates: ['newPassportExpiry' => null])
            ->assertHasErrors(['newPassportExpiry' => 'Pick the new passport\'s expiry date.'])
            ->set('newPassportExpiry', today()->addYears(5)->toDateString())->set('newPermitDate', today()->addYear()->toDateString())
            ->call('saveWorker')->assertHasNoErrors();
        $this->assertSame('MP900001', $renewal->workers()->find($first)->new_passport_no);

        $page->call('confirmRemove', $second)->call('removeWorker');
        $this->assertSame([1, [$first]], [$renewal->fresh()->workers_count, $renewal->workers()->pluck('id')->all()]);

        $this->assertSame([$staying->id], PermitRenewal::workerIdsInOpenRenewals());
        $page->call('startClose')->set('actionReason', 'The contractor withdrew it.')->call('closeRenewal')->assertHasNoErrors();
        $this->assertSame([], PermitRenewal::workerIdsInOpenRenewals());
        $this->assertSame('Application closed: The contractor withdrew it.', $renewal->fresh()->done_note);

        // Once with JIM it can't be closed
        $submitted = $this->renewal($contractor, [$staying], 'submitted');
        Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $submitted])->call('startClose')->assertStatus(400);
    }

    public function test_the_list_shows_the_eclab_no_finds_renewals_by_worker_or_eclab_no_and_shows_those_waiting_for_your_step(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $mine = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)], 'in_approval', ['approval_step' => 'finance_verified', 'approval_round' => 1]);
        $otherContractor = $this->contractor('Tiang Utama Bhd.');
        $other = $this->renewal($otherContractor, [$this->worker($otherContractor, 'Kyaw Zin', 2)], attributes: ['eclab_no' => 'eCLAB-2921']);

        Livewire::actingAs($this->holding('finance', 'Chong Mei Ling'))->test(Index::class)
            ->assertSee('1 renewal waiting for you')
            ->call('showWaiting')->assertSee($mine->workorder_no)->assertDontSee($other->workorder_no);

        Livewire::actingAs($this->staff())->test(Index::class)
            ->assertDontSee('waiting for you')
            ->assertSee('eCLAB-2921')
            ->set('search', 'Kyaw Zin')->assertSee($other->workorder_no)->assertDontSee($mine->workorder_no)
            ->set('search', 'eCLAB-2921')->assertSee($other->workorder_no)->assertDontSee($mine->workorder_no);
    }

    public function test_the_dashboard_counts_workers_due_for_counter_renewal_outside_a_renewal(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $this->worker($contractor, 'Aung Min', -3);
        $this->worker($contractor, 'Kyaw Zin', 5);
        $this->worker($contractor, 'Thura Oo', 30);
        $this->renewal($contractor, [$this->worker($contractor, 'Min Thu', 1)], 'submitted');
        $this->renewal($contractor, [$this->worker($contractor, 'Ko Ko', 1)], 'tp_received');
        $this->renewal($contractor, [$this->worker($contractor, 'Hla Win', 1)], 'contractor_told');

        $page = Livewire::actingAs($this->staff())->test(RenewalDashboard::class)->assertSee('Mega Bina Sdn. Bhd.');
        $this->assertSame(['due' => 2, 'expired' => 1, 'with_jim' => 1, 'to_finish' => 2, 'to_collect' => 1],
            array_intersect_key($page->instance()->stats, array_flip(['due', 'expired', 'with_jim', 'to_finish', 'to_collect'])));
    }

    public function test_the_dashboard_counts_renewals_to_follow_up_how_long_this_years_took_and_each_months_applications(): void
    {
        $this->travelTo('2026-12-13 10:00');
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = fn (string $name, string $status, array $attributes, int $workers = 1) => $this->renewal($contractor,
            collect(range(1, $workers))->map(fn (int $i) => $this->worker($contractor, "{$name} {$i}", 60))->all(), $status, $attributes);

        $draft = $renewal('Aung Min', 'draft', ['submitted_at' => '2026-12-13']);
        $renewal('Kyaw Zin', 'in_approval', ['submitted_at' => '2026-12-05', 'approval_step' => 'finance_verified', 'approval_round' => 1, 'eclab_no' => 'eCLAB-2921']);
        $withJim = $renewal('Thura Oo', 'submitted', ['submitted_at' => '2026-10-24', 'jim_submitted_at' => '2026-11-10']);
        $renewal('Soe Naing', 'completed', ['submitted_at' => '2026-11-23', 'completed_at' => '2026-12-03', 'workorder_type' => 'special_pass'], workers: 2);
        $renewal('Ko Ko', 'completed', ['submitted_at' => '2026-10-14', 'completed_at' => '2026-11-23', 'eclab_no' => 'eCLAB-2922']);
        $renewal('Hla Win', 'closed', ['submitted_at' => '2026-12-10', 'closed_at' => '2026-12-11']);

        $page = Livewire::actingAs($this->staff())->test(RenewalDashboard::class)->assertSee('Time to complete');
        $dashboard = $page->instance();
        $this->assertSame([1, 1, 1], array_column($dashboard->followUpRows, 'count'));
        $this->assertSame(['within_15' => 1, 'within_30' => 0, 'over_30' => 1, 'open' => 2, 'open_over_30' => 1],
            array_combine(array_keys(RenewalDashboard::TURNAROUND), array_column($dashboard->turnaroundRows, 'count')));

        $months = collect($dashboard->monthlyApplications)->keyBy(fn (array $month) => substr($month['month'], 0, 7));
        $this->assertSame([12, '2026-01-01'], [$months->count(), $months->first()['month']]);
        $this->assertSame(['eclab' => 1, 'counter' => 2, 'special_pass' => 0], array_intersect_key($months['2026-12'], array_flip(['eclab', 'counter', 'special_pass'])));
        $this->assertSame([1, 2], [$months['2026-11']['special_pass'], $months['2026-11']['special_pass_workers']]);

        // Each row to follow up opens the list filtered to it
        $list = Livewire::actingAs($this->staff())->withQueryParams(['followUp' => 'jim'])->test(Index::class)
            ->assertSee('With JIM over 30 days, no PLKS yet')->assertSee($withJim->workorder_no)->assertDontSee($draft->workorder_no);

        // Both are in the Filters popover, counted on its button
        $this->assertSame(1, $list->instance()->advancedFilterCount());
        $this->assertSame(2, $list->set('waiting', true)->instance()->advancedFilterCount());
    }

    public function test_management_cannot_open_the_renewal_pages(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)]);
        $management = User::factory()->create(['role' => User::ROLE_MANAGEMENT]);

        foreach ([route('renewals.dashboard'), route('renewals.index'), route('renewals.create'), route('renewals.show', $renewal)] as $url) {
            $this->actingAs($management)->get($url)->assertForbidden();
        }
        $this->actingAs($this->staff())->get(route('renewals.show', $renewal))->assertOk()->assertSee($renewal->workorder_no);
    }

    public function test_a_renewal_done_when_it_ends_is_marked_done_again_only_by_staff_who_open_renewal_once_a_super_admin_undoes_it(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)]);
        $staff = $this->staff();
        $vdrOnly = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['vdr']]);
        $renewal->close($staff, 'The contractor withdrew.', today());

        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->assertSee('Done: ticked by Nurul Nadia')->assertSee('Remark: Application closed: The contractor withdrew.');
        $page->set('logRemarks', 'One more note.')->call('addLog')->assertForbidden();
        $this->assertSame(['Application closed: The contractor withdrew.'], $renewal->logs()->pluck('remarks')->all());
        $this->actingAs($staff)->get(route('renewals.index'))->assertSeeInOrder([$renewal->workorder_no, 'Closed', 'Done']);

        $renewal->fresh()->undoDone(User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]), 'Closed on the wrong date.');
        $this->assertSame([false, true], [$renewal->fresh()->canMarkDone($vdrOnly), $renewal->fresh()->canMarkDone($staff)]);
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->call('startMarkDone')->set('doneRemark', 'Date checked.')->call('markDone')->assertHasNoErrors()
            ->assertSee('Remark: Date checked.');
    }

    public function test_renewals_that_ended_before_ticking_was_automatic_are_ticked_from_the_tracking_log_event_that_ended_them(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $completed = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', 20)], 'completed', ['completed_at' => today()->subWeek()]);
        PermitRenewalLog::create(['permit_renewal_id' => $completed->id, 'kind' => 'event', 'logged_at' => now()->subWeek(), 'attend_by' => 'Nurul Nadia', 'remarks' => 'Passports handed back at the counter. Renewal completed.']);
        $open = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin', 20)], 'submitted');

        $this->assertSame(1, PermitRenewal::closeOffEnded());

        $completed->refresh();
        $this->assertSame(['Nurul Nadia', 'Passports handed back at the counter. Renewal completed.', today()->subWeek()->toDateString()], [$completed->done_by, $completed->done_note, $completed->done_at->toDateString()]);
        $this->assertFalse($open->fresh()->isDone());
    }
}
