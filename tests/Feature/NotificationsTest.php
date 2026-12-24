<?php

namespace Tests\Feature;

use App\Livewire\ApprovalRequestsMenuItem;
use App\Livewire\Contractors\Show;
use App\Livewire\Contractors\SpecialPasses\Create as SpecialPassCreate;
use App\Livewire\Home;
use App\Livewire\Labour\LeaveApplicationForm;
use App\Livewire\Labour\LeaveApplications;
use App\Livewire\NotificationBell;
use App\Livewire\Notifications\Index as Notifications;
use App\Models\ApprovalFlow;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\LocalTransfer;
use App\Models\User;
use App\Models\VdrQuota;
use App\Models\Worker;
use App\Notifications\ApprovalDecided;
use App\Notifications\ApprovalRequested;
use App\Notifications\SystemAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class NotificationsTest extends TestCase
{
    use RefreshDatabase;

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

    private function worker(Contractor $c, string $name, array $attributes = []): Worker
    {
        static $n = 0;
        $n++;

        return $c->workerRecords()->create(array_merge([
            'name' => $name, 'passport_no' => sprintf('B%07d', $n), 'nationality' => 'Nepal', 'permit_no' => sprintf('EP%018d', $n),
            'permit_expires_at' => today()->addYear(), 'passport_expires_at' => today()->addYears(3), 'entered_at' => today()->subYears(2),
        ], $attributes))->fresh();
    }

    private function management(string $name = 'Datuk Hamid'): User
    {
        return User::factory()->ceo()->create(['name' => $name]);
    }

    private function staff(string $name = 'Aida'): User
    {
        return User::factory()->create(['name' => $name, 'role' => User::ROLE_STAFF]);
    }

    /** Staff submit a leave application through the leave page. */
    private function submitLeave(User $staff, Worker $worker): LeaveApplication
    {
        Livewire::actingAs($staff)->withQueryParams(['worker' => $worker->id])->test(LeaveApplicationForm::class)
            ->set('leaveReason', 'Annual home leave')->set('destination', 'Pokhara, Nepal')
            ->set('leaveFrom', today()->addDays(10)->toDateString())->set('returnBy', today()->addDays(30)->toDateString())
            ->set('transport', 'flight')->set('exitPoint', 'Kuala Lumpur International Airport, Terminal 1')
            ->call('submit')->assertHasNoErrors();

        return LeaveApplication::latest('id')->first();
    }

    public function test_leave_goes_to_the_ceo_who_decides_it_and_management_with_no_hand_in_it_dont_see_it(): void
    {
        $staff = $this->staff();
        $hamid = $this->management();
        $manager = User::factory()->create(['name' => 'Encik Rahim', 'role' => User::ROLE_MANAGEMENT, 'rank' => 'general_manager']);
        $worker = $this->worker($this->contractor(), 'Bishnu Tamang');

        $leave = $this->submitLeave($staff, $worker);
        $request = $leave->approvalRequest;
        $this->assertSame(['pending', 'pending', $staff->id], [$leave->status, $request->status, $request->requested_by]);

        // The CEO is told; the requester and other Management are not.
        $this->assertSame(0, $manager->notifications()->count());
        $notification = $hamid->unreadNotifications()->sole();
        $this->assertSame(ApprovalRequested::class, $notification->type);
        $this->assertSame("Leave application {$leave->reference_no} needs your approval", $notification->data['title']);
        $this->assertStringContainsString('Bishnu Tamang, 21 days in Pokhara, Nepal', $notification->data['text']);
        $this->assertSame(0, $staff->notifications()->count());

        // Hamid approves from the approval list, with a note.
        Livewire::actingAs($hamid)->test(Notifications::class)
            ->assertSet('tab', 'approvals')
            ->assertSee($leave->reference_no)->assertSee('Review')
            ->assertSeeInOrder(['Bishnu Tamang', '21 days · Pokhara, Nepal · from '.today()->addDays(10)->format('d M Y'), 'Pending'])
            ->call('showRequest', $request->id)
            ->assertSee('Pokhara, Nepal')->assertSee($worker->permit_expires_at->format('d M Y'))->assertDontSee($worker->permit_no)
            ->set('decisionNote', 'Back before the permit renewal.')
            ->call('approve')->assertHasNoErrors();

        $leave->refresh();
        $this->assertSame(['approved', 'Datuk Hamid', 'Back before the permit renewal.'], [$leave->status, $leave->decided_by, $leave->decision_note]);
        $this->assertSame(['approved', $hamid->id], [$request->fresh()->status, $request->fresh()->decided_by]);

        // It leaves the CEO's unread list. Other Management, with no hand in it, neither see nor decide it.
        $this->assertSame(0, $hamid->unreadNotifications()->count());
        Livewire::actingAs($manager)->test(Notifications::class)->set('tab', 'approvals')
            ->assertDontSee($leave->reference_no)->call('showRequest', $request->id)->assertForbidden();
        $this->assertFalse($request->fresh()->canBeDecidedBy($manager));

        // Aida is told what to do next, and the bell shows it.
        $decision = $staff->unreadNotifications()->sole();
        $this->assertSame(ApprovalDecided::class, $decision->type);
        $this->assertSame("Leave application {$leave->reference_no} approved", $decision->data['title']);
        $this->assertSame('Approved by Datuk Hamid. Next: print the letter for Immigration.', $decision->data['text']);

        Livewire::actingAs($staff)->test(NotificationBell::class)
            ->assertSee("Leave application {$leave->reference_no} approved")
            ->assertSeeHtml('<span class="bell-count" aria-hidden="true">1</span>');
    }

    public function test_a_requests_reference_opens_the_application_for_those_who_open_its_module_but_the_ceo(): void
    {
        $staff = $this->staff();
        $leave = $this->submitLeave($staff, $this->worker($this->contractor(), 'Bishnu Tamang'));
        $application = 'href="'.route('labour.leave', ['view' => $leave->id]).'"';
        $details = 'wire:click.prevent="showRequest('.$leave->approvalRequest->id.')"';

        // Aida opens Labour: the reference goes to the leave application, her only way in (no Actions column)
        Livewire::actingAs($staff)->test(Notifications::class)->set('tab', 'approvals')
            ->assertSee($leave->reference_no)->assertSeeHtml($application)->assertDontSeeHtml($details)
            ->assertDontSeeHtml('aria-label="View '.$leave->approvalRequest->title().'"');

        // The CEO reviews it here, even with Labour ticked: the reference opens the request's details, as Review does
        Livewire::actingAs(User::factory()->ceo()->create(['name' => 'Datuk Hamid', 'modules' => ['labour']]))->test(Notifications::class)->set('tab', 'approvals')
            ->assertSeeHtml($details)->assertDontSeeHtml($application)->assertSee('Review');

        // Without Labour, Aida sees its details here
        $staff->update(['modules' => ['contractor']]);
        Livewire::actingAs($staff)->test(Notifications::class)->set('tab', 'approvals')
            ->assertSeeHtml($details)->assertDontSeeHtml($application);
    }

    public function test_rejecting_needs_a_reason_and_tells_the_requester(): void
    {
        $staff = $this->staff();
        $hamid = $this->management();
        $leave = $this->submitLeave($staff, $this->worker($this->contractor(), 'Thant Kyaw'));

        Livewire::actingAs($hamid)->test(Notifications::class)
            ->call('showRequest', $leave->approvalRequest->id)
            ->call('reject')->assertHasErrors('decisionNote')->assertSee('Give the reason, so staff know why.')
            ->set('decisionNote', 'The contractor needs the worker on site.')->call('reject')->assertHasNoErrors();

        $this->assertSame(['rejected', 'The contractor needs the worker on site.'], [$leave->fresh()->status, $leave->fresh()->decision_note]);
        $this->assertSame('Rejected by Datuk Hamid: The contractor needs the worker on site.', $staff->notifications()->sole()->data['text']);

        // On the leave page, staff see why.
        Livewire::actingAs($staff)->test(LeaveApplications::class)
            ->call('showApplication', $leave->id)
            ->assertSee('Rejected by Datuk Hamid')->assertSee('Reason: The contractor needs the worker on site.');
    }

    public function test_leave_that_can_no_longer_be_taken_cannot_be_approved(): void
    {
        $staff = $this->staff();
        $worker = $this->worker($this->contractor(), 'Rahim Uddin');
        $leave = $this->submitLeave($staff, $worker);

        // The permit was cut short after the application was made: it now expires before the return date.
        $worker->update(['permit_expires_at' => today()->addDays(15)]);

        Livewire::actingAs($this->management())->test(Notifications::class)
            ->call('showRequest', $leave->approvalRequest->id)
            ->assertSee("Can't be approved as it stands")
            ->call('approve')->assertHasErrors('decisionNote');
        $this->assertSame('pending', $leave->fresh()->status);
    }

    public function test_the_ceo_decides_their_own_requests_too_and_anyone_else_sees_only_their_own_and_where_it_waits(): void
    {
        $admin = $this->nameApprover('leave', User::factory()->create(['role' => User::ROLE_SUPER_ADMIN, 'rank' => 'ceo', 'name' => 'Redzuan']));
        [$aida, $farid] = [$this->staff(), $this->staff('Farid')];
        $c = $this->contractor();
        $own = $this->submitLeave($admin, $this->worker($c, 'Own Request'));
        $aidas = $this->submitLeave($aida, $this->worker($c, 'Aida Request'));

        // The one CEO decides every request, their own too, and isn't told of their own decision
        $this->assertTrue($aidas->approvalRequest->canBeDecidedBy($admin));
        $page = Livewire::actingAs($admin)->test(Notifications::class)->assertSee('Own Request')->assertSee('Aida Request');
        $this->assertEqualsCanonicalizing([(string) $own->approvalRequest->id, (string) $aidas->approvalRequest->id], $page->instance()->decidableIds);
        $page->call('showRequest', $own->approvalRequest->id)->assertSee('wire:click="approve"', false)
            ->call('approve')->assertHasNoErrors();
        $this->assertSame(['approved', 'approved'], [$own->fresh()->status, $own->approvalRequest->fresh()->status]);
        $this->assertSame(0, $admin->notifications()->where('type', ApprovalDecided::class)->count());

        // Management who aren't its approver see no one else's requests, and decide none.
        $manager = User::factory()->create(['role' => User::ROLE_MANAGEMENT, 'rank' => 'general_manager']);
        $this->assertFalse($aidas->approvalRequest->canBeDecidedBy($manager));
        Livewire::actingAs($manager)->test(Notifications::class)->set('tab', 'approvals')
            ->assertDontSee('Aida Request')->call('showRequest', $aidas->approvalRequest->id)->assertForbidden();

        // Aida sees only her own request, from every status, and where it waits
        $mine = Livewire::actingAs($aida)->test(Notifications::class)->set('tab', 'approvals')
            ->assertSet('requestStatus', '')
            ->assertSee('My Requests')->assertSee('Aida Request')->assertDontSee('Own Request')->assertSee('Pending CEO');
        $this->assertSame(['pending-ceo' => 'Pending CEO (1)', 'approved' => 'Approved (0)', 'rejected' => 'Rejected (0)', 'returned' => 'Returned (0)', 'withdrawn' => 'Withdrawn (0)', 'taken_back' => 'Taken back (0)'], $mine->instance()->statusOptions);
        $this->assertSame(['Pending CEO', 'amber'], $aidas->approvalRequest->statusFor($aida));
        $mine->set('requestStatus', 'pending-ceo')->assertSee('Aida Request')
            ->set('requestStatus', 'approved')->assertDontSee('Aida Request')
            ->call('showRequest', $aidas->approvalRequest->id)->assertSee('Pending: Approved by CEO (Redzuan)')->assertDontSee('wire:click="approve"', false);
        Livewire::actingAs($farid)->test(Notifications::class)->call('showRequest', $aidas->approvalRequest->id)->assertForbidden();

        // Once the CEO decides, she sees the decision
        $aidas->approvalRequest->reject($admin, 'Not this month.');
        $this->assertSame(['Rejected', 'red'], $aidas->approvalRequest->fresh()->statusFor($aida));
    }

    public function test_cancelling_a_pending_leave_withdraws_the_request(): void
    {
        $staff = $this->staff();
        $hamid = $this->management();
        $leave = $this->submitLeave($staff, $this->worker($this->contractor(), 'Joko Susilo'));

        Livewire::actingAs($staff)->test(LeaveApplications::class)
            ->call('act', $leave->id, 'cancel')->set('decisionNote', 'Not travelling')->call('cancel')->assertHasNoErrors();

        $this->assertSame('withdrawn', $leave->approvalRequest->fresh()->status);
        $this->assertSame(0, $hamid->unreadNotifications()->count());
        Livewire::actingAs($hamid)->test(Notifications::class)->assertSee('Nothing waiting for you');
    }

    public function test_the_ceos_approval_issues_the_special_passes_with_no_letter_to_upload(): void
    {
        $staff = $this->staff();
        $hamid = $this->management();
        $contractor = $this->contractor();
        $worker = $this->worker($contractor, 'Budi Santoso');

        Livewire::actingAs($staff)->test(SpecialPassCreate::class, ['contractor' => $contractor])
            ->set('reason', 'Court proceedings')->set('workerIds', [(string) $worker->id])->call('submit')->assertHasNoErrors();
        $application = $contractor->specialPassApplications()->sole();
        $this->assertSame('pending', $application->status());
        $this->assertStringContainsString("Special pass {$application->reference_no} needs your approval", $hamid->notifications()->sole()->data['title']);

        Livewire::actingAs($hamid)->test(Notifications::class)
            ->call('showRequest', $application->approvalRequest->id)->assertSee('Budi Santoso')->assertSee('Court proceedings')
            ->assertSee('30 days from the approval')
            ->call('approve')->assertHasNoErrors();

        // Issued at once, from today
        $application->refresh();
        $pass = $application->passes->sole();
        $this->assertSame(['active', today()->toDateString()], [$application->status(), $application->approved_at->toDateString()]);
        $this->assertSame([today()->toDateString(), today()->addDays(30)->toDateString()], [$pass->issued_at->toDateString(), $pass->expires_at->toDateString()]);
        $this->assertNotNull($pass->pass_no);
        $this->assertSame('Approved by Datuk Hamid. The passes are issued, valid for 30 days.', $staff->notifications()->sole()->data['text']);

        // The notification opens the application on the contractor's page: who approved it, and nothing to upload
        $this->assertSame(
            route('contractors.show', ['contractor' => $contractor->id, 'tab' => 'special-pass', 'application' => $application->id]),
            $application->approvalRequest->fresh()->recordUrl(),
        );
        Livewire::withQueryParams(['application' => $application->id])->actingAs($staff)->test(Show::class, ['contractor' => $contractor])
            ->assertSet('tab', 'special-pass')->assertSet('viewingApplication', $application->id)
            ->assertSee('Approved by')->assertSee('Datuk Hamid')->assertDontSee('Upload approval letter');
    }

    public function test_a_rejected_special_pass_frees_its_workers(): void
    {
        $staff = $this->staff();
        $contractor = $this->contractor();
        $worker = $this->worker($contractor, 'Agus Setiawan');
        $application = $contractor->specialPassApplications()->create(['reason' => 'Medical treatment', 'applied_at' => today(), 'applied_by' => 'Aida']);
        $application->passes()->create(['contractor_id' => $contractor->id, 'worker_id' => $worker->id, 'worker_name' => $worker->name, 'passport_no' => $worker->passport_no, 'nationality' => 'Nepal']);
        $request = ApprovalRequest::send($application, $staff);
        $this->assertSame(['who' => 'Mega Bina Sdn. Bhd.', 'what' => '1 worker · Medical treatment'], $request->brief());
        $this->assertSame([$worker->id], $contractor->workerIdsWithOpenPass());

        $request->reject($this->management(), 'The workers should be repatriated instead.');

        $this->assertSame(['rejected', 'Rejected'], [$application->fresh()->status(), $application->fresh()->statusLabel()]);
        $this->assertSame([], $contractor->workerIdsWithOpenPass());

        // The application shows the CEO's reason where the approval letter would be
        Livewire::actingAs($staff)->test(Show::class, ['contractor' => $contractor])->call('viewApplication', $application->id)
            ->assertSee('Rejection reason')->assertSee('The workers should be repatriated instead.');
    }

    public function test_the_ceo_ticks_several_requests_and_approves_them_at_once_leaving_those_that_cannot_be_approved_yet(): void
    {
        $staff = $this->staff();
        $c = $this->contractor();
        [$first, $second] = [$this->submitLeave($staff, $this->worker($c, 'Bishnu Tamang')), $this->submitLeave($staff, $this->worker($c, 'Rahim Uddin'))];
        $cutShort = $this->submitLeave($staff, $worker = $this->worker($c, 'Kumar Thapa'));
        $worker->update(['permit_expires_at' => today()->addDays(15)]);
        $ids = fn (LeaveApplication ...$leaves) => array_map(fn ($leave) => (string) $leave->approvalRequest->id, $leaves);

        $page = Livewire::actingAs($this->management())->test(Notifications::class)
            ->assertSeeHtml('value="'.$first->approvalRequest->id.'"')
            ->set('selected', $ids($first, $second, $cutShort))->assertSee('3 selected')
            ->call('startBulk', 'approve')->assertSee('Approve 2 requests?')
            ->assertSee("Can't be approved yet, so it stays ticked: The work permit expires on")
            ->call('decideSelected')->assertHasNoErrors();

        $this->assertSame(['approved', 'approved', 'pending'], [$first->fresh()->status, $second->fresh()->status, $cutShort->fresh()->status]);
        $this->assertSame(2, $staff->notifications()->where('type', ApprovalDecided::class)->count());
        $page->assertSet('selected', $ids($cutShort));

        // Rejecting several needs one reason, sent with each.
        $page->call('startBulk', 'reject')->assertSee('Reject 1 request?')
            ->call('decideSelected')->assertHasErrors(['bulkNote' => 'required'])
            ->set('bulkNote', 'The permit is being renewed.')->call('decideSelected')->assertHasNoErrors()
            ->assertSet('selected', []);
        $this->assertSame(['rejected', 'The permit is being renewed.'], [$cutShort->fresh()->status, $cutShort->fresh()->decision_note]);
    }

    public function test_select_all_ticks_every_request_waiting_for_the_ceo_on_every_page_and_only_the_ceo_decides_in_bulk(): void
    {
        $staff = $this->staff();
        $ceo = $this->management();
        [$bina, $mega] = [$this->contractor('Bina Jaya Sdn. Bhd.'), $this->contractor()];
        // Local transfers with the CEO's step alone
        ApprovalFlow::ofType('local_transfer')->steps()->where('legacy_key', 'hou_verified')->sole()->update(['retired_at' => now()]);
        $transfer = fn (int $n, User $by) => ApprovalRequest::send(LocalTransfer::create([
            'from_contractor_id' => $bina->id, 'to_contractor_id' => $mega->id, 'reference_no' => sprintf('LT-2612-%05d', $n),
            'workers_count' => 1, 'status' => 'requested', 'submitted_at' => today(),
        ]), $by);
        // Sixteen from staff, and one of the CEO's own, which they decide too
        $own = $transfer(17, $ceo);
        $waiting = collect(range(1, 16))->map(fn (int $n) => (string) $transfer($n, $staff)->id)->push((string) $own->id);

        $page = Livewire::actingAs($ceo)->test(Notifications::class)
            ->set('selected', [$waiting->last()])->assertSee('Select all 17 waiting for you')
            ->call('selectAllDecidable');
        $this->assertEqualsCanonicalizing($waiting->all(), $page->get('selected'));

        // Another page clears the ticks.
        $page->call('gotoPage', 2, 'requests')->assertSet('selected', []);

        $page->call('selectAllDecidable')->call('startBulk', 'approve')->assertSee('Approve 17 requests?')->call('decideSelected');
        $this->assertSame(17, LocalTransfer::where('status', 'approved')->count());
        $this->assertSame('approved', $own->fresh()->status);

        // Management who aren't ranked CEO follow requests but don't tick them.
        Livewire::actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT, 'rank' => 'general_manager']))->test(Notifications::class)
            ->assertDontSeeHtml('value="'.$own->id.'"')->call('startBulk', 'approve')->assertForbidden();
    }

    public function test_approving_a_local_transfer_moves_it_on(): void
    {
        $staff = $this->staff();
        $transfer = LocalTransfer::create([
            'from_contractor_id' => $this->contractor('Bina Jaya Sdn. Bhd.')->id, 'to_contractor_id' => $this->contractor('Mega Bina Sdn. Bhd.')->id,
            'reference_no' => 'LT-2612-00001', 'workers_count' => 3, 'status' => 'requested', 'submitted_at' => today(),
        ]);
        $request = ApprovalRequest::send($transfer, $staff);
        $this->assertSame('3 workers from Bina Jaya Sdn. Bhd. to Mega Bina Sdn. Bhd.', $request->summary());
        $this->assertSame(['who' => 'Bina Jaya Sdn. Bhd. → Mega Bina Sdn. Bhd.', 'what' => '3 workers'], $request->brief());

        $request->approve($this->nameApprover('local_transfer', $this->staff('Lim Siew Peng'), 'hou_verified'));
        $request->approve($this->management());

        $this->assertSame('approved', $transfer->fresh()->status);
        $this->assertSame('Approved by Datuk Hamid. Next: hand over the workers.', $staff->notifications()->sole()->data['text']);
    }

    public function test_the_bell_lists_the_latest_and_opens_one_on_the_notifications_page(): void
    {
        $user = $this->staff();
        foreach (range(1, 8) as $i) {
            $this->travel(1)->minutes();
            $user->notify(new SystemAlert(key: "a{$i}", title: "Alert {$i}", text: "Text {$i}", url: route('labour.leave'), action: 'View leave'));
        }

        // Up to 9 the count is shown as is; the 6 latest are listed, newest first.
        $bell = Livewire::actingAs($user)->test(NotificationBell::class)
            ->assertSeeHtml('<span class="bell-count" aria-hidden="true">8</span>')
            ->assertSeeInOrder(['Alert 8', 'Alert 7', 'Alert 3'])->assertDontSee('Alert 2')
            ->assertSee('View all notifications');

        $latest = $user->notifications()->first();
        $bell->call('open', $latest->id)->assertRedirect(route('notifications', ['open' => $latest->id]));
        $this->assertNotNull($latest->fresh()->read_at);

        // The page opens it: an alert from SKIM, with its link.
        Livewire::withQueryParams(['open' => $latest->id])->actingAs($user)->test(Notifications::class)
            ->assertSet('notificationId', $latest->id)
            ->assertSee('Alert 8')->assertSee('From SKIM')->assertSee('View leave');

        Livewire::actingAs($user)->test(NotificationBell::class)->call('markAllRead')->assertDontSeeHtml('class="bell-count"');
        $this->assertSame(0, $user->unreadNotifications()->count());

        // More than 9 unread: 9+.
        foreach (range(1, 10) as $i) {
            $user->notify(new SystemAlert(key: "b{$i}", title: "More {$i}", text: 'x'));
        }
        Livewire::actingAs($user)->test(NotificationBell::class)->assertSeeHtml('<span class="bell-count" aria-hidden="true">9+</span>');
    }

    public function test_notifications_can_be_filtered_by_kind_and_unread(): void
    {
        $user = $this->staff();
        $user->notify(new SystemAlert(key: 'a', title: 'Workers not back', text: 'x'));
        $user->notify(new SystemAlert(key: 'm', title: 'Planned maintenance', text: 'y', kind: 'message'));
        $user->notifications()->where('data->key', 'm')->update(['read_at' => now()]);

        Livewire::actingAs($user)->test(Notifications::class)
            ->assertSet('tab', 'notifications')
            ->assertSee('Workers not back')->assertSee('Planned maintenance')
            ->set('kind', 'message')->assertSee('Planned maintenance')->assertDontSee('Workers not back')
            ->set('kind', '')->set('show', 'unread')->assertSee('Workers not back')->assertDontSee('Planned maintenance')
            ->call('markAllRead')->assertSee("You're all caught up");
    }

    public function test_daily_alerts_go_to_staff_once_a_day_and_messages_to_everyone(): void
    {
        $staff = $this->staff();
        $hamid = $this->management();
        $c = $this->contractor();
        $this->worker($c, 'Expiring Soon', ['permit_expires_at' => today()->addDays(20)]);
        $this->worker($c, 'Fine For Now');
        $late = $this->worker($c, 'Not Back');
        LeaveApplication::create([
            'worker_id' => $late->id, 'contractor_id' => $c->id, 'reason' => 'Wedding', 'destination' => 'Dhaka',
            'leave_from' => today()->subDays(30), 'return_by' => today()->subDays(2), 'status' => 'approved', 'applied_by' => 'Aida', 'applied_at' => now()->subDays(40),
        ]);

        $this->artisan('skim:alerts')->assertSuccessful();
        $this->artisan('skim:alerts')->assertSuccessful(); // same day: nothing new

        $titles = $staff->notifications()->get()->pluck('data.title')->all();
        $this->assertEqualsCanonicalizing(['1 worker not back from leave', '1 worker: work permit or passport expires within 60 days'], $titles);
        $this->assertSame(route('labour.leave', ['status' => 'overdue']), $staff->notifications()->where('data->title', '1 worker not back from leave')->sole()->data['url']);
        $this->assertSame(0, $hamid->notifications()->count());

        $this->artisan('skim:message', ['title' => 'Planned maintenance', 'text' => 'Saturday 10 pm to 2 am.'])->assertSuccessful();
        $this->assertSame('message', $hamid->notifications()->sole()->data['kind']);
        $this->assertSame(3, $staff->notifications()->count());
    }

    public function test_daily_alerts_tell_vdr_of_quotas_expiring_with_places_left_and_labour_of_the_13_year_limit(): void
    {
        $vdr = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['vdr']]);
        $labour = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['labour']]);
        $quota = fn (string $expires, int $approved = 10) => VdrQuota::create([
            'kind' => 'clab', 'type' => 'clab', 'approval_no' => 'KDN/'.$expires, 'approved_count' => $approved,
            'approved_at' => today()->subYear(), 'expires_at' => $expires,
        ]);
        $quota(today()->addDays(60)->toDateString());
        $quota(today()->addDays(61)->toDateString());
        $quota(today()->subDay()->toDateString());
        $quota(today()->addDays(30)->toDateString(), approved: 0); // no places left
        $c = $this->contractor();
        $this->worker($c, 'Past The Limit', ['entered_at' => today()->subYears(13)]);
        $this->worker($c, 'Near The Limit', ['entered_at' => today()->subYears(12)->subMonth()]);
        $this->worker($c, 'Gone Home', ['entered_at' => today()->subYears(14), 'status' => 'inactive']);

        $this->artisan('skim:alerts')->assertSuccessful();

        $alert = $vdr->notifications()->sole()->data;
        $this->assertSame(['1 VDR quota: expiring within 60 days, 10 places left', 'CLAB: 1 quota, 10 places left. '], [$alert['title'], substr($alert['text'], 0, 31)]);
        $this->assertSame(route('vdr.quotas.index', ['kind' => 'clab', 'state' => 'expiring']), $alert['url']);

        $alert = $labour->notifications()->sole()->data;
        $this->assertSame(['1 worker past the 13-year limit, 1 reaches it within 12 months', 'red'], [$alert['title'], $alert['color']]);
        $this->assertSame(route('labour.workers', ['status' => 'active', 'limit' => 'over']), $alert['url']);
    }

    public function test_contractors_expiring_on_the_60th_day_are_alerted_but_not_the_61st(): void
    {
        $staff = $this->staff();
        $this->contractor('Last Day Sdn. Bhd.')->update(['membership_expires_at' => today()->addDays(60)]);
        $this->contractor('Next Day Sdn. Bhd.')->update(['cidb_expires_at' => today()->addDays(61)]);

        $this->artisan('skim:alerts')->assertSuccessful();

        $this->assertSame(['1 contractor: membership or CIDB expires within 60 days'], $staff->notifications()->get()->pluck('data.title')->all());
    }

    public function test_the_bell_is_on_every_page_but_the_ceos_who_have_approval_requests_in_the_menu_instead(): void
    {
        $hamid = $this->management();
        $manager = User::factory()->create(['name' => 'Encik Rahim', 'role' => User::ROLE_MANAGEMENT, 'rank' => 'general_manager']);
        // Three requests waiting for Hamid, his own too
        $leave = $this->submitLeave($this->staff(), $this->worker($this->contractor(), 'Bishnu Tamang'));
        ApprovalRequest::send($leave, $manager);
        ApprovalRequest::send($leave, $hamid);

        $this->actingAs($manager)->get(route('dashboard'))->assertOk()
            ->assertSeeLivewire(NotificationBell::class)->assertDontSeeLivewire(ApprovalRequestsMenuItem::class);
        $this->actingAs($hamid)->get(route('dashboard'))->assertOk()
            ->assertSeeLivewire(ApprovalRequestsMenuItem::class)->assertDontSeeLivewire(NotificationBell::class);
        Livewire::actingAs($hamid)->test(ApprovalRequestsMenuItem::class)->assertSee('Approval Requests, 3 waiting for your decision');

        // The box menu: a box of its own, with the requests waiting as its badge
        $hamid->update(['menu_layout' => 'boxes']);
        Livewire::actingAs($hamid)->test(Home::class)->assertSeeInOrder(['Dashboard', 'Approval Requests', '3 to approve', 'Report']);
        $manager->update(['menu_layout' => 'boxes']);
        Livewire::actingAs($manager)->test(Home::class)->assertDontSee('Approval Requests')->assertDontSee('to approve');

        auth()->logout();
        $this->get(route('notifications'))->assertRedirect(route('login'));
    }

    public function test_the_ceos_notifications_page_is_their_approval_list_alone(): void
    {
        $hamid = $this->management();
        $manager = User::factory()->create(['name' => 'Encik Rahim', 'role' => User::ROLE_MANAGEMENT, 'rank' => 'general_manager']);

        $this->actingAs($hamid)->get(route('notifications'))->assertOk()
            ->assertSee('<title>', false)->assertSeeInOrder(['Approval Requests', 'Requests from staff waiting for your approval.'])
            ->assertDontSeeHtml('wire:key="notifications"');
        Livewire::actingAs($hamid)->withQueryParams(['tab' => 'notifications'])->test(Notifications::class)
            ->assertSet('tab', 'approvals')->set('tab', 'notifications')->assertSet('tab', 'approvals');

        $this->actingAs($manager)->get(route('notifications'))->assertOk()
            ->assertSeeInOrder(['Notifications', 'Requests for approval you sent or took a step in, and alerts and messages from SKIM.'])
            ->assertSeeHtml('wire:key="notifications"');
        Livewire::actingAs($manager)->test(Notifications::class)->set('tab', 'notifications')->assertSet('tab', 'notifications');
    }
}
