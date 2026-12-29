<?php

namespace Tests\Feature;

use App\Livewire\Configuration\ApprovalSteps;
use App\Livewire\Labour\LeaveApplicationForm;
use App\Livewire\Labour\LeaveApplications;
use App\Livewire\NotificationBell;
use App\Livewire\Notifications\Index as Notifications;
use App\Livewire\Users\Form as UserForm;
use App\Livewire\Users\Index as UsersIndex;
use App\Models\ActivityLog;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\User;
use App\Notifications\ApprovalDecided;
use App\Notifications\ApprovalRequested;
use App\Notifications\ApproverChanged;
use App\Notifications\StepDecidedForYou;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** Leave and Special Pass applications run on their approval setup (Configuration > Approval Steps), step by step. */
class ApprovalEngineTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(string $name = 'Redzuan Rahman'): User
    {
        return User::factory()->create(['name' => $name, 'role' => User::ROLE_SUPER_ADMIN, 'modules' => null]);
    }

    private function ceo(): User
    {
        return User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
    }

    /** Staff who only open Labour. */
    private function officer(string $name, array $attributes = []): User
    {
        return User::factory()->create(['name' => $name, 'modules' => ['labour'], ...$attributes]);
    }

    /** A step before the last one of the Leave card, approved by $approver. */
    private function leaveStep(string $name, User $approver): ApprovalFlowStep
    {
        return ApprovalFlow::ofType('leave')->addStep($name, $approver, $this->superAdmin('Setting Up'));
    }

    /** $by applies for leave on the leave page. */
    private function applyForLeave(User $by): LeaveApplication
    {
        static $n = 0;
        $n++;
        $contractor = Contractor::create([
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => 'Mega Bina Sdn. Bhd.', 'ssm_no' => "S{$n}",
            'cidb_grade' => 'G5', 'cidb_expires_at' => today()->addYears(2), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'PIC', 'phone' => '012', 'workers' => 0, 'status' => 'active', 'registered_at' => today()->subYears(3),
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(),
        ]);
        $worker = $contractor->workerRecords()->create([
            'name' => "Worker {$n}", 'passport_no' => sprintf('B%07d', $n), 'nationality' => 'Nepal', 'permit_no' => sprintf('EP%018d', $n),
            'permit_expires_at' => today()->addYear(), 'passport_expires_at' => today()->addYears(3), 'entered_at' => today()->subYears(2),
        ]);

        Livewire::actingAs($by)->withQueryParams(['worker' => $worker->id])->test(LeaveApplicationForm::class)
            ->set('leaveReason', 'Annual home leave')->set('destination', 'Pokhara, Nepal')
            ->set('leaveFrom', today()->addDays(10)->toDateString())->set('returnBy', today()->addDays(30)->toDateString())
            ->set('transport', 'flight')->set('exitPoint', 'Kuala Lumpur International Airport, Terminal 1')
            ->call('submit')->assertHasNoErrors();

        return LeaveApplication::latest('id')->first();
    }

    /** @return list<array{0: string, 1: string}> */
    private function chainOf(LeaveApplication $leave): array
    {
        return array_map(fn (array $link) => [$link['name'], $link['state']], $leave->approvalRequest->fresh()->chain());
    }

    public function test_a_step_added_before_the_ceo_is_decided_first_by_its_approver_then_the_ceo(): void
    {
        $ceo = $this->ceo();
        [$aida, $chong] = [$this->officer('Aida Kamaruddin'), $this->officer('Chong Mei Ling')];

        // Super Admin adds the step on the Leave card: it goes before the last one
        Livewire::actingAs($this->superAdmin())->test(ApprovalSteps::class)
            ->call('startAdd', ApprovalFlow::ofType('leave')->id)
            ->set('stepName', 'Checked by  HR')->set('approver', (string) $chong->id)->call('save')->assertHasNoErrors()
            ->assertSeeInOrder(['Leave application', 'Checked by HR', 'Chong Mei Ling', 'Approved by CEO', 'Datuk Hamid']);
        $chong->notifications()->delete(); // told they approve it from now on

        $leave = $this->applyForLeave($aida);
        $this->assertSame([['Aida Kamaruddin', 'done'], ['Chong Mei Ling', 'waiting'], ['Datuk Hamid', 'upcoming']], $this->chainOf($leave));

        // Only Chong is asked; the CEO neither sees nor can decide it yet
        $this->assertSame([1, 0], [$chong->unreadNotifications()->count(), $ceo->notifications()->count()]);
        $this->assertStringContainsString('Your step: Checked by HR.', $chong->notifications()->sole()->data['text']);
        Livewire::actingAs($ceo)->test(Notifications::class)->assertDontSee($leave->reference_no)
            ->call('showRequest', $leave->approvalRequest->id)->assertForbidden();
        $this->assertSame(['Pending HR', 'amber'], $leave->approvalRequest->statusFor($aida));

        // It waits for Chong, whose list starts on it; approved, it goes on to the CEO, and Aida isn't told yet
        $this->assertSame(1, Livewire::actingAs($chong)->test(NotificationBell::class)->instance()->pendingApprovals);
        Livewire::actingAs($chong)->test(Notifications::class)->set('tab', 'approvals')
            ->assertSet('requestStatus', 'waiting')->assertSee('Approval Requests')->assertSee($leave->reference_no)
            ->call('showRequest', $leave->approvalRequest->id)->set('decisionNote', 'Dates checked.')->call('approve')->assertHasNoErrors();
        $this->assertSame(['pending', 'pending'], [$leave->fresh()->status, $leave->approvalRequest->fresh()->status]);
        $this->assertSame([['Aida Kamaruddin', 'done'], ['Chong Mei Ling', 'done'], ['Datuk Hamid', 'waiting']], $this->chainOf($leave));
        $this->assertSame([0, 1, 0], [$chong->unreadNotifications()->count(), $ceo->unreadNotifications()->count(), $aida->notifications()->count()]);
        $this->assertSame(['Checked by you', 'sky'], $leave->approvalRequest->fresh()->statusFor($chong));
        $this->assertFalse($leave->fresh()->isDraft());

        Livewire::actingAs($ceo)->test(Notifications::class)->assertSee($leave->reference_no)
            ->call('showRequest', $leave->approvalRequest->id)->assertSee('Chong Mei Ling')->call('approve')->assertHasNoErrors();
        $this->assertSame(['approved', 'Datuk Hamid'], [$leave->fresh()->status, $leave->fresh()->decided_by]);
        $this->assertSame([ApprovalDecided::class], $aida->notifications()->pluck('type')->all());
        $this->assertSame([['approved', 'approver', 'Dates checked.'], ['approved', 'approver', null]],
            $leave->approvalRequest->fresh()->steps->map(fn (ApprovalRequestStep $step) => [$step->outcome, $step->capacity, $step->note])->all());
    }

    public function test_a_rejection_at_the_first_step_ends_it(): void
    {
        $ceo = $this->ceo();
        [$aida, $chong] = [$this->officer('Aida Kamaruddin'), $this->officer('Chong Mei Ling')];
        $this->leaveStep('Checked by HR', $chong);
        $leave = $this->applyForLeave($aida);

        Livewire::actingAs($chong)->test(Notifications::class)->call('showRequest', $leave->approvalRequest->id)
            ->set('decisionNote', 'No ticket attached.')->call('reject')->assertHasNoErrors();

        $this->assertSame(['rejected', 'No ticket attached.'], [$leave->fresh()->status, $leave->fresh()->decision_note]);
        $this->assertSame([['Aida Kamaruddin', 'done'], ['Chong Mei Ling', 'rejected'], ['Not reached', 'unreached']], $this->chainOf($leave));
        $this->assertSame('Rejected by Chong Mei Ling: No ticket attached.', $aida->notifications()->sole()->data['text']);
        $this->assertSame(0, $ceo->notifications()->count());
    }

    public function test_a_super_admin_decides_the_ceos_step_for_them_marked_logged_and_told(): void
    {
        $ceo = $this->ceo();
        $admin = $this->superAdmin();
        $aida = $this->officer('Aida Kamaruddin');
        $leave = $this->applyForLeave($aida);

        // Nothing waits for them, but every request is in their list to decide
        Livewire::actingAs($admin)->test(Notifications::class)->set('tab', 'approvals')->assertSet('requestStatus', '')
            ->assertSee($leave->reference_no)->assertSee('Pending CEO')
            ->call('showRequest', $leave->approvalRequest->id)->assertSee('You are deciding for Datuk Hamid')
            ->call('approve')->assertHasNoErrors();

        $step = $leave->approvalRequest->fresh()->steps->sole();
        $this->assertSame(['Redzuan Rahman', 'Datuk Hamid', 'super_admin'], [$step->decided_by_name, $step->on_behalf_of_name, $step->capacity]);
        $this->assertSame(['approved', 'Redzuan Rahman'], [$leave->fresh()->status, $leave->fresh()->decided_by]);
        $entry = ActivityLog::where('subject_type', $step->getMorphClass())->sole();
        $this->assertSame([$admin->id, $ceo->id, "Leave application {$leave->reference_no} · Approved by CEO"], [$entry->user_id, $entry->on_behalf_of_id, $entry->subject_name]);

        // Aida is told who approved it for whom; the CEO too, whose list says so
        $this->assertStringStartsWith('Approved by Redzuan Rahman for Datuk Hamid.', $aida->notifications()->sole()->data['text']);
        $this->assertStringStartsWith('Redzuan Rahman (Super Admin) approved “Approved by CEO” for you on ', $ceo->notifications()->where('type', StepDecidedForYou::class)->sole()->data['text']);
        Livewire::actingAs($ceo)->test(Notifications::class)->set('requestStatus', '')->assertSee('Decided for you by Redzuan Rahman (Super Admin)');
        $this->assertSame('for Datuk Hamid · Super Admin', $leave->approvalRequest->fresh()->chain()[1]['mark']);
    }

    public function test_the_first_decision_counts_and_a_later_one_never_falls_on_the_next_step(): void
    {
        $ceo = $this->ceo();
        $admin = $this->superAdmin();
        $chong = $this->officer('Chong Mei Ling');
        $this->leaveStep('Checked by HR', $chong);
        $leave = $this->applyForLeave($this->officer('Aida Kamaruddin'));
        $open = fn (User $user) => Livewire::actingAs($user)->test(Notifications::class)->call('showRequest', $leave->approvalRequest->id);

        // The Super Admin has it open at Chong's step as Chong decides it: their decision isn't taken as the CEO's
        $page = $open($admin);
        $readBefore = ApprovalRequest::with('steps')->find($leave->approvalRequest->id);
        $open($chong)->call('approve')->assertHasNoErrors();
        Livewire::actingAs($admin);
        $page->call('approve')->assertHasErrors('decisionNote')->assertSee('Already decided by Chong Mei Ling on ');
        // Nor when both decide in the same moment, so the page still saw Chong's step waiting
        $this->assertStringStartsWith('Already decided by Chong Mei Ling on ', $readBefore->approve($admin));
        $this->assertSame(['approved', null], $leave->approvalRequest->fresh()->steps->pluck('outcome')->all());

        // Shown as it stands now, they may decide the next one
        $page->call('approve')->assertHasNoErrors();
        $this->assertSame('approved', $leave->fresh()->status);

        // Decided already: a request read before it was changes nothing
        $stale = ApprovalRequest::with('steps')->find($leave->approvalRequest->id);
        $this->assertStringStartsWith('Already decided by Redzuan Rahman on ', $stale->reject($ceo, 'Too late.'));
        $this->assertSame('approved', $leave->fresh()->status);
    }

    public function test_only_an_approver_who_may_still_approve_decides_viewing_the_module_only_is_enough(): void
    {
        $this->ceo();
        $chong = $this->officer('Chong Mei Ling', ['view_only_modules' => ['labour']]);
        $this->leaveStep('Checked by HR', $chong);
        $leave = $this->applyForLeave($this->officer('Aida Kamaruddin'));
        $request = fn () => ApprovalRequest::find($leave->approvalRequest->id);

        $this->assertTrue($request()->canBeDecidedBy($chong));
        foreach ([['modules' => ['vdr']], ['access_until' => today()->subDay()], ['deactivated_at' => now()]] as $change) {
            $was = array_map(fn (string $field) => $chong->getAttribute($field), array_combine(array_keys($change), array_keys($change)));
            $chong->forceFill($change)->save();
            $this->assertFalse($request()->canBeDecidedBy($chong), json_encode($change));
            $this->assertSame(0, ApprovalRequest::waitingForDecisionBy($chong)->count());
            $chong->forceFill($was)->save();
        }
        $this->assertSame(1, ApprovalRequest::waitingForDecisionBy($chong)->count());

        // The CEO needs no module, until their position is no longer CEO
        $request()->approve($chong);
        $ceo = User::ceo();
        $this->assertTrue($request()->canBeDecidedBy($ceo));
        $ceo->update(['rank' => 'general_manager']);
        $this->assertFalse($request()->canBeDecidedBy($ceo->fresh()));
        $this->assertTrue($request()->canBeDecidedBy($this->superAdmin()));
    }

    public function test_a_new_approver_takes_over_what_waits_and_both_are_told(): void
    {
        $this->ceo();
        [$chong, $lim] = [$this->officer('Chong Mei Ling'), $this->officer('Lim Siew Peng')];
        $step = $this->leaveStep('Checked by HR', $chong);
        $leave = $this->applyForLeave($this->officer('Aida Kamaruddin'));
        $this->travel(1)->hours();

        Livewire::actingAs($this->superAdmin())->test(ApprovalSteps::class)
            ->call('startEdit', $step->id)->assertSet('stepName', 'Checked by HR')->assertSee('1 request waits at this step now.')
            ->set('stepName', 'Checked by Admin')->set('approver', (string) $lim->id)->call('save')->assertHasNoErrors();

        // The waiting request keeps the step's name as it was sent, and is Lim's now
        $request = $leave->approvalRequest->fresh();
        $this->assertSame([false, true], [$request->canBeDecidedBy($chong), $request->canBeDecidedBy($lim)]);
        $this->assertSame(['Checked by HR', 'approver changed from Chong Mei Ling on '.today()->format('d M Y')], [$request->steps->first()->name, $request->chain()[1]['mark']]);
        $this->assertContains('You no longer approve Leave application: Checked by Admin', $chong->unreadNotifications()->get()->pluck('data.title')->all());
        $this->assertSame(0, $chong->unreadNotifications()->where('type', ApprovalRequested::class)->count());
        $this->assertEqualsCanonicalizing([ApproverChanged::class, ApprovalRequested::class], $lim->unreadNotifications()->pluck('type')->all());
        $this->assertSame([[null, 'Chong Mei Ling'], ['Chong Mei Ling', 'Lim Siew Peng']], $step->changes->map(fn ($change) => [$change->from_name, $change->to_name])->all());

        // Deleted while one waits at it: that one still finishes on it, new applications go without
        Livewire::actingAs($this->superAdmin('Second Admin'))->test(ApprovalSteps::class)->call('delete', $step->id)
            ->assertSee('Deleted: 1 request sent before still waits at it');
        $this->assertNotNull($step->fresh()->retired_at);
        $this->assertNull($request->fresh()->approve($lim));
        $this->assertSame('Approved by CEO', $request->fresh()->currentStep()->name);
        $this->assertSame(['Approved by CEO'], $this->applyForLeave($lim)->approvalRequest->steps->pluck('name')->all());
    }

    public function test_the_cards_take_only_those_who_may_approve_and_every_kind_keeps_a_step(): void
    {
        $ceo = $this->ceo();
        $chong = $this->officer('Chong Mei Ling');
        $vdrOnly = User::factory()->create(['name' => 'Faizal Rahim', 'modules' => ['vdr']]);
        $admin = $this->superAdmin();
        $leave = ApprovalFlow::ofType('leave');
        $page = Livewire::actingAs($admin)->test(ApprovalSteps::class);

        $page->call('delete', $leave->steps()->sole()->id);
        $this->assertSame(1, $leave->steps()->count());

        $page->call('startAdd', $leave->id);
        $this->assertEqualsCanonicalizing([$ceo->id, $chong->id], $page->instance()->approvers->pluck('id')->all());
        $page->call('save')->assertHasErrors(['stepName', 'approver'])
            ->set('stepName', 'approved by ceo')->set('approver', (string) $vdrOnly->id)->call('save')->assertHasErrors(['stepName', 'approver'])
            ->set('stepName', 'Checked by HR')->set('approver', (string) $chong->id)->call('save')->assertHasNoErrors();

        // Moved after the CEO's step: now the last, the final approval
        $page->call('move', $leave->steps()->first()->id, 1);
        $this->assertSame(['Approved by CEO', 'Checked by HR'], $leave->steps()->pluck('name')->all());
        $this->assertSame(['created', 'updated'], ActivityLog::where('subject_name', 'Leave application: Checked by HR')->orderBy('id')->pluck('action')->all());
        $page->call('delete', $leave->steps()->skip(1)->first()->id); // never sent on: deleted for good
        $this->assertSame(1, $leave->allSteps()->count());

        // A renewal's too: its approvers open Renewal
        $renewal = ApprovalFlow::ofType('permit_renewal');
        $renewals = $this->officer('Lim Siew Peng', ['modules' => ['renewal'], 'view_only_modules' => ['renewal']]);
        $page = Livewire::actingAs($admin)->test(ApprovalSteps::class)->call('startAdd', $renewal->id);
        $this->assertEqualsCanonicalizing([$ceo->id, $renewals->id], $page->instance()->approvers->pluck('id')->all());
        $page->call('delete', $renewal->steps()->first()->id);
        $this->assertSame(['hou_verified', 'ceo_approved'], $renewal->steps()->pluck('legacy_key')->all());
        Livewire::actingAs($chong)->test(ApprovalSteps::class)->assertForbidden();
    }

    public function test_one_person_may_do_two_steps_even_of_their_own_application_and_the_chain_says_so(): void
    {
        $this->nameApprover('leave', $chong = $this->officer('Chong Mei Ling'));
        $this->leaveStep('Checked by HR', $chong);
        $leave = $this->applyForLeave($chong);

        $this->assertNull($leave->approvalRequest->approve($chong));
        $this->assertNull($leave->approvalRequest->fresh()->approve($chong));

        $this->assertSame('approved', $leave->fresh()->status);
        $this->assertSame([null, 'also sent it', 'also sent it · also did Checked by HR'], array_column($leave->approvalRequest->fresh()->chain(), 'mark'));
        $this->assertSame(0, $chong->notifications()->where('type', ApprovalDecided::class)->count());
    }

    public function test_a_leave_decided_while_its_cancel_was_open_is_not_cancelled_as_pending(): void
    {
        $ceo = $this->ceo();
        $aida = $this->officer('Aida Kamaruddin');
        $leave = $this->applyForLeave($aida);
        $page = Livewire::actingAs($aida)->test(LeaveApplications::class)->call('act', $leave->id, 'cancel')->set('decisionNote', 'Not travelling');

        $leave->approvalRequest->reject($ceo, 'Needed on site.');
        Livewire::actingAs($aida);
        $page->call('cancel');

        $this->assertSame(['rejected', 'rejected'], [$leave->fresh()->status, $leave->approvalRequest->fresh()->status]);
    }

    public function test_users_asks_before_a_change_that_stops_someone_approving(): void
    {
        $ceo = $this->ceo();
        ApprovalFlowStep::whereNull('approver_id')->update(['approver_id' => $ceo->id]);
        $admin = $this->superAdmin();
        $chong = $this->onStatusList($this->officer('Chong Mei Ling', ['modules' => ['labour', 'vdr']]), 'vdr.mark_done');
        $this->leaveStep('Checked by HR', $chong);
        $form = fn () => Livewire::actingAs($admin)->test(UserForm::class, ['user' => $chong->fresh()]);

        // Not in the way of a change that takes nothing from them
        $form()->assertSee('Checked by HR: Leave application')
            ->set('viewOnly', ['labour'])->call('submit')->assertRedirect(route('users.index'));

        $page = $form()->set('modules', ['contractor'])->call('submit')->assertNoRedirect()
            ->assertSee('They no longer approve')->assertSee('Leave application: Checked by HR')
            ->assertSee('They can no longer tick')->assertSee('VDR batch: Mark as done');
        $this->assertSame(['labour', 'vdr'], $chong->fresh()->modules);

        // A last day: from the day after
        $form()->set('accessUntil', today()->addWeek()->toDateString())->call('submit')->assertNoRedirect()
            ->assertSee('They no longer approve, after '.today()->addWeek()->format('d M Y'));

        // Saved anyway: Super Admins are told the step has no one to decide it
        $page->call('submit', true)->assertRedirect(route('users.index'));
        $this->assertSame(['contractor'], $chong->fresh()->modules);
        $alert = $admin->notifications()->where('data->title', 'An approval step has no one to decide it')->sole()->data;
        $this->assertStringContainsString("Leave application: Checked by HR (Chong Mei Ling doesn't open Labour).", $alert['text']);

        $chong->update(['modules' => ['labour']]);
        Livewire::actingAs($admin)->test(UsersIndex::class)->call('confirmDeactivate', $chong->id)
            ->assertSee('They approve a step')->assertSee('Leave application: Checked by HR.');
    }

    public function test_the_switch_over_gives_every_earlier_request_its_round(): void
    {
        $this->withOldApprovalColumns();
        $ceo = $this->ceo();
        $aida = $this->officer('Aida Kamaruddin');
        $leaves = [];
        foreach (['pending', 'approved', 'withdrawn'] as $status) {
            $leaves[$status] = $this->applyForLeave($aida);
            // As it was before: one request, decided by the CEO, with no steps
            DB::table('approval_requests')->where('subject_id', $leaves[$status]->id)->update(['status' => $status, 'flow_type' => null, 'round' => null, 'reached_ceo_at' => now()->subDay()]
                + ($status === 'approved' ? ['decided_by' => $ceo->id, 'decided_by_name' => 'Datuk Hamid', 'decided_at' => now(), 'decision_note' => 'Safe trip.'] : []));
        }
        DB::table('approval_request_steps')->delete();
        ApprovalFlowStep::query()->update(['approver_id' => null]);
        $migration = include database_path('migrations/2026_12_24_111745_open_rounds_for_leave_and_special_pass.php');

        $migration->up();
        $migration->up(); // again: nothing more

        $this->assertSame(3, ApprovalRequestStep::count());
        $this->assertSame([['Aida Kamaruddin', 'done'], ['Datuk Hamid', 'waiting']], $this->chainOf($leaves['pending']));
        $this->assertSame([['Aida Kamaruddin', 'done'], ['Datuk Hamid', 'done']], $this->chainOf($leaves['approved']));
        $this->assertSame([['Aida Kamaruddin', 'done'], ['Not decided', 'withdrawn']], $this->chainOf($leaves['withdrawn']));
        $this->assertSame([1], ApprovalRequest::waitingForDecisionBy($ceo)->pluck('round')->all());
        $this->assertNull($leaves['pending']->approvalRequest->fresh()->approve($ceo));
        $this->assertSame('approved', $leaves['pending']->fresh()->status);
    }
}
