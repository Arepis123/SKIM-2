<?php

namespace Tests\Feature;

use App\Livewire\Configuration\ApprovalSteps;
use App\Livewire\Contractors\Show as ContractorShow;
use App\Livewire\Contractors\SpecialPasses\Create as SpecialPassForm;
use App\Livewire\Labour\LeaveApplicationForm;
use App\Livewire\Labour\LeaveApplications;
use App\Livewire\Notifications\Index as Notifications;
use App\Models\ActivityLog;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\PermitRenewal;
use App\Models\SpecialPassApplication;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Leave and Special Pass applications returned for correction, or taken back: a draft, edited and sent for approval again.
 * Also the switch that lets a kind's approvers reject it for good.
 */
class ApplicationDraftsTest extends TestCase
{
    use RefreshDatabase;

    private function ceo(): User
    {
        return User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
    }

    private function staff(string $name = 'Aida Kamaruddin', array $attributes = []): User
    {
        return User::factory()->create(['name' => $name, 'role' => User::ROLE_STAFF, ...$attributes]);
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['name' => 'Redzuan Rahman', 'role' => User::ROLE_SUPER_ADMIN, 'modules' => null]);
    }

    private function contractor(string $name = 'Mega Bina Sdn. Bhd.'): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create([
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => $name, 'ssm_no' => "S{$n}",
            'cidb_grade' => 'G5', 'cidb_expires_at' => today()->addYears(2), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'PIC', 'phone' => '012', 'workers' => 0, 'status' => 'active', 'registered_at' => today()->subYears(3),
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(),
        ]);
    }

    private function worker(Contractor $contractor, string $name): Worker
    {
        static $n = 0;
        $n++;

        return $contractor->workerRecords()->create([
            'name' => $name, 'passport_no' => sprintf('B%07d', $n), 'nationality' => 'Nepal', 'permit_no' => sprintf('EP%018d', $n),
            'permit_expires_at' => today()->addYear(), 'passport_expires_at' => today()->addYears(3), 'entered_at' => today()->subYears(2),
        ])->fresh();
    }

    /** $by applies for leave for $worker, from 10 to 30 days from now. */
    private function applyForLeave(User $by, Worker $worker): LeaveApplication
    {
        $this->keyInLeave($by, $worker)->call('submit')->assertHasNoErrors();

        return LeaveApplication::latest('id')->firstOrFail();
    }

    private function keyInLeave(User $by, Worker $worker)
    {
        return Livewire::actingAs($by)->withQueryParams(['worker' => $worker->id])->test(LeaveApplicationForm::class)
            ->set('leaveReason', 'Annual home leave')->set('destination', 'Pokhara, Nepal')
            ->set('leaveFrom', today()->addDays(10)->toDateString())->set('returnBy', today()->addDays(30)->toDateString())
            ->set('transport', 'flight')->set('exitPoint', 'Kuala Lumpur International Airport, Terminal 1');
    }

    /** @param  list<Worker>  $workers */
    private function applyForPasses(User $by, Contractor $contractor, array $workers): SpecialPassApplication
    {
        Livewire::actingAs($by)->test(SpecialPassForm::class, ['contractor' => $contractor])
            ->set('reason', 'FOMEMA appeal')->set('workerIds', array_map(fn (Worker $worker) => (string) $worker->id, $workers))
            ->call('submit')->assertHasNoErrors();

        return SpecialPassApplication::latest('id')->firstOrFail();
    }

    /** @return list<array{string, int}> each round's status and number, oldest first */
    private function roundsOf(LeaveApplication|SpecialPassApplication $application): array
    {
        return $application->fresh()->approvalRequests->map(fn (ApprovalRequest $request) => [$request->status, $request->round])->all();
    }

    // ----- Leave -----

    public function test_leave_returned_for_correction_is_a_draft_until_it_is_edited_and_sent_again_from_the_first_step(): void
    {
        $ceo = $this->ceo();
        [$aida, $chong] = [$this->staff(), $this->staff('Chong Mei Ling')];
        ApprovalFlow::ofType('leave')->addStep('Checked by HR', $chong, $this->superAdmin());
        $worker = $this->worker($this->contractor(), 'Ram Bahadur Rai');
        $leave = $this->applyForLeave($aida, $worker);
        $leave->approvalRequest->approve($chong);

        // While it waits, it isn't edited: its approvers go by what it says
        $this->actingAs($aida)->get(route('labour.leave.edit', $leave))->assertForbidden();

        Livewire::actingAs($ceo)->test(Notifications::class)->call('showRequest', $leave->approvalRequest->id)->assertSee('Return for correction')
            ->call('returnForCorrection')->assertHasErrors('decisionNote')
            ->set('decisionNote', 'Attach the flight ticket.')->call('returnForCorrection')->assertHasNoErrors();
        $this->assertSame(['draft', 'Draft', null], [$leave->fresh()->status(), $leave->fresh()->statusLabel(), $leave->fresh()->decided_at]);
        $this->assertSame('Returned by Datuk Hamid: Attach the flight ticket. It is a draft again: edit it and send it for approval again.', $aida->notifications()->sole()->data['text']);

        // The draft still holds the worker's dates
        $this->keyInLeave($aida, $worker)->call('submit')->assertHasErrors('returnBy');
        Livewire::actingAs($aida)->test(LeaveApplications::class)->set('status', 'draft')->assertSee($leave->reference_no)
            ->call('showApplication', $leave->id)
            ->assertSee('Returned for correction by Datuk Hamid on')->assertSee('Reason: Attach the flight ticket. It is a draft until it is sent for approval again.')
            ->assertSee(route('labour.leave.edit', $leave), false)->assertDontSee('Take back to draft');

        // Checked as a new one is, then sent again: the same reference, from the first step
        Livewire::actingAs($aida)->test(LeaveApplicationForm::class, ['leave' => $leave->fresh()])
            ->assertSee('Edit Leave Application '.$leave->reference_no)->assertSee('Returned for correction by Datuk Hamid on')->assertSee('Send for approval')
            ->set('leaveFrom', today()->subDay()->toDateString())->call('submit')->assertHasErrors('leaveFrom')
            ->set('leaveFrom', today()->addDays(12)->toDateString())->call('submit')->assertHasNoErrors()->assertRedirect(route('labour.leave'));
        $this->assertSame("Leave application {$leave->reference_no} for Ram Bahadur Rai sent for approval again: Checked by HR (Chong Mei Ling).", session('toast'));
        $this->assertSame(['pending', today()->addDays(12)->toDateString()], [$leave->fresh()->status, $leave->fresh()->leave_from->toDateString()]);
        $this->assertSame([['returned', 1], ['pending', 2]], $this->roundsOf($leave));

        // Whoever decides it now is told it was sent before, and why it came back; then it is approved
        Livewire::actingAs($chong)->test(Notifications::class)->call('showRequest', $leave->fresh()->approvalRequest->id)
            ->assertSee('Sent again (round 2)')->assertSee('Attach the flight ticket.')->call('approve')->assertHasNoErrors();
        $leave->fresh()->approvalRequest->approve($ceo);
        $this->assertSame('approved', $leave->fresh()->status);
        Livewire::actingAs($aida)->test(LeaveApplications::class)->call('showApplication', $leave->id)
            ->assertSeeInOrder(['Round 2. Approved by Datuk Hamid on', 'Round 1. Returned by Datuk Hamid on', 'Attach the flight ticket.']);
    }

    public function test_whoever_sent_leave_takes_it_back_while_it_waits_and_a_draft_is_cancelled_or_sent_once(): void
    {
        $ceo = $this->ceo();
        [$aida, $faizal] = [$this->staff(), $this->staff('Faizal')];
        $viewOnly = $this->staff('Viewer', ['view_only_modules' => ['labour']]);
        $worker = $this->worker($this->contractor(), 'Ram Bahadur Rai');
        $leave = $this->applyForLeave($aida, $worker);

        foreach ([$faizal, $ceo] as $user) {
            Livewire::actingAs($user)->test(LeaveApplications::class)->assertDontSee('Take back to draft')->call('act', $leave->id, 'take-back')->assertForbidden();
        }
        Livewire::actingAs($aida)->test(LeaveApplications::class)->assertSee('Take back to draft')
            ->call('act', $leave->id, 'take-back')->assertSee("Take back leave {$leave->reference_no}?")
            ->call('takeBack')->assertHasNoErrors()->assertDontSee('Take back to draft');
        $this->assertSame(['draft', 0, 0], [$leave->fresh()->status, $ceo->unreadNotifications()->count(), ApprovalRequest::waitingForDecisionBy($ceo)->count()]);
        $this->assertSame([['taken_back', 1]], $this->roundsOf($leave));

        // Any staff who may change Labour send it again; not twice from a page left open
        $this->actingAs($viewOnly)->get(route('labour.leave.edit', $leave))->assertForbidden();
        [$page, $stale] = [Livewire::actingAs($faizal)->test(LeaveApplicationForm::class, ['leave' => $leave->fresh()]), Livewire::actingAs($faizal)->test(LeaveApplicationForm::class, ['leave' => $leave->fresh()])];
        $page->call('submit')->assertHasNoErrors();
        $stale->call('submit')->assertForbidden();
        $this->assertSame([['taken_back', 1], ['pending', 2]], $this->roundsOf($leave));
        $this->assertSame(['Aida Kamaruddin', 'Faizal'], [$leave->fresh()->applied_by, $leave->fresh()->approvalRequest->requested_by_name]);

        // Decided meanwhile: too late to take back
        $tooLate = Livewire::actingAs($faizal)->test(LeaveApplications::class)->call('act', $leave->id, 'take-back');
        $leave->fresh()->approvalRequest->returnForCorrection($ceo, 'Wrong dates.');
        $tooLate->call('takeBack')->assertHasNoErrors();
        $this->assertSame([['taken_back', 1], ['returned', 2]], $this->roundsOf($leave));

        // A draft that isn't needed any more is cancelled, which frees the worker's dates
        Livewire::actingAs($aida)->test(LeaveApplications::class)->call('act', $leave->id, 'cancel')->set('decisionNote', 'Not travelling.')->call('cancel')->assertHasNoErrors();
        $this->assertSame('cancelled', $leave->fresh()->status);
        $this->keyInLeave($aida, $worker)->call('submit')->assertHasNoErrors();
    }

    // ----- Special Pass -----

    public function test_a_special_pass_application_returned_for_correction_keeps_its_workers_and_is_edited_and_sent_again(): void
    {
        $ceo = $this->ceo();
        $aida = $this->staff();
        $contractor = $this->contractor();
        [$ram, $hari, $dil, $gopal] = array_map(fn (string $name) => $this->worker($contractor, $name), ['Ram Bahadur Rai', 'Hari Magar', 'Dil Tamang', 'Gopal Thapa']);
        [$renewal, $dilsRenewal] = array_map(function (Worker $worker) use ($contractor): PermitRenewal {
            $renewal = PermitRenewal::create([
                'workorder_no' => PermitRenewal::nextWorkorderNo(today()), 'contractor_id' => $contractor->id, 'branch' => 'KL', 'status' => 'draft',
                'submitted_at' => today(), 'attending_officer' => 'Aida Kamaruddin', 'created_by' => 'Aida Kamaruddin', 'sender_name' => 'Encik Izzat', 'sender_phone' => '012',
            ]);
            $renewal->addWorkers([$worker]);

            return $renewal;
        }, [$hari, $dil]);
        $application = $this->applyForPasses($aida, $contractor, [$ram, $hari, $gopal]);
        $hariPass = $application->passes->firstWhere('worker_id', $hari->id);
        $ramPass = $application->passes->firstWhere('worker_id', $ram->id);
        $this->assertSame($hariPass->id, $renewal->workers()->sole()->special_pass_id);

        $this->actingAs($aida)->get(route('contractors.special-passes.edit', [$contractor, $application]))->assertForbidden();
        Livewire::actingAs($ceo)->test(Notifications::class)->call('showRequest', $application->approvalRequest->id)
            ->set('decisionNote', 'Hari has a valid permit.')->call('returnForCorrection')->assertHasNoErrors();

        // A draft: its workers are still held, its passes and their renewals still linked
        $application->refresh();
        $this->assertSame(['draft', 'Draft', true], [$application->status(), $application->statusLabel(), $application->isOpen()]);
        $this->assertEqualsCanonicalizing([$ram->id, $hari->id, $gopal->id], $contractor->workerIdsWithOpenPass());
        $this->assertSame(['draft', $hariPass->id], [$hariPass->fresh()->status(), $renewal->workers()->sole()->special_pass_id]);
        Livewire::actingAs($aida)->test(ContractorShow::class, ['contractor' => $contractor])->call('viewApplication', $application->id)
            ->assertSee('0 pending approval, 1 draft to send again.')->assertSee('Reason: Hari has a valid permit. It is a draft until it is sent for approval again.')
            ->assertSee(route('contractors.special-passes.edit', [$contractor, $application]), false)->assertDontSee('startTakeBack', false);

        // Meanwhile Gopal left, so is left out by name, and Ram has a new passport
        $gopal->update(['status' => 'inactive', 'substatus' => 'Runaway']);
        $ram->update(['passport_no' => 'NEW1234567']);
        $form = Livewire::actingAs($aida)->test(SpecialPassForm::class, ['contractor' => $contractor, 'application' => $application])
            ->assertSee('Edit Special Pass Application '.$application->reference_no)->assertSet('reason', 'FOMEMA appeal')
            ->assertSet('workerIds', [(string) $hari->id, (string) $ram->id])
            ->assertSee('Left out: Gopal Thapa (no longer an active worker of this contractor).')->assertSee('Send for approval (2)');
        $form->set('workerIds', [])->call('submit')->assertHasErrors('workerIds');
        $form->set('workerIds', [(string) $gopal->id])->call('submit')->assertHasErrors('workerIds.0');

        // Hari is left out and Dil added: each renewal follows, with a note in its log
        $form->set('workerIds', [(string) $ram->id, (string) $dil->id])->set('reason', 'FOMEMA appeal, second round')->call('submit')
            ->assertHasNoErrors()->assertRedirect(route('contractors.show', [$contractor, 'tab' => 'special-pass']));
        $this->assertSame("Special pass application {$application->reference_no} sent for approval again: Approved by CEO (Datuk Hamid).", session('toast'));
        $application->refresh();
        $this->assertSame(['pending', 'FOMEMA appeal, second round'], [$application->status(), $application->reason]);
        $this->assertSame([[$ram->id, 'NEW1234567'], [$dil->id, $dil->passport_no]], $application->passes()->reorder('id')->get()->map(fn ($pass) => [$pass->worker_id, $pass->passport_no])->all());
        $this->assertSame($ramPass->id, $application->passes->firstWhere('worker_id', $ram->id)->id);
        $this->assertNull($renewal->workers()->sole()->special_pass_id);
        $this->assertSame("Hari Magar was left out of Special Pass {$application->reference_no}, so it is no longer linked here.", $renewal->logs()->latest('id')->value('remarks'));
        $this->assertSame($application->passes->firstWhere('worker_id', $dil->id)->id, $dilsRenewal->workers()->sole()->special_pass_id);
        $this->assertEqualsCanonicalizing([$ram->id, $dil->id], $contractor->workerIdsWithOpenPass());
        $this->assertSame([['returned', 1], ['pending', 2]], $this->roundsOf($application));

        // Approved in its second round, it issues the passes it has now
        $application->approvalRequest->approve($ceo);
        $this->assertSame(['active', 2], [$application->fresh()->status(), $application->passes()->whereNotNull('pass_no')->count()]);
    }

    public function test_whoever_sent_a_special_pass_application_takes_it_back_and_withdrawing_the_draft_frees_its_workers(): void
    {
        $ceo = $this->ceo();
        [$aida, $faizal] = [$this->staff(), $this->staff('Faizal')];
        $viewOnly = $this->staff('Viewer', ['view_only_modules' => ['contractor']]);
        $contractor = $this->contractor();
        $ram = $this->worker($contractor, 'Ram Bahadur Rai');
        $application = $this->applyForPasses($aida, $contractor, [$ram]);

        Livewire::actingAs($faizal)->test(ContractorShow::class, ['contractor' => $contractor])->set('tab', 'special-pass')->assertDontSee('Take back to draft')
            ->call('startTakeBack', $application->id)->assertForbidden();
        Livewire::actingAs($faizal)->test(ContractorShow::class, ['contractor' => $contractor])
            ->call('viewApplication', $application->id)->call('takeBack')->assertForbidden();
        Livewire::actingAs($aida)->test(ContractorShow::class, ['contractor' => $contractor])->set('tab', 'special-pass')->assertSee('Take back to draft')
            ->call('startTakeBack', $application->id)->assertSee("Take back special pass application {$application->reference_no}?")
            ->call('takeBack')->assertHasNoErrors()->assertDontSee('Take back to draft');
        $this->assertSame(['draft', 0], [$application->fresh()->status(), $ceo->unreadNotifications()->count()]);
        $this->assertSame([$ram->id], $contractor->workerIdsWithOpenPass());

        // Only on its own contractor, only by those who may change Contractor, and only once
        $this->actingAs($viewOnly)->get(route('contractors.special-passes.edit', [$contractor, $application]))->assertForbidden();
        $this->actingAs($faizal)->get(route('contractors.special-passes.edit', [$this->contractor('Bina Jaya Sdn. Bhd.'), $application]))->assertNotFound();
        $this->get(route('contractors.special-passes.edit', [$contractor, $application]))->assertOk()->assertSee('Taken back by Aida Kamaruddin on');
        $forms = array_map(fn () => Livewire::actingAs($faizal)->test(SpecialPassForm::class, ['contractor' => $contractor, 'application' => $application->fresh()]), [1, 2]);
        $forms[0]->call('submit')->assertHasNoErrors();
        $forms[1]->call('submit')->assertForbidden();
        $this->assertSame([['taken_back', 1], ['pending', 2]], $this->roundsOf($application));

        // Withdrawn as a draft: its worker can be on another application
        $application->fresh()->approvalRequest->takeBack($faizal);
        Livewire::actingAs($faizal)->test(ContractorShow::class, ['contractor' => $contractor])->call('cancelApplication', $application->id);
        $this->assertSame(['cancelled', []], [$application->fresh()->status(), $contractor->workerIdsWithOpenPass()]);
        $this->actingAs($faizal)->get(route('contractors.special-passes.edit', [$contractor, $application]))->assertForbidden();
        $this->applyForPasses($faizal, $contractor, [$ram]);
    }

    // ----- Reject on or off -----

    public function test_reject_is_switched_on_or_off_for_each_kind_and_counts_at_once(): void
    {
        $ceo = $this->ceo();
        $admin = $this->superAdmin();
        $leave = $this->applyForLeave($this->staff(), $this->worker($this->contractor(), 'Ram Bahadur Rai'));
        $flow = ApprovalFlow::ofType('leave');
        $this->assertSame(['leave', 'local_transfer', 'special_pass'], ApprovalFlow::where('can_reject', true)->pluck('type')->sort()->values()->all());

        Livewire::actingAs($admin)->test(ApprovalSteps::class)->assertSet("rejects.{$flow->id}", true)
            ->set("rejects.{$flow->id}", false)->assertHasNoErrors();
        $this->assertFalse($flow->fresh()->can_reject);
        $entry = ActivityLog::where('subject_type', $flow->getMorphClass())->sole();
        $this->assertSame($admin->id, $entry->user_id);

        // A request already waiting: its approver can only approve or return it
        Livewire::actingAs($ceo)->test(Notifications::class)->call('showRequest', $leave->approvalRequest->id)
            ->assertSee('Return for correction')->assertDontSee('wire:click="reject"', false)
            ->set('decisionNote', 'No.')->call('reject')->assertForbidden();
        $this->assertSame('pending', $leave->fresh()->status);

        Livewire::actingAs($admin)->test(ApprovalSteps::class)->assertSet("rejects.{$flow->id}", false)->set("rejects.{$flow->id}", true)->assertHasNoErrors();
        $leave->fresh()->approvalRequest->reject($ceo, 'Needed on site.');
        $this->assertSame('rejected', $leave->fresh()->status);

        // The others start with it off: each can be switched on
        $this->assertSame(3, ApprovalFlow::where('can_reject', true)->count());
        foreach (ApprovalFlow::where('can_reject', false)->get() as $flow) {
            Livewire::actingAs($admin)->test(ApprovalSteps::class)->set("rejects.{$flow->id}", true)->assertHasNoErrors();
        }
        $this->assertSame(count(ApprovalFlow::TYPES), ApprovalFlow::where('can_reject', true)->count());
    }

    public function test_a_draft_that_can_no_longer_be_approved_is_not_left_waiting_at_a_step(): void
    {
        $this->ceo();
        $aida = $this->staff();
        $leave = $this->applyForLeave($aida, $this->worker($this->contractor(), 'Ram Bahadur Rai'));
        $request = $leave->approvalRequest;
        $request->takeBack($aida);

        $this->assertSame(0, ApprovalFlowStep::whereKey($request->steps->sole()->approval_flow_step_id)->sole()->waitingRequests()->count());
        $this->assertSame('The application is no longer pending.', $leave->fresh()->approvalCheck());
    }
}
