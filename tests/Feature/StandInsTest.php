<?php

namespace Tests\Feature;

use App\Livewire\Configuration\ApprovalSteps;
use App\Livewire\Configuration\StandIns;
use App\Livewire\NotificationBell;
use App\Livewire\Notifications\Index as Notifications;
use App\Livewire\Settings\Away;
use App\Livewire\Users\Form as UserForm;
use App\Livewire\Users\Index as UsersIndex;
use App\Models\ActivityLog;
use App\Models\ApprovalDelegation;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\User;
use App\Notifications\ApprovalRequested;
use App\Notifications\StandInNotice;
use App\Notifications\StepDecidedForYou;
use App\Support\MenuAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** An approver who is away names one stand-in for set dates (Settings > Away, Configuration > Stand-Ins): both can decide meanwhile. */
class StandInsTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(string $name = 'Redzuan Rahman'): User
    {
        return User::factory()->create(['name' => $name, 'role' => User::ROLE_SUPER_ADMIN, 'modules' => null]);
    }

    /** Named on the leave and Special Pass cards, with no module of their own. */
    private function ceo(): User
    {
        return User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
    }

    /** Staff who only open Labour. */
    private function officer(string $name, array $attributes = []): User
    {
        return User::factory()->create(['name' => $name, 'modules' => ['labour'], ...$attributes]);
    }

    private function generalManager(array $attributes = []): User
    {
        return User::factory()->create(['name' => 'Nor Azman', 'role' => User::ROLE_MANAGEMENT, 'rank' => 'general_manager', 'modules' => ['labour', 'contractor', 'local-transfer', 'vdr', 'renewal'], ...$attributes]);
    }

    /** A first step on the Leave card, approved by $approver. */
    private function leaveStep(User $approver, string $name = 'Checked by HR'): ApprovalFlowStep
    {
        return ApprovalFlow::ofType('leave')->addStep($name, $approver, $approver);
    }

    /** A leave application sent for approval by $by, or by someone new. */
    private function leaveRequest(?User $by = null): ApprovalRequest
    {
        static $n = 0;
        $n++;
        $contractor = Contractor::create([
            'clab_id' => sprintf('CLAB9%05d', $n), 'registration_no' => "SR{$n}", 'name' => 'Mega Bina Sdn. Bhd.', 'ssm_no' => "SS{$n}",
            'cidb_grade' => 'G5', 'cidb_expires_at' => today()->addYears(2), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'PIC', 'phone' => '012', 'workers' => 0, 'status' => 'active', 'registered_at' => today()->subYears(3),
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(),
        ]);
        $worker = $contractor->workerRecords()->create([
            'name' => "Worker {$n}", 'passport_no' => sprintf('S%07d', $n), 'nationality' => 'Nepal', 'permit_no' => sprintf('SP%018d', $n),
            'permit_expires_at' => today()->addYears(2), 'passport_expires_at' => today()->addYears(3), 'entered_at' => today()->subYears(2),
        ]);
        $leave = LeaveApplication::create([
            'reference_no' => sprintf('LV-9%07d', $n), 'worker_id' => $worker->id, 'contractor_id' => $contractor->id, 'reason' => 'Annual home leave',
            'destination' => 'Pokhara, Nepal', 'leave_from' => today()->addDays(150), 'return_by' => today()->addDays(170), 'status' => 'pending',
            'applied_by' => 'Aida Kamaruddin', 'applied_at' => now(),
        ]);

        return ApprovalRequest::send($leave, $by ?? $this->officer("Sender {$n}"));
    }

    private function away(User $approver, User $standIn, ?int $from = 0, ?int $until = 6): ApprovalDelegation
    {
        return ApprovalDelegation::set($approver, $standIn, today()->addDays($from), today()->addDays($until), 'Annual leave', $approver);
    }

    /** @return list<string> */
    private function titles(User $user): array
    {
        return $user->notifications()->get()->pluck('data.title')->sort()->values()->all();
    }

    public function test_an_approver_names_a_stand_in_who_decides_on_those_days_marked_as_theirs(): void
    {
        $this->ceo();
        $admin = $this->superAdmin();
        [$chong, $lim] = [$this->officer('Chong Mei Ling'), $this->officer('Lim Siew Peng')];
        $this->leaveStep($chong);
        [$from, $until] = [today()->addDays(7), today()->addDays(11)];

        Livewire::actingAs($chong)->test(Away::class)->assertSee('Leave application: Checked by HR')
            ->call('start')->set('dates', ['start' => $from->toDateString(), 'end' => $until->toDateString()])
            ->set('standIn', (string) $lim->id)->set('reason', 'Annual  leave')->call('save')->assertHasNoErrors()
            ->assertSee('Lim Siew Peng stands in')->assertSee('Upcoming');

        $this->assertSame(['You stand in for Chong Mei Ling'], $this->titles($lim));
        $this->assertSame(['Chong Mei Ling named a stand-in'], $this->titles($admin));
        $this->assertStringContainsString("From {$from->format('d M Y')} to {$until->format('d M Y')}, you can decide", $lim->notifications()->sole()->data['text']);

        // The day before: not yet
        $request = $this->leaveRequest();
        $this->travelTo($from->copy()->subDay()->setTime(23, 0));
        $this->assertFalse($request->fresh()->canBeDecidedBy($lim));
        $this->assertFalse($request->fresh()->isVisibleTo($lim));
        $this->assertSame(0, ApprovalRequest::waitingForDecisionBy($lim)->count());

        // The first day and the last: both may. The day after: the approver alone
        foreach ([$from, $until] as $day) {
            $this->travelTo($day->copy()->setTime(9, 0));
            $this->assertSame(['approver', 'stand_in'], [$request->fresh()->capacityOf($chong), $request->fresh()->capacityOf($lim)]);
            $this->assertSame([1, 1], [ApprovalRequest::visibleTo($lim)->count(), ApprovalRequest::waitingForDecisionBy($lim)->count()]);
        }
        $this->travelTo($until->copy()->addDay()->setTime(0, 1));
        $this->assertSame(['approver', null], [$request->fresh()->capacityOf($chong), $request->fresh()->capacityOf($lim)]);
        $this->assertSame(0, ApprovalRequest::visibleTo($lim)->count());

        // On one of the days Lim decides it, from their own list
        $this->travelTo($from->copy()->addDay()->setTime(9, 0));
        $chong->notifications()->delete();
        Livewire::actingAs($lim)->test(Notifications::class)->set('tab', 'approvals')->assertSee('Approval Requests')->assertDontSee('My Requests')
            ->assertSee("You stand in for Chong Mei Ling until {$until->format('d M Y')}")
            ->call('showRequest', $request->id)->assertSee('You are deciding for Chong Mei Ling')->assertSee('as their stand-in')
            ->call('approve')->assertHasNoErrors();

        $step = $request->fresh()->steps->first();
        $this->assertSame(['approved', 'stand_in', 'Lim Siew Peng', 'Chong Mei Ling'], [$step->outcome, $step->capacity, $step->decided_by_name, $step->on_behalf_of_name]);
        $this->assertSame('for Chong Mei Ling · Stand-in', $request->fresh()->chain()[1]['mark']);
        $this->assertStringStartsWith('Lim Siew Peng (Stand-in) approved “Checked by HR” for you', $chong->notifications()->where('type', StepDecidedForYou::class)->sole()->data['text']);
        $this->assertSame([$lim->id, $chong->id], array_values(ActivityLog::where('subject_type', $step->getMorphClass())->sole()->only('user_id', 'on_behalf_of_id')));

        // It stays in Lim's list once the period is over, as a request they decided
        $this->travelTo($until->copy()->addWeek());
        $this->assertSame(['Checked by you', 'sky'], $request->fresh()->statusFor($lim));
        $this->assertSame(1, ApprovalRequest::visibleTo($lim)->count());
    }

    public function test_both_are_asked_and_the_first_decision_counts(): void
    {
        $this->ceo();
        [$chong, $lim] = [$this->officer('Chong Mei Ling'), $this->officer('Lim Siew Peng')];
        $this->leaveStep($chong);
        $this->away($chong, $lim);
        $request = $this->leaveRequest();

        $asked = fn (User $user) => $user->unreadNotifications()->where('type', ApprovalRequested::class)->get()->pluck('data.text')->all();
        $this->assertStringEndsWith('Your step: Checked by HR.', $asked($chong)[0]);
        $this->assertStringEndsWith('You stand in for Chong Mei Ling: Checked by HR.', $asked($lim)[0]);
        $this->assertSame('or Lim Siew Peng, standing in', $request->fresh()->chain()[1]['mark']);
        $this->assertSame('Checked by HR (Chong Mei Ling, or Lim Siew Peng standing in)', $request->sentToLabel());

        $page = Livewire::actingAs($lim)->test(Notifications::class)->call('showRequest', $request->id);
        $this->assertNull($request->fresh()->approve($chong));
        Livewire::actingAs($lim);
        $page->call('approve')->assertHasErrors('decisionNote');
        $this->assertStringStartsWith('Already decided by Chong Mei Ling on ', $page->errors()->first('decisionNote'));

        $this->assertSame(['approver', null], $request->fresh()->steps->pluck('capacity')->all());
        $this->assertSame([[], []], [$asked($chong), $asked($lim)]);

        // The notice stays in Lim's list, but the request is no longer theirs to open
        $notice = $lim->notifications()->where('type', ApprovalRequested::class)->sole();
        Livewire::actingAs($lim)->test(Notifications::class)->call('openNotification', $notice->id)->assertOk()->assertSet('requestId', null);
    }

    public function test_the_ceos_stand_in_is_a_general_manager_who_opens_the_modules_and_keeps_their_bell(): void
    {
        $ceo = $this->ceo();
        $manager = $this->generalManager(['name' => 'Manager Only', 'rank' => 'manager']);
        $labourOnly = $this->generalManager(['name' => 'Labour Only', 'modules' => ['labour']]);
        $azman = $this->generalManager(['view_only_modules' => ['labour', 'contractor', 'local-transfer', 'vdr', 'renewal']]);

        $page = Livewire::actingAs($ceo)->test(Away::class)->call('start')->set('dates', ['start' => today()->toDateString(), 'end' => today()->addDays(3)->toDateString()])->set('reason', 'Overseas');
        $this->assertSame(['Nor Azman'], $page->instance()->standIns->pluck('name')->all());
        $page->assertSee('Those whose position is General Manager')->assertSee('who open Contractor, Labour, Local Transfer, VDR and Renewal. Viewing only is enough.');
        $page->set('standIn', (string) $manager->id)->call('save')->assertHasErrors('standIn')->assertSee("Manager Only's position isn't General Manager")
            ->set('standIn', (string) $labourOnly->id)->call('save')->assertSee("Labour Only doesn't open Contractor.")
            ->set('standIn', (string) $azman->id)->call('save')->assertHasNoErrors();

        $request = $this->leaveRequest();
        $this->assertSame(1, Livewire::actingAs($azman)->test(NotificationBell::class)->instance()->pendingApprovals);
        $this->assertSame(['1 request to approve'], array_column(MenuAlerts::summary($azman), 'label'));
        Livewire::actingAs($azman)->test(Notifications::class)->assertSet('tab', 'notifications')->set('tab', 'approvals')
            ->assertSee('You stand in for Datuk Hamid')->call('showRequest', $request->id)->call('approve')->assertHasNoErrors();
        $this->assertSame('approved', $request->fresh()->subject->status);

        // The CEO, with no bell, reads it in their list
        Livewire::actingAs($ceo)->test(Notifications::class)->assertSee('Nor Azman stands in for you until')->set('requestStatus', '')->assertSee('Decided for you by Nor Azman (Stand-in)');

        // No longer General Manager: they can't decide the next one, and Super Admins are told
        $azman->update(['rank' => 'manager']);
        $this->assertFalse($this->leaveRequest()->fresh()->canBeDecidedBy($azman));
        $admin = $this->superAdmin();
        User::alertApprovalGaps();
        $this->assertStringContainsString('Nor Azman for Datuk Hamid, ', $admin->notifications()->where('data->title', "A stand-in can't decide")->sole()->data['text']);
    }

    public function test_dates_and_stand_ins_that_cannot_be_are_refused(): void
    {
        $this->ceo();
        $chong = $this->officer('Chong Mei Ling');
        $this->leaveStep($chong);
        $lim = $this->officer('Lim Siew Peng', ['access_until' => today()->addDays(20)]);
        $vdrOnly = $this->officer('Faizal Rahim', ['modules' => ['vdr']]);
        $goh = $this->officer('Goh Wei Jian');
        $this->leaveStep($goh, 'Checked by Admin');
        $this->away($goh, $lim, 0, 2);
        $admin = $this->superAdmin();
        $gone = $this->officer('Gone Already', ['deactivated_at' => now()]);

        $try = fn (int $from, int $until, User $standIn) => Livewire::actingAs($chong)->test(Away::class)->call('start')
            ->set('dates', ['start' => today()->addDays($from)->toDateString(), 'end' => today()->addDays($until)->toDateString()])
            ->set('standIn', (string) $standIn->id)->set('reason', 'Annual leave')->call('save');

        $try(-1, 3, $lim)->assertHasErrors('dates');
        $try(5, 4, $lim)->assertHasErrors('dates');
        $try(0, 101, $this->officer('No End Date'))->assertHasErrors('dates')->assertSee('at most 100 days');
        $try(10, 21, $lim)->assertHasErrors('standIn')->assertSee("Lim Siew Peng's access ends on");
        $try(3, 5, $chong)->assertHasErrors('standIn');
        $try(3, 5, $vdrOnly)->assertHasErrors('standIn');
        $try(3, 5, $admin)->assertHasErrors('standIn');
        $try(3, 5, $gone)->assertHasErrors('standIn');
        // Someone away then too: a stand-in's own stand-in is never used
        $try(1, 5, $goh)->assertHasErrors('standIn')->assertSee('Goh Wei Jian is away too');
        Livewire::actingAs($chong)->test(Away::class)->call('start')->set('dates', ['start' => today()->toDateString(), 'end' => null])->call('save')->assertHasErrors(['dates', 'standIn', 'reason'])
            ->set('dates', null)->call('save')->assertHasErrors('dates');
        $this->assertSame(0, $chong->awayPeriods()->count());

        // The 100th day is allowed; then nothing overlapping it, by a day either
        $try(3, 103, $goh)->assertHasNoErrors();
        $try(103, 110, $goh)->assertHasErrors('dates')->assertSee('Goh Wei Jian already stands in');
        $try(104, 110, $goh)->assertHasNoErrors();

        // Not an approver: no section, and nothing to set
        Livewire::actingAs($lim)->test(Away::class)->assertDontSee('Name a stand-in')->call('start')->assertForbidden();
    }

    public function test_a_stand_ins_own_stand_in_decides_nothing_for_the_first_approver(): void
    {
        $this->ceo();
        [$chong, $lim, $goh] = [$this->officer('Chong Mei Ling'), $this->officer('Lim Siew Peng'), $this->officer('Goh Wei Jian')];
        $this->leaveStep($chong);
        $this->leaveStep($lim, 'Checked by Admin');
        $this->away($chong, $lim);
        $this->away($lim, $goh);

        $this->assertSame(['approver', 'stand_in', null], array_map(fn (User $user) => $this->leaveRequest()->fresh()->capacityOf($user), [$chong, $lim, $goh]));
    }

    public function test_a_stand_in_who_loses_the_module_or_their_access_no_longer_decides(): void
    {
        $ceo = $this->ceo();
        ApprovalFlowStep::whereNull('approver_id')->update(['approver_id' => $ceo->id]);
        [$chong, $lim] = [$this->officer('Chong Mei Ling'), $this->officer('Lim Siew Peng')];
        $this->leaveStep($chong);
        $this->away($chong, $lim);
        $request = $this->leaveRequest();

        foreach ([['modules' => ['vdr']], ['access_until' => today()->subDay()], ['deactivated_at' => now()], ['role' => User::ROLE_SUPER_ADMIN]] as $change) {
            $was = array_map(fn (string $field) => $lim->getAttribute($field), array_combine(array_keys($change), array_keys($change)));
            $lim->forceFill($change)->save();
            $this->assertNotSame('stand_in', $request->fresh()->capacityOf($lim->fresh()), json_encode($change));
            $this->assertSame(0, ApprovalRequest::waitingForDecisionBy($lim->fresh())->count());
            $lim->forceFill($was)->save();
        }

        // Their approver deactivated: the stand-in still can, and the card and the alert say so
        $chong->update(['deactivated_at' => now()]);
        $this->assertSame([null, 'stand_in'], [$request->fresh()->capacityOf($chong), $request->fresh()->capacityOf($lim)]);
        $admin = $this->superAdmin();
        Livewire::actingAs($admin)->test(ApprovalSteps::class)->assertSee('Lim Siew Peng stands in')->assertSee('Only their stand-in and Super Admins can decide it');
        User::alertApprovalGaps();
        $this->assertStringContainsString('Lim Siew Peng stands in until', $admin->notifications()->where('data->title', 'An approval step has no one to decide it')->sole()->data['text']);
    }

    public function test_super_admin_sets_one_and_ends_it_early_and_both_are_told(): void
    {
        $this->ceo();
        $admin = $this->superAdmin();
        [$chong, $lim] = [$this->officer('Chong Mei Ling'), $this->officer('Lim Siew Peng')];
        $this->leaveStep($chong);
        $request = $this->leaveRequest();
        $chong->notifications()->delete();

        // From today: Lim is sent what waits at once
        $page = Livewire::actingAs($admin)->test(StandIns::class)->call('start')->call('save')->assertHasErrors('approver')
            ->set('approver', (string) $chong->id)->set('dates', ['start' => today()->toDateString(), 'end' => today()->addDays(4)->toDateString()])
            ->set('standIn', (string) $lim->id)->set('reason', 'Medical leave')->call('save')->assertHasNoErrors()->assertSee('Medical leave · Set by Redzuan Rahman');
        $this->assertSame(['Lim Siew Peng stands in for you'], $this->titles($chong));
        $this->assertSame(["Leave application {$request->reference()} needs your approval", 'You stand in for Chong Mei Ling'], $this->titles($lim));
        $this->assertSame(0, $admin->notifications()->where('type', StandInNotice::class)->count());

        $period = ApprovalDelegation::sole();
        $page->call('end', $period->id)->assertSee('No stand-ins now')->assertSee('Ended early');
        $this->assertSame(['ended', 'Redzuan Rahman'], [$period->fresh()->status(), $period->fresh()->ended_by_name]);
        $this->assertFalse($request->fresh()->canBeDecidedBy($lim));
        $this->assertSame(0, $lim->unreadNotifications()->where('type', ApprovalRequested::class)->count());
        $this->assertContains('You no longer stand in for Chong Mei Ling', $this->titles($lim));
        $this->assertContains('Lim Siew Peng no longer stands in for you', $this->titles($chong));

        // Ended twice: nothing more, and it is kept
        $page->call('end', $period->id);
        $this->assertSame(2, $lim->notifications()->where('type', StandInNotice::class)->count());
        $this->assertSame(['created', 'updated'], ActivityLog::where('subject_type', $period->getMorphClass())->orderBy('id')->pluck('action')->all());
        $this->assertSame(["Lim Siew Peng for Chong Mei Ling, {$period->dates()}", 'configuration'], array_values(ActivityLog::where('subject_type', $period->getMorphClass())->first()->only('subject_name', 'module')));

        // One to come, cancelled by the approver themselves
        $later = $this->away($chong, $lim, 10, 12);
        Livewire::actingAs($lim)->test(StandIns::class)->assertForbidden();
        Livewire::actingAs($chong)->test(Away::class)->call('end', $later->id)->assertSee('Cancelled');
        $this->assertSame('cancelled', $later->fresh()->status());
        $this->assertContains('Lim Siew Peng no longer stands in for Chong Mei Ling', $this->titles($admin));

        // No one else's period can be ended from Settings
        $goh = $this->officer('Goh Wei Jian');
        $this->leaveStep($goh, 'Checked by Admin');
        $others = $this->away($goh, $lim);
        Livewire::actingAs($chong)->test(Away::class)->call('end', $others->id)->assertNotFound();
        $this->assertSame('now', $others->fresh()->status());
    }

    public function test_the_nightly_command_sends_what_waits_on_the_first_day_and_closes_it_after_the_last(): void
    {
        $this->ceo();
        [$chong, $lim] = [$this->officer('Chong Mei Ling'), $this->officer('Lim Siew Peng')];
        $this->leaveStep($chong);
        $this->leaveStep($lim, 'Checked by Admin');
        $this->leaveRequest();
        $this->away($chong, $lim, 2, 3);
        $asked = fn () => $lim->unreadNotifications()->where('type', ApprovalRequested::class)->count();

        $this->artisan('skim:stand-ins')->expectsOutputToContain('0 started, 0 over');
        $this->assertSame(0, $asked());

        $this->travel(2)->days();
        $this->artisan('skim:stand-ins')->expectsOutputToContain('1 started, 0 over');
        $this->artisan('skim:stand-ins')->expectsOutputToContain('0 started, 0 over');
        $this->assertSame(1, $asked());
        $this->assertStringContainsString('1 request waits at their approval steps now.', $lim->notifications()->where('data->title', 'You stand in for Chong Mei Ling from today')->sole()->data['text']);

        // Lim's own step has a request too: only what was sent for Chong is closed
        $own = $this->leaveRequest();
        $own->fresh()->approve($chong);
        $this->assertSame(2, $asked());
        $this->travel(2)->days();
        $this->artisan('skim:stand-ins')->expectsOutputToContain('0 started, 1 over');
        $this->assertSame(1, $asked());
        $this->assertSame([$own->id], $lim->unreadNotifications()->where('type', ApprovalRequested::class)->get()->pluck('data.approval_request_id')->all());
    }

    public function test_users_shows_the_periods_and_asks_before_a_change_that_ends_them(): void
    {
        $this->ceo();
        $admin = $this->superAdmin();
        [$chong, $lim] = [$this->officer('Chong Mei Ling'), $this->officer('Lim Siew Peng')];
        $this->leaveStep($chong);
        $period = $this->away($chong, $lim, 3, 8);
        $form = fn (User $user) => Livewire::actingAs($admin)->test(UserForm::class, ['user' => $user->fresh()]);

        $form($chong)->assertSee("Away {$period->dates()}: Lim Siew Peng stands in");
        $form($lim)->assertSee("Stands in for Chong Mei Ling, {$period->dates()}")
            ->set('accessUntil', today()->addDays(8)->toDateString())->call('submit')->assertRedirect(route('users.index'));

        // Access that ends before the last day, or no more module: asked first
        $form($lim)->set('accessUntil', today()->addDays(7)->toDateString())->call('submit')->assertNoRedirect()
            ->assertSee('They can no longer stand in for')->assertSee("Chong Mei Ling, {$period->dates()}");
        $form($lim)->set('modules', ['vdr'])->call('submit')->assertNoRedirect()->assertSee('They can no longer stand in for');

        Livewire::actingAs($admin)->test(UsersIndex::class)->call('confirmDeactivate', $lim->id)->assertSee('They stand in for someone who is away');
        $this->assertTrue($lim->hasHistory());
    }

    public function test_the_pages_show_the_section_to_approvers_and_super_admin_only(): void
    {
        $ceo = $this->ceo();
        $this->actingAs($ceo)->get(route('settings'))->assertOk()->assertSee('Name a stand-in');
        $this->actingAs($this->officer('Aida Kamaruddin'))->get(route('settings'))->assertOk()->assertDontSee('Name a stand-in');
        $this->get(route('configuration', 'stand-ins'))->assertForbidden();
        $this->actingAs($this->superAdmin())->get(route('configuration', 'stand-ins'))->assertOk()->assertSee('No stand-ins now');
    }
}
