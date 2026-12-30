<?php

namespace Tests\Feature;

use App\Livewire\Home;
use App\Models\ApprovalDelegation;
use App\Models\ApprovalFlow;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\PaymentAdvice;
use App\Models\PermitRenewal;
use App\Models\RecentView;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use App\Support\WorkToDo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Home with the sidebar: what waits for the user, what they sent, and their modules' figures. With the box menu: BoxMenuTest. */
class HomeTest extends TestCase
{
    use RefreshDatabase;

    private function ceo(): User
    {
        return User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
    }

    private function staff(string $name = 'Aida Kamaruddin', array $attributes = []): User
    {
        return User::factory()->create(['name' => $name, ...$attributes]);
    }

    private function contractor(string $name = 'Mega Bina Sdn. Bhd.', array $attributes = []): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create($attributes + [
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => $name, 'ssm_no' => "S{$n}",
            'cidb_grade' => 'G5', 'cidb_expires_at' => today()->addYears(2), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'PIC', 'phone' => '012', 'workers' => 0, 'status' => 'active', 'registered_at' => today()->subYears(3),
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(),
        ]);
    }

    private function worker(Contractor $contractor, string $name, array $attributes = []): Worker
    {
        static $n = 0;
        $n++;

        return $contractor->workerRecords()->create($attributes + [
            'name' => $name, 'passport_no' => sprintf('B%07d', $n), 'nationality' => 'Nepal', 'permit_no' => sprintf('EP%018d', $n),
            'permit_expires_at' => today()->addYear(), 'passport_expires_at' => today()->addYears(3), 'entered_at' => today()->subYears(2),
        ])->fresh();
    }

    /** A leave application for $worker, sent for approval by $by $daysAgo days ago. */
    private function leaveSentBy(User $by, string $worker, int $daysAgo = 0): ApprovalRequest
    {
        static $n = 0;
        $n++;
        $contractor = $this->contractor();
        $leave = LeaveApplication::create([
            'reference_no' => sprintf('LV-2612-%05d', $n), 'worker_id' => $this->worker($contractor, $worker)->id, 'contractor_id' => $contractor->id,
            'reason' => 'Annual home leave', 'destination' => 'Pokhara, Nepal', 'leave_from' => today()->addDays(100), 'return_by' => today()->addDays(120),
            'status' => 'pending', 'applied_by' => $by->name, 'applied_at' => now(),
        ]);

        $this->travel(-$daysAgo)->days();
        $request = ApprovalRequest::send($leave, $by);
        $this->travelBack();

        return $request;
    }

    /** A draft PLKS renewal with all it needs to be processed, submitted $daysAgo days ago. */
    private function renewalToProcess(string $contractor, int $daysAgo): PermitRenewal
    {
        $contractor = $this->contractor($contractor);
        $on = today()->subDays($daysAgo);
        $renewal = PermitRenewal::create([
            'workorder_no' => PermitRenewal::nextWorkorderNo(today()), 'contractor_id' => $contractor->id, 'branch' => 'KL', 'status' => 'draft',
            'submitted_at' => $on, 'attending_officer' => 'Nurul Nadia', 'created_by' => 'Nurul Nadia', 'sender_name' => 'Encik Izzat', 'sender_phone' => '012',
            'documents_received' => collect(PermitRenewal::REQUIRED_DOCUMENTS)->map(fn () => ['on' => $on->toDateString(), 'by' => 'Nurul Nadia'])->all(),
            'receipt_no' => 'OR100001-KL',
        ]);
        $renewal->addWorkers([$this->worker($contractor, "Worker of {$contractor->name}", ['type' => 'normal', 'permit_expires_at' => today()->addDays(60)])]);

        return $renewal->refresh();
    }

    /** A batch Operation received $daysAgo days ago, to be processed. */
    private function receivedBatch(string $contractor, int $daysAgo): VdrBatch
    {
        $workorder = VdrWorkorder::create(['contractor_id' => $this->contractor($contractor)->id, 'worker_type' => 'normal', 'workorder_no' => VdrWorkorder::nextWorkorderNo(today()), 'submitted_at' => today()->subDays(40)]);
        $workorder->quota()->create(['approval_no' => 'KDN.IM.S.600-2/2/3', 'approved_count' => 5, 'approved_at' => today()->subMonths(2), 'expires_at' => today()->addMonths(6)]);

        return $workorder->batches()->create([
            'batch_no' => VdrBatch::nextBatchNo(), 'status' => 'received', 'country' => 'Indonesia', 'branch' => 'KL', 'submitted_at' => today()->subDays(40),
            'received_at' => now()->subDays($daysAgo), 'received_by' => 'Nurul Nadia', 'attending_officer' => 'Nurul Nadia', 'sender_name' => 'Encik Izzat', 'sender_phone' => '012',
        ]);
    }

    /** @return list<array{string, string, string}> each one's title, what is to be done, and how long it has waited */
    private function waitingFor(User $user): array
    {
        return array_map(fn (array $item): array => [$item['title'], $item['todo'], WorkToDo::waited($item['since'])], WorkToDo::waitingFor($user)['items']);
    }

    public function test_an_approver_sees_the_requests_waiting_for_them_longest_first_each_opening_to_be_decided(): void
    {
        $ceo = $this->ceo();
        $aida = $this->staff();
        $new = $this->leaveSentBy($aida, 'Bishnu Tamang');
        $old = $this->leaveSentBy($aida, 'Ram Bahadur Rai', daysAgo: 6);

        $this->actingAs($ceo)->get('/home')->assertOk()
            ->assertSeeInOrder(['Waiting for you', $old->title(), 'Ram Bahadur Rai', 'To approve', '6 days', $new->title(), 'Bishnu Tamang', 'To approve', 'Today'])
            ->assertSee('href="'.e(route('notifications', ['tab' => 'approvals', 'request' => $old->id])).'"', false);

        $this->assertSame([], $this->waitingFor($this->staff('Lim Siew Peng')));
    }

    public function test_a_stand_in_sees_what_waits_for_the_approver_who_is_away_and_who_they_stand_in_for(): void
    {
        $ceo = $this->ceo();
        $azman = $this->staff('Nor Azman', ['role' => User::ROLE_MANAGEMENT, 'rank' => 'general_manager', 'modules' => array_keys(User::MODULES)]);
        ApprovalDelegation::factory()->create(['approver_id' => $ceo->id, 'stand_in_id' => $azman->id, 'starts_on' => today(), 'ends_on' => today()->addWeek()]);
        $request = $this->leaveSentBy($this->staff(), 'Bishnu Tamang');

        $this->actingAs($azman)->get('/home')->assertOk()->assertSeeInOrder([$request->title(), 'You stand in for Datuk Hamid.', 'To approve']);
    }

    public function test_an_application_returned_for_correction_waits_for_whoever_sent_it_until_it_is_sent_again(): void
    {
        $ceo = $this->ceo();
        $aida = $this->staff();
        $request = $this->leaveSentBy($aida, 'Bishnu Tamang');
        $request->returnForCorrection($ceo, 'No ticket attached.');

        $this->actingAs($aida)->get('/home')->assertOk()
            ->assertSeeInOrder([$request->title(), 'Returned by Datuk Hamid', 'No ticket attached.', 'Returned to you'])
            ->assertSee('href="'.e(route('labour.leave', ['view' => $request->subject_id])).'"', false)
            ->assertDontSee('My requests');
        $this->assertSame([], $this->waitingFor($this->staff('Lim Siew Peng')));

        $leave = $request->subject->fresh();
        $leave->update(['status' => 'pending']);
        ApprovalRequest::send($leave, $aida);

        $this->assertSame([], $this->waitingFor($aida));
    }

    public function test_an_application_returned_to_someone_who_can_no_longer_change_its_module_does_not_wait_for_them(): void
    {
        $ceo = $this->ceo();
        $aida = $this->staff();
        $this->leaveSentBy($aida, 'Bishnu Tamang')->returnForCorrection($ceo, 'No ticket attached.');

        $aida->update(['view_only_modules' => ['labour']]);

        $this->assertSame([], $this->waitingFor($aida->fresh()));
    }

    public function test_statuses_to_tick_wait_for_those_on_their_status_list_since_they_could_be_ticked(): void
    {
        $renewal = $this->renewalToProcess('Alam Bina Sdn. Bhd.', daysAgo: 9);
        $batch = $this->receivedBatch('Bayu Timur Bhd.', daysAgo: 12);
        $faizal = $this->onStatusList($this->staff('Faizal Rahim'), 'renewal.processed', 'vdr.processed');

        $this->assertSame([
            ["VDR batch {$batch->batch_no}", 'To process', '12 days'],
            ["PLKS renewal {$renewal->workorder_no}", 'To process', '9 days'],
        ], $this->waitingFor($faizal));
        $this->assertSame([], $this->waitingFor($this->staff()));

        $faizal->update(['modules' => ['vdr']]);
        $this->assertSame(["VDR batch {$batch->batch_no}"], array_column($this->waitingFor($faizal->fresh()), 0));
    }

    public function test_a_renewal_returned_to_whoever_processed_it_is_listed_once(): void
    {
        $lim = $this->staff('Lim Siew Peng');
        ApprovalFlow::ofType('permit_renewal')->steps()->update(['approver_id' => $lim->id]);
        $faizal = $this->onStatusList($this->staff('Faizal Rahim'), 'renewal.processed');
        $renewal = $this->renewalToProcess('Alam Bina Sdn. Bhd.', daysAgo: 9);
        $this->assertNull($renewal->markProcessed($faizal));
        $this->assertNull($renewal->approvalRequest->returnForCorrection($lim, 'Wrong receipt.'));

        $this->assertSame([["PLKS renewal {$renewal->workorder_no}", 'Returned to you', 'Today']], $this->waitingFor($faizal));
        $this->assertSame(1, WorkToDo::waitingFor($faizal)['total']);
    }

    public function test_my_requests_say_where_each_one_waits_until_it_is_decided(): void
    {
        $ceo = $this->ceo();
        $aida = $this->staff();
        $chong = $this->staff('Chong Mei Ling');
        ApprovalFlow::ofType('leave')->addStep('Checked by HR', $chong, $chong);
        $request = $this->leaveSentBy($aida, 'Bishnu Tamang', daysAgo: 3);

        $this->actingAs($aida)->get('/home')->assertOk()
            ->assertSeeInOrder(['Nothing is waiting for you', 'My requests', $request->title(), 'Pending HR', '3 days'])
            ->assertSee('href="'.e(route('labour.leave', ['view' => $request->subject_id])).'"', false);

        // Waiting at the CEO since today, not since it was sent
        $request->approve($chong);
        $this->get('/home')->assertSeeInOrder([$request->title(), 'Pending CEO', 'Today']);

        $request->fresh()->approve($ceo);
        $this->get('/home')->assertDontSee('My requests');
    }

    public function test_view_all_shows_every_one_waiting(): void
    {
        $ceo = $this->ceo();
        $aida = $this->staff();
        foreach (range(1, Home::WAITING_SHOWN) as $i) {
            $this->leaveSentBy($aida, "Older {$i}", daysAgo: 5);
        }
        $this->leaveSentBy($aida, 'Bishnu Tamang');

        Livewire::actingAs($ceo)->test(Home::class)
            ->assertSee('View all 9')->assertDontSee('Bishnu Tamang')
            ->call('toggleAllWaiting')
            ->assertSee(['Bishnu Tamang', 'Show fewer']);
    }

    public function test_the_figures_are_those_of_the_modules_the_user_opens(): void
    {
        $this->contractor('Expiring Bhd.', ['membership_expires_at' => today()->addDays(10)]);
        $this->worker($this->contractor(), 'Bishnu Tamang', ['status' => 'active', 'entered_at' => today()->subYears(14)]);
        PaymentAdvice::factory()->create();
        PaymentAdvice::factory()->withdrawn()->create();

        $this->actingAs($this->staff('Chong Mei Ling', ['modules' => ['finance']]))->get('/home')->assertOk()
            ->assertSee(['In your modules', '1 payment advice awaiting payment'])
            ->assertSee('href="'.e(route('finance.advices.index', ['status' => 'waiting'])).'"', false)
            ->assertDontSee('1 contractor expiring')->assertDontSee('13-year limit');

        // Red before amber
        $this->actingAs($this->staff('Aida Kamaruddin', ['modules' => ['contractor', 'labour']]))->get('/home')->assertOk()
            ->assertSeeInOrder(['1 worker past the 13-year limit', '1 contractor expiring'])
            ->assertSee('href="'.e(route('labour.workers', ['status' => 'active', 'limit' => 'over'])).'"', false)
            ->assertDontSee('awaiting payment');
    }

    public function test_the_ceo_has_the_requests_to_approve_alone(): void
    {
        $ceo = $this->ceo();
        $ceo->update(['modules' => ['contractor']]);
        RecentView::record($ceo, 'contractor', $this->contractor('Expiring Bhd.', ['membership_expires_at' => today()->addDays(10)])->id);
        $request = $this->leaveSentBy($ceo, 'Bishnu Tamang');

        Livewire::actingAs($ceo)->test(Home::class)->assertSee([$request->title(), 'To approve'])
            ->assertDontSee('My requests')->assertDontSee('In your modules')->assertDontSee('Recently opened')->assertDontSee('Expiring Bhd.');
    }

    public function test_recently_opened_leaves_out_records_of_modules_no_longer_theirs(): void
    {
        $aida = $this->staff();
        $contractor = $this->contractor('Tiang Utama Bhd.');
        RecentView::record($aida, 'contractor', $contractor->id);
        RecentView::record($aida, 'worker', $this->worker($contractor, 'Bishnu Tamang')->id);

        $this->actingAs($aida)->get('/home')->assertOk()->assertSee('Recently opened')
            ->assertSee('href="'.route('contractors.show', $contractor).'"', false)->assertSee('Bishnu Tamang');

        $aida->update(['modules' => ['contractor']]);
        $this->actingAs($aida->fresh())->get('/home')->assertSee('Tiang Utama Bhd.')->assertDontSee('Bishnu Tamang');
    }

    public function test_new_starts_only_what_the_user_may_change(): void
    {
        $links = fn (string ...$routes): array => array_map(fn (string $route): string => 'href="'.route($route).'"', $routes);

        $this->actingAs($this->staff('Aida Kamaruddin', ['modules' => ['renewal', 'labour'], 'view_only_modules' => ['labour']]))->get('/home')->assertOk()
            ->assertSee($links('renewals.create', 'outsource-renewals.create', 'payment-requests.create'), false)
            ->assertDontSee($links('labour.leave.create'), false)->assertDontSee($links('finance.receipts.create'), false);
    }
}
