<?php

namespace Tests\Feature;

use App\Livewire\Labour\WorkerDetails;
use App\Livewire\LocalTransfers\Create;
use App\Livewire\LocalTransfers\Dashboard;
use App\Livewire\LocalTransfers\Index;
use App\Livewire\LocalTransfers\Show;
use App\Livewire\Notifications\Index as Notifications;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\Tag;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerContract;
use App\Notifications\ApprovalDecided;
use App\Notifications\ApprovalRequested;
use App\Notifications\LocalTransferNotice;
use App\Notifications\SystemAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class LocalTransferTest extends TestCase
{
    use RefreshDatabase;

    private function contractor(string $name, array $attributes = []): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create(array_merge([
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => $name, 'ssm_no' => "S{$n}",
            'cidb_grade' => 'G5', 'cidb_expires_at' => today()->addYear(), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'PIC', 'phone' => '012', 'workers' => 0, 'status' => 'active',
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01',
        ], $attributes));
    }

    private function worker(Contractor $c, string $name, array $attributes = []): Worker
    {
        static $n = 0;
        $n++;

        $worker = $c->workerRecords()->create(array_merge([
            'name' => $name, 'passport_no' => sprintf('T%07d', $n), 'nationality' => 'Nepal',
            'permit_expires_at' => today()->addYear(), 'passport_expires_at' => today()->addYears(3), 'entered_at' => today()->subYears(2),
        ], $attributes))->fresh();
        $worker->employments()->create(['contractor_id' => $c->id, 'started_at' => today()->subYears(2)]);

        return $worker;
    }

    private function staff(string $name = 'Aida'): User
    {
        return User::factory()->create(['name' => $name, 'role' => User::ROLE_STAFF]);
    }

    private function management(): User
    {
        return User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
    }

    /** A transfer of $workers from $from to $to, submitted $daysAgo days ago. */
    private function transfer(Contractor $from, Contractor $to, array $workers, string $status = 'requested', int $daysAgo = 1, array $attributes = []): LocalTransfer
    {
        static $n = 0;
        $n++;

        $transfer = LocalTransfer::create(array_merge([
            'from_contractor_id' => $from->id, 'to_contractor_id' => $to->id, 'reference_no' => sprintf('LT-2612-%05d', $n),
            'workers_count' => count($workers), 'status' => $status, 'submitted_at' => today()->subDays($daysAgo), 'reason' => 'Project ended.',
            // Requested: as if HOU Operation had verified it, waiting for the CEO.
            'approval_step' => $status === 'requested' ? 'ceo_approved' : null,
        ], $attributes));
        $transfer->workers()->attach(collect($workers)->pluck('id'));

        return $transfer;
    }

    public function test_local_transfer_has_a_dashboard_and_a_list_with_three_tabs_for_staff(): void
    {
        $this->actingAs($this->staff())->get(route('local-transfers.index'))->assertOk()
            ->assertSee('href="'.route('local-transfers.dashboard').'"', false)
            ->assertSeeInOrder(['Local Transfer', 'Dashboard', 'All local transfers', 'All Local Transfers', 'Contractors', 'Workers', 'Activity']);
        $this->get(route('local-transfers.dashboard'))->assertOk()->assertSee('Local transfer dashboard');
        $this->get(route('local-transfers.create'))->assertOk()->assertSee('New local transfer');

        $this->actingAs($this->management());
        $this->get(route('local-transfers.index'))->assertForbidden();
        $this->get(route('local-transfers.dashboard'))->assertForbidden();
        $this->get(route('local-transfers.create'))->assertForbidden();
    }

    public function test_transfer_details_page_shows_the_contractors_workers_approval_and_activity_as_tabs(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.', ['pic_name' => 'Encik Rahman']);
        $staff = $this->staff();
        $transfer = $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai')]);
        ApprovalRequest::submit($transfer, $staff)->approve($this->management(), 'Quota checked.');

        $this->actingAs($staff)->get(route('local-transfers.show', $transfer))->assertOk()
            ->assertSeeInOrder(['Transfer details', $transfer->reference_no, 'Handover', 'Next: hand over the workers.'])
            ->assertSeeInOrder(['Contractors', 'Workers', 'Approval', 'Activity'])
            ->assertSeeInOrder(['Sending contractor', 'Bina Jaya Sdn. Bhd.', 'Receiving contractor', 'Mega Bina Sdn. Bhd.', 'Encik Rahman', 'Project ended.'])
            ->assertSeeInOrder(['Ram Bahadur Rai', 'Bina Jaya Sdn. Bhd.'])
            // Sent straight for approval, before HOU Operation verified transfers.
            ->assertSeeInOrder(['1. Verified by HOU Operation', 'Not on record', 'Sent for approval before this step was added.', '2. Approved by CEO', 'Done', 'Datuk Hamid', 'Quota checked.'])
            ->assertSeeInOrder(['Approved by Datuk Hamid', 'Quota checked.', 'Requested by Aida']);

        $this->actingAs($this->management())->get(route('local-transfers.show', $transfer))->assertForbidden();
    }

    public function test_contractors_tab_searches_and_filters_transfers(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $tiang = $this->contractor('Tiang Utama Bhd.');
        $old = $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai')], 'approved', daysAgo: 15);
        $recent = $this->transfer($bina, $tiang, [$this->worker($bina, 'Hari Magar')]);
        $done = $this->transfer($mega, $tiang, [$this->worker($mega, 'Bishnu Tamang')], 'completed', daysAgo: 20);

        $page = Livewire::actingAs($this->staff())->test(Index::class)
            ->assertSee([$old->reference_no, $recent->reference_no, $done->reference_no]);

        $page->set('search', 'tiang')->assertSee([$recent->reference_no, $done->reference_no])->assertDontSee($old->reference_no);
        $page->set('search', '')->set('status', 'completed')->assertSee($done->reference_no)->assertDontSee($recent->reference_no);

        // Open for longer than the limit: the completed one is older but closed.
        $page->set('status', '')->set('overdue', true)
            ->assertSee($old->reference_no)->assertDontSee([$recent->reference_no, $done->reference_no]);
    }

    public function test_workers_tab_lists_each_worker_in_a_transfer(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai'), $this->worker($bina, 'Hari Magar')]);
        $this->worker($bina, 'Bishnu Tamang');

        Livewire::actingAs($this->staff())->withQueryParams(['tab' => 'workers'])->test(Index::class)
            ->assertSee(['Hari Magar', 'Ram Bahadur Rai'])->assertDontSee('Bishnu Tamang')
            ->set('workerSearch', 'hari')->assertSee('Hari Magar')->assertDontSee('Ram Bahadur Rai');
    }

    public function test_workers_tab_pages_through_every_worker_newest_transfer_first(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $this->transfer($bina, $mega, [$this->worker($bina, 'Worker 01B'), $this->worker($bina, 'Worker 01A')], daysAgo: 1);
        foreach (range(2, 17) as $day) {
            $this->transfer($bina, $mega, [$this->worker($bina, sprintf('Worker %02d', $day))], status: $day >= 16 ? 'completed' : 'requested', daysAgo: $day);
        }
        $names = fn ($list) => collect($list->instance()->transferWorkers->items())->map(fn ($row) => $row->worker->name)->all();

        $list = Livewire::actingAs($this->staff())->withQueryParams(['tab' => 'workers'])->test(Index::class);

        $this->assertSame(18, $list->instance()->transferWorkers->total());
        $this->assertSame([
            'Worker 01A', 'Worker 01B', 'Worker 02', 'Worker 03', 'Worker 04', 'Worker 05', 'Worker 06', 'Worker 07',
            'Worker 08', 'Worker 09', 'Worker 10', 'Worker 11', 'Worker 12', 'Worker 13', 'Worker 14',
        ], $names($list));
        $list->call('nextPage', 'workersPage');
        $this->assertSame(['Worker 15', 'Worker 16', 'Worker 17'], $names($list));
        $list->set('workerStatus', 'completed');
        $this->assertSame(['Worker 16', 'Worker 17'], $names($list));
        $this->assertSame(2, $list->instance()->transferWorkers->total());
    }

    public function test_activity_tab_shows_what_happened_to_transfers_newest_first(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $staff = $this->staff();
        $transfer = $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai')]);
        ApprovalRequest::submit($transfer, $staff)->approve($this->management(), 'Quota checked.');
        $transfer->fresh()->handOver(today(), 'Aida');

        $page = Livewire::actingAs($staff)->withQueryParams(['tab' => 'activity'])->test(Index::class)
            ->assertSeeInOrder(['Transferred', '1 worker moved.', 'Approved', 'Quota checked.', 'Datuk Hamid', 'Requested', '1 worker · Project ended.']);

        $page->set('event', 'approved')->assertSee('Quota checked.')->assertDontSee('1 worker moved.');

        // A search finds events by the person who acted
        $page->set('event', '')->set('activitySearch', 'datuk')->assertSee('Quota checked.')->assertDontSee(['1 worker moved.', '1 worker · Project ended.']);
    }

    public function test_a_new_transfer_checks_the_contractors_and_workers(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $suspended = $this->contractor('Cahaya Timur Bhd.', ['status' => 'suspended']);
        $ram = $this->worker($bina, 'Ram Bahadur Rai');
        $expired = $this->worker($bina, 'Hari Magar', ['permit_expires_at' => today()->subDay()]);
        $busy = $this->worker($bina, 'Bishnu Tamang');
        $outsourced = $this->worker($bina, 'Sita Gurung', ['type' => 'outsource']);
        $this->transfer($bina, $mega, [$busy]);

        // The workers are listed once the worker type is chosen, and only workers of that type.
        $form = Livewire::actingAs($this->staff())->test(Create::class)
            ->set('fromId', (string) $bina->id)
            ->assertDontSee('Ram Bahadur Rai')
            ->call('submit')->assertHasErrors(['workerType' => 'required'])->assertSee('Choose the worker type: Normal or Outsource.')
            ->set('workerType', 'normal')
            ->assertSee(['Permit expired', 'In another transfer'])->assertDontSee('Sita Gurung')
            ->assertDontSee($suspended->name.' · ')
            ->set('reason', 'Project ended.');

        $form->set('toId', (string) $bina->id)->call('submit')
            ->assertHasErrors(['toId' => 'Choose a different contractor to transfer to.', 'workerIds' => 'Select at least one worker.']);
        $form->set('toId', (string) $suspended->id)->call('submit')
            ->assertHasErrors(['toId' => 'Cahaya Timur Bhd. is suspended. Only an active contractor can take workers.']);
        $form->set('toId', (string) $mega->id)->set('workerIds', [(string) $ram->id, (string) $expired->id, (string) $busy->id, (string) $outsourced->id])->call('submit')
            ->assertHasErrors(['workerIds.1' => 'not_in', 'workerIds.2' => 'not_in', 'workerIds.3' => 'exists'])->assertHasNoErrors('workerIds.0');

        $this->assertSame(1, LocalTransfer::count());
    }

    /** Staff holding HOU Operation, who verify transfers. */
    private function hou(string $name = 'Lim Siew Peng'): User
    {
        return User::factory()->create(['name' => $name, 'role' => User::ROLE_STAFF, 'position' => 'hou_operation']);
    }

    public function test_a_new_transfer_is_verified_by_hou_operation_then_approved_by_the_ceo(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $ram = $this->worker($bina, 'Ram Bahadur Rai', ['type' => 'outsource']);
        $staff = $this->staff();
        $hou = $this->hou();
        $vdrOnlyHou = User::factory()->create(['role' => User::ROLE_STAFF, 'position' => 'hou_operation', 'modules' => ['vdr']]);
        $ceo = $this->management();

        // Started from the worker (global search): the sending contractor, the worker type and the worker are filled in.
        Livewire::actingAs($staff)->withQueryParams(['worker' => $ram->id])->test(Create::class)
            ->assertSet('fromId', (string) $bina->id)->assertSet('workerType', 'outsource')->assertSet('workerIds', [(string) $ram->id])
            ->set('toId', (string) $mega->id)->set('reason', 'Workers needed at the new site.')
            ->call('submit')->assertHasNoErrors()->assertRedirect(route('local-transfers.index'));

        // First HOU Operation (who open Local Transfer) are told; the CEO not yet.
        $transfer = LocalTransfer::sole();
        $this->assertSame(['LT-'.now()->format('ym').'-00001', 'requested', 'outsource', 1, [$ram->id]],
            [$transfer->reference_no, $transfer->status, $transfer->worker_type, $transfer->workers_count, $transfer->workers->pluck('id')->all()]);
        $this->assertSame(['Waiting for HOU Operation', $staff->id, null], [$transfer->stageLabel(), $transfer->requested_by_id, $transfer->approvalRequest]);
        $this->assertSame(LocalTransferNotice::class, $hou->notifications()->sole()->type);
        $this->assertSame([0, 0], [$vdrOnlyHou->notifications()->count(), $ceo->notifications()->count()]);

        // Only HOU Operation verify it.
        Livewire::actingAs($staff)->test(Show::class, ['transfer' => $transfer])
            ->assertSee('Waiting for HOU Operation: verify the transfer (step 1 of 2)')->assertSee('Lim Siew Peng can do this step')
            ->call('verify')->assertForbidden();
        Livewire::actingAs($hou)->test(Show::class, ['transfer' => $transfer])
            ->assertSee('Your step: verify the transfer (step 1 of 2)')
            ->call('startVerify')->set('stepComment', 'Quota checked.')->call('verify')->assertHasNoErrors();

        // Then the CEO, asked on behalf of whoever requested it.
        $transfer->refresh();
        $request = $transfer->approvalRequest;
        $this->assertSame(['Waiting for the CEO', 'verified', 'Lim Siew Peng', 'Quota checked.'], [$transfer->stageLabel(), $transfer->hou_outcome, $transfer->hou_by, $transfer->hou_note]);
        $this->assertSame(['pending', $staff->id], [$request->status, $request->requested_by]);
        $this->assertSame(0, $hou->unreadNotifications()->count());
        Livewire::actingAs($staff)->withQueryParams(['tab' => 'approval'])->test(Show::class, ['transfer' => $transfer])->assertSet('tab', 'approval')
            ->assertSeeInOrder(['1. Verified by HOU Operation', 'Done', 'Lim Siew Peng', 'Quota checked.', '2. Approved by CEO', 'Waiting', 'The CEO']);
        $notification = $ceo->notifications()->sole();
        $this->assertSame([ApprovalRequested::class, '1 outsource worker from Bina Jaya Sdn. Bhd. to Mega Bina Sdn. Bhd. Requested by Aida.'],
            [$notification->type, $notification->data['text']]);

        Livewire::actingAs($ceo)->test(Notifications::class)->call('showRequest', $request->id)
            ->assertSee('Verified by HOU Operation')->assertSee('Quota checked.')->call('approve')->assertHasNoErrors();
        $this->assertSame(['approved', null], [$transfer->fresh()->status, $transfer->fresh()->approval_step]);
        $this->assertSame(ApprovalDecided::class, $staff->notifications()->sole()->type);

        Livewire::actingAs($staff)->withQueryParams(['tab' => 'activity'])->test(Index::class)
            ->assertSeeInOrder(['Approved', 'Datuk Hamid', 'Verified by HOU Operation', 'Quota checked.', 'Lim Siew Peng', 'Requested', 'Aida']);
    }

    public function test_hou_operation_or_the_ceo_may_reject_a_transfer_which_ends_it(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $staff = $this->staff();
        $hou = $this->hou();
        $ceo = $this->management();
        $atHou = fn (string $worker) => $this->transfer($bina, $mega, [$this->worker($bina, $worker)],
            attributes: ['approval_step' => 'hou_verified', 'requested_by_id' => $staff->id]);

        // HOU Operation reject it with the reason: it ends, and whoever requested it is told.
        $first = $atHou('Ram Bahadur Rai');
        Livewire::actingAs($hou)->test(Show::class, ['transfer' => $first])
            ->call('startReject')->call('reject')->assertHasErrors('rejectReason')
            ->set('rejectReason', 'No quota left.')->call('reject')->assertHasNoErrors()
            ->assertSee('Rejected by Lim Siew Peng (HOU Operation)')->assertSee('Reason: No quota left.');
        $this->assertSame(['rejected', null, 'rejected', null], [$first->fresh()->status, $first->fresh()->approval_step, $first->fresh()->hou_outcome, $first->fresh()->approvalRequest]);
        $this->assertSame(['Transfer '.$first->reference_no.' rejected by HOU Operation', 'red'],
            [$staff->notifications()->sole()->data['title'], $staff->notifications()->sole()->data['color']]);
        $this->assertSame(0, $ceo->notifications()->count());
        $this->assertSame(['Rejected', 'Not reached'], array_column($first->fresh()->approvalRows(), 'status'));

        // Verified, then the CEO rejects it.
        $second = $atHou('Hari Magar');
        $second->verify($hou);
        Livewire::actingAs($ceo)->test(Notifications::class)->call('showRequest', $second->fresh()->approvalRequest->id)
            ->set('decisionNote', 'The receiving contractor is under review.')->call('reject')->assertHasNoErrors();
        $this->assertSame(['rejected', null], [$second->fresh()->status, $second->fresh()->approval_step]);
        $this->assertSame(['Done', 'Rejected'], array_column($second->fresh()->approvalRows(), 'status'));
    }

    public function test_handover_moves_the_workers_and_their_employment(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.', ['workers' => 2]);
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        [$ram, $hari] = [$this->worker($bina, 'Ram Bahadur Rai'), $this->worker($bina, 'Hari Magar')];
        $transfer = $this->transfer($bina, $mega, [$ram], daysAgo: 3);
        ApprovalRequest::submit($transfer, $this->staff())->approve($this->management());

        // From the list's row menu: the page opens on the handover step, dated today.
        $page = Livewire::actingAs($this->staff('Faizal'))->withQueryParams(['action' => 'handover'])->test(Show::class, ['transfer' => $transfer->fresh()])
            ->assertSet('handoverDate', today()->toDateString());
        $page->set('handoverDate', today()->addDay()->toDateString())->call('handOver')->assertHasErrors('handoverDate');
        $page->set('handoverDate', today()->subDay()->toDateString())->call('handOver')->assertHasErrors('handoverDate');
        $page->set('handoverDate', today()->toDateString())->call('handOver')->assertHasNoErrors();

        $this->assertSame(['completed', 'Faizal'], [$transfer->fresh()->status, $transfer->fresh()->completed_by]);
        $this->assertSame([$mega->id, $bina->id], [$ram->fresh()->contractor_id, $hari->fresh()->contractor_id]);
        $this->assertSame([1, 1], [$bina->fresh()->workers, $mega->fresh()->workers]);

        [$now, $before] = $ram->employments()->get()->all();
        $this->assertSame([$mega->id, $transfer->id, null], [$now->contractor_id, $now->local_transfer_id, $now->ended_at]);
        $this->assertSame([$bina->id, today()->toDateString()], [$before->contractor_id, $before->ended_at->toDateString()]);
    }

    public function test_a_transfer_is_not_handed_over_when_a_worker_is_no_longer_active(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $ram = $this->worker($bina, 'Ram Bahadur Rai');
        $transfer = $this->transfer($bina, $mega, [$ram], 'approved');
        $ram->update(['status' => 'inactive']);

        Livewire::actingAs($this->staff())->test(Show::class, ['transfer' => $transfer])
            ->call('startHandover')->call('handOver')
            ->assertHasErrors(['handoverDate' => 'Ram Bahadur Rai is no longer active.']);

        $this->assertSame([$bina->id, 'approved'], [$ram->fresh()->contractor_id, $transfer->fresh()->status]);
    }

    public function test_cancelling_a_transfer_withdraws_the_request_to_the_ceo(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $staff = $this->staff();
        $management = $this->management();
        $transfer = $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai')]);
        $request = ApprovalRequest::submit($transfer, $staff);

        $page = Livewire::actingAs($staff)->test(Show::class, ['transfer' => $transfer])->call('startCancel');
        $page->call('cancel')->assertHasErrors(['cancelReason' => 'required']);
        $page->set('cancelReason', 'No longer needed.')->call('cancel')->assertHasNoErrors();

        $this->assertSame(['cancelled', 'Aida', 'No longer needed.'], [$transfer->fresh()->status, $transfer->fresh()->cancelled_by, $transfer->fresh()->cancel_reason]);
        $this->assertSame('withdrawn', $request->fresh()->status);
        $this->assertSame(0, $management->unreadNotifications()->count());
        $this->assertSame(['Not on record', 'Cancelled'], array_column($transfer->fresh()->approvalRows(), 'status'));

        // Cancelled while it waited for HOU Operation: the CEO's step was never reached.
        $atHou = $this->transfer($bina, $mega, [$this->worker($bina, 'Hari Magar')], attributes: ['approval_step' => 'hou_verified']);
        $atHou->cancel('No longer needed.', 'Aida');
        $this->assertSame(['Cancelled', 'Not reached'], array_column($atHou->fresh()->approvalRows(), 'status'));
    }

    public function test_a_request_opens_its_transfer_and_is_checked_before_approval(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $staff = $this->staff();
        $transfer = $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai')]);
        $request = ApprovalRequest::submit($transfer, $staff);

        $this->assertSame(route('local-transfers.show', $transfer), $request->recordUrl());
        $this->actingAs($staff)->get($request->recordUrl())->assertOk()->assertSee([$transfer->reference_no, 'Ram Bahadur Rai', 'Project ended.']);

        $mega->update(['status' => 'suspended']);
        $this->assertSame('Mega Bina Sdn. Bhd. is suspended. Only an active contractor can take workers.', $request->fresh()->problem());
    }

    public function test_an_outsource_transfer_gets_its_contract_before_the_handover(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.', ['workers' => 1]);
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $ram = $this->worker($bina, 'Ram Bahadur Rai', ['type' => 'outsource']);
        $transfer = $this->transfer($bina, $mega, [$ram], daysAgo: 3, attributes: ['worker_type' => 'outsource']);
        $request = ApprovalRequest::submit($transfer, $this->staff());
        $request->approve($this->management());
        $this->assertSame('Generate the contract, then hand over the workers.', $request->fresh()->nextStep());

        $page = Livewire::actingAs($this->staff('Faizal'))->test(Show::class, ['transfer' => $transfer->fresh()])
            ->call('startHandover')->call('handOver')->assertHasErrors(['handoverDate' => 'Generate the contract before the handover.']);

        // From the list's row menu: the page opens on the contract step, starting today.
        $page = Livewire::actingAs($this->staff('Faizal'))->withQueryParams(['action' => 'contract'])->test(Show::class, ['transfer' => $transfer->fresh()])
            ->assertSet('contractStart', today()->toDateString());
        $page->set('contractStart', today()->subDays(4)->toDateString())->call('generateContract')->assertHasErrors('contractStart');
        $page->set('contractStart', today()->addDays(91)->toDateString())->call('generateContract')->assertHasErrors(['contractStart' => 'The contract must start within 90 days.']);
        $page->set('contractStart', today()->addDays(10)->toDateString())->call('generateContract')->assertHasNoErrors();

        $transfer->refresh();
        $this->assertSame(['OSC-'.now()->format('ym').'-00001', today()->addDays(10)->toDateString(), today()->addDays(10)->addYear()->subDay()->toDateString(), 'Faizal'],
            [$transfer->contract_no, $transfer->contract_starts_at->toDateString(), $transfer->contract_ends_at->toDateString(), $transfer->contract_generated_by]);
        $this->assertSame('Hand over the workers.', $request->fresh()->nextStep());

        // The year runs from the handover, not the planned start; the worker's contract expiry follows it.
        $page->call('startHandover')->set('handoverDate', today()->toDateString())->call('handOver')->assertHasNoErrors();

        $end = today()->addYear()->subDay()->toDateString();
        $this->assertSame(['completed', today()->toDateString(), $end], [$transfer->fresh()->status, $transfer->fresh()->contract_starts_at->toDateString(), $transfer->fresh()->contract_ends_at->toDateString()]);
        $this->assertSame([$mega->id, $end], [$ram->fresh()->contractor_id, $ram->fresh()->contract_expires_at->toDateString()]);
        $this->assertSame([12, $end], [$ram->contracts()->sole()->period_months, $ram->contracts()->sole()->ends_at->toDateString()]);
    }

    /** Worker $worker on a contract with $contractor that started $monthsAgo months ago. */
    private function onContract(Worker $worker, Contractor $contractor, int $monthsAgo = 6): WorkerContract
    {
        return WorkerContract::create([
            'contract_no' => 'OSC-2606-00001', 'contractor_id' => $contractor->id, 'worker_id' => $worker->id, 'period_months' => 12,
            'starts_at' => today()->subMonths($monthsAgo), 'ends_at' => today()->subMonths($monthsAgo)->addYear()->subDay(),
        ]);
    }

    public function test_the_contractor_pickers_search_as_you_type_and_keep_the_one_chosen(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $this->worker($bina, 'Ram Bahadur Rai');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $cahaya = $this->contractor('Cahaya Timur Bhd.');

        $form = Livewire::actingAs($this->staff())->test(Create::class)->set('fromId', (string) $bina->id)
            ->set('toSearch', 'cahaya');
        $this->assertSame([$cahaya->id], $form->instance()->toOptions->pluck('id')->all());

        // Searching again keeps the contractor already chosen in the list, first
        $form->set('toId', (string) $mega->id)->set('toSearch', 'cahaya');
        $this->assertSame([$mega->id, $cahaya->id], $form->instance()->toOptions->pluck('id')->all());

        // Only contractors with active workers to move are offered as the sender
        $this->assertSame([$bina->id], $form->set('fromSearch', 'bhd')->instance()->fromOptions->pluck('id')->all());
    }

    public function test_workers_go_back_to_clab_and_on_from_clab_to_a_new_contractor(): void
    {
        $clab = Contractor::clab();
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.', ['workers' => 1]);
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $sita = $this->worker($bina, 'Sita Gurung', ['type' => 'outsource', 'contract_expires_at' => today()->addMonths(6)]);
        $contract = $this->onContract($sita, $bina);

        // CLAB comes first on both sides
        $form = Livewire::actingAs($this->staff())->test(Create::class)->set('fromId', (string) $bina->id);
        $this->assertSame($clab->id, $form->instance()->toOptions->first()->id);
        $form->assertSee('CLAB · return the workers')
            ->set('toId', (string) $clab->id)->set('workerType', 'outsource')->set('workerIds', [(string) $sita->id])->set('reason', 'Project ended.')
            ->call('submit')->assertHasNoErrors();

        // A return needs no contract
        $transfer = LocalTransfer::sole();
        ApprovalRequest::submit($transfer, $this->staff())->approve($this->management());
        $page = Livewire::actingAs($this->staff('Faizal'))->test(Show::class, ['transfer' => $transfer->fresh()])->assertSee('Return to CLAB');
        $this->assertFalse($transfer->fresh()->canGenerateContract());
        $page->call('startHandover')->call('handOver')->assertHasNoErrors();

        $sita->refresh();
        $this->assertSame([$clab->id, null, 1, 0], [$sita->contractor_id, $sita->contract_expires_at, $clab->fresh()->workers, $bina->fresh()->workers]);
        $this->assertSame([today()->toDateString(), "Returned to CLAB by {$transfer->reference_no}."], [$contract->fresh()->ended_at->toDateString(), $contract->fresh()->end_reason]);
        $this->assertSame(1, $sita->contracts()->count());
        Livewire::test(WorkerDetails::class, ['worker' => $sita])->assertSee('Held by CLAB');

        // From CLAB, outsourced workers go on a new contract
        $next = $this->transfer($clab, $mega, [$sita], 'approved', attributes: ['worker_type' => 'outsource']);
        $this->assertTrue($next->canGenerateContract());
        Livewire::test(Create::class)->assertSee('CLAB · workers CLAB holds');
    }

    public function test_a_worker_with_an_expired_permit_can_be_returned_to_clab_and_stays_hired_only_while_the_permit_is_valid(): void
    {
        $clab = Contractor::clab();
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.', ['workers' => 2]);
        $ram = $this->worker($bina, 'Ram Bahadur Rai', ['substatus' => 'Hired', 'permit_expires_at' => today()]);
        $hari = $this->worker($bina, 'Hari Magar', ['substatus' => 'Hired', 'permit_expires_at' => today()->subDay()]);

        // An expired permit: back to CLAB only
        $form = Livewire::actingAs($this->staff())->test(Create::class)->set('fromId', (string) $bina->id)->set('workerType', 'normal')
            ->set('toId', (string) $this->contractor('Mega Bina Sdn. Bhd.')->id)->assertSee('Permit expired: return to CLAB only');
        $this->assertArrayHasKey($hari->id, $form->instance()->unavailable);
        $form->set('toId', (string) $clab->id);
        $this->assertSame([], $form->instance()->unavailable);

        $transfer = $this->transfer($bina, $clab, [$ram, $hari], 'approved');

        Livewire::actingAs($this->staff('Faizal'))->test(Show::class, ['transfer' => $transfer])->call('startHandover')->call('handOver')->assertHasNoErrors();

        $this->assertSame([$clab->id, 'active', 'Hired', 0], [$ram->fresh()->contractor_id, $ram->fresh()->status, $ram->fresh()->substatus, $ram->statusChanges()->count()]);
        $change = $hari->statusChanges()->sole();
        $this->assertSame([$clab->id, 'active', 'Permit Expired'], [$hari->fresh()->contractor_id, $hari->fresh()->status, $hari->fresh()->substatus]);
        $this->assertSame(['Hired', 'Permit Expired', "Returned to CLAB by {$transfer->reference_no} with the work permit expired.", 'Faizal'],
            [$change->from_substatus, $change->to_substatus, $change->reason, $change->changed_by]);
    }

    public function test_each_outsourced_worker_goes_on_their_own_contract_for_its_length(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.', ['workers' => 1]);
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $ram = $this->worker($bina, 'Ram Bahadur Rai', ['type' => 'outsource']);
        $before = $this->onContract($ram, $bina);
        $transfer = $this->transfer($bina, $mega, [$ram], daysAgo: 3, attributes: ['worker_type' => 'outsource']);
        ApprovalRequest::submit($transfer, $this->staff())->approve($this->management());

        // Usually 12 months; at most 12
        $page = Livewire::actingAs($this->staff('Faizal'))->test(Show::class, ['transfer' => $transfer->fresh()])
            ->call('startContract')->assertSet('contractMonths', '12');
        $page->set('contractMonths', '13')->call('generateContract')->assertHasErrors(['contractMonths' => 'max']);
        $page->set('contractMonths', '6')->call('generateContract')->assertHasNoErrors();
        $end = today()->addMonths(6)->subDay()->toDateString();
        $this->assertSame([6, $end], [$transfer->fresh()->contract_months, $transfer->fresh()->contract_ends_at->toDateString()]);
        $this->get(route('local-transfers.contract', $transfer))->assertSee('for a period of 6 months');

        // The handover ends the contract the worker was on and starts this one
        $page->call('startHandover')->call('handOver')->assertHasNoErrors();
        $this->assertSame([today()->toDateString(), "Transferred to Mega Bina Sdn. Bhd. by {$transfer->reference_no}."], [$before->fresh()->ended_at->toDateString(), $before->fresh()->end_reason]);
        $now = $ram->contracts()->first();
        $this->assertSame([$mega->id, $transfer->fresh()->contract_no, $transfer->id, 6, today()->toDateString(), $end, null, 'Faizal'],
            [$now->contractor_id, $now->contract_no, $now->local_transfer_id, $now->period_months, $now->starts_at->toDateString(), $now->ends_at->toDateString(), $now->ended_at, $now->created_by]);
        Livewire::test(WorkerDetails::class, ['worker' => $ram])->set('tab', 'employment')
            ->assertSee(['Outsource contracts', 'Current', '6 months', 'Ended early', 'Transferred to Mega Bina Sdn. Bhd.']);
    }

    public function test_the_13_year_limit_blocks_transfers_to_contractors_and_contracts_that_run_past_it(): void
    {
        $clab = Contractor::clab();
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $hari = $this->worker($bina, 'Hari Magar', ['entered_at' => today()->subYears(13)]);
        $bishnu = $this->worker($bina, 'Bishnu Tamang', ['type' => 'outsource', 'entered_at' => today()->addMonths(8)->subYears(13)]);

        // Past the limit: back to CLAB only
        $form = Livewire::actingAs($this->staff())->test(Create::class)->set('fromId', (string) $bina->id)->set('workerType', 'normal')
            ->set('toId', (string) $mega->id)->assertSee('Past the 13-year limit: return to CLAB only');
        $this->assertArrayHasKey($hari->id, $form->instance()->unavailable);
        $form->set('toId', (string) $clab->id);
        $this->assertArrayNotHasKey($hari->id, $form->instance()->unavailable);

        $late = $this->transfer($bina, $mega, [$hari], 'approved');
        Livewire::test(Show::class, ['transfer' => $late])->call('startHandover')->call('handOver')
            ->assertHasErrors(['handoverDate' => 'Hari Magar is past the 13-year limit and can only go back to CLAB.']);

        // Reaching the limit within the contract: shorten it
        $limit = today()->addMonths(8)->subDay()->format('d M Y');
        $transfer = $this->transfer($bina, $mega, [$bishnu], 'approved', attributes: ['worker_type' => 'outsource']);
        $page = Livewire::test(Show::class, ['transfer' => $transfer])->call('startContract')->call('generateContract')->assertHasErrors('contractMonths');
        $this->assertSame("Bishnu Tamang: 13-year limit on {$limit}, before the contract ends (".today()->addYear()->subDay()->format('d M Y').'). Shorten the contract or leave them out of the transfer.',
            $page->errors()->first('contractMonths'));
        $page->set('contractMonths', '6')->call('generateContract')->assertHasNoErrors();
        $this->assertSame(6, $transfer->fresh()->contract_months);
    }

    public function test_the_contract_prints_for_staff_once_generated(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $transfer = $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai', ['type' => 'outsource'])], 'approved', attributes: ['worker_type' => 'outsource']);
        $staff = $this->staff();

        $this->actingAs($staff)->get(route('local-transfers.contract', $transfer))->assertNotFound();

        $transfer->generateContract(today(), 'Aida');
        $this->actingAs($staff)->get(route('local-transfers.contract', $transfer))->assertOk()
            ->assertSee([$transfer->contract_no, 'Mega Bina Sdn. Bhd.', 'Ram Bahadur Rai', today()->addYear()->subDay()->format('d F Y')]);
        $this->actingAs($this->management())->get(route('local-transfers.contract', $transfer))->assertForbidden();
    }

    public function test_outsourced_workers_due_back_to_clab_are_flagged_and_alerted(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $placed = fn (string $name, int $endsInDays, array $worker = []) => $this->transfer($bina, $mega, [$this->worker($mega, $name, ['type' => 'outsource'] + $worker)], 'completed', 400, [
            'worker_type' => 'outsource', 'completed_at' => today()->addDays($endsInDays)->subYear(), 'contract_no' => 'OSC-'.$name,
            'contract_starts_at' => today()->addDays($endsInDays)->subYear(), 'contract_ends_at' => today()->addDays($endsInDays),
        ]);
        $soon = $placed('Ram Bahadur Rai', 20);
        $overdue = $placed('Hari Magar', -5);
        $returned = $placed('Bishnu Tamang', -5, ['status' => 'inactive']);
        $later = $placed('Sita Gurung', 200);
        $normal = $this->transfer($bina, $mega, [$this->worker($mega, 'Gopal Thapa')], 'completed', 30, ['completed_at' => today()->subDays(20)]);

        $this->assertSame(['soon', 'overdue', null, null], [$soon->returnTone(), $overdue->returnTone(), $returned->returnTone(), $later->returnTone()]);

        $staff = $this->staff();
        Livewire::actingAs($staff)->test(Index::class)
            ->assertSee('2 outsource transfers due back to CLAB, 1 overdue')
            ->call('showDueBack')->assertSet('dueBack', true)
            ->assertSee([$soon->reference_no, $overdue->reference_no, 'Overdue to CLAB'])->assertDontSee([$returned->reference_no, $later->reference_no, $normal->reference_no])
            ->set('dueBack', false)->set('workerType', 'normal')
            ->assertSee($normal->reference_no)->assertDontSee($soon->reference_no);

        Livewire::actingAs($staff)->test(Show::class, ['transfer' => $overdue])->assertSee('Overdue: workers were due back to CLAB on');

        $this->artisan('skim:alerts')->assertSuccessful();
        $alert = $staff->notifications()->where('type', SystemAlert::class)->where('data->key', 'like', 'outsource-due-back:%')->sole();
        $this->assertSame(['2 outsource transfers due back to CLAB, 1 overdue', route('local-transfers.index', ['due_back' => 1])], [$alert->data['title'], $alert->data['url']]);
    }

    public function test_dashboard_shows_workers_moved_each_month_top_receivers_and_who_is_due_back(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $kota = $this->contractor('Kota Bina Sdn. Bhd.');
        $moved = fn (Contractor $to, int $workers, string $type, $completedAt) => $this->transfer($bina, $to,
            collect(range(1, $workers))->map(fn () => $this->worker($bina, 'Worker'))->all(), 'completed', 30,
            ['worker_type' => $type, 'completed_at' => $completedAt]);
        $moved($mega, 2, 'normal', today());
        $moved($kota, 1, 'outsource', today()->startOfMonth()->subMonths(3));
        $moved($kota, 5, 'normal', today()->startOfMonth()->subMonths(12));
        $this->transfer($bina, $mega, [$this->worker($bina, 'Waiting')]);
        $dueBack = fn (int $endsInDays) => $this->transfer($bina, $kota, [$this->worker($kota, 'Outsourced', ['type' => 'outsource'])], 'completed', 400, [
            'worker_type' => 'outsource', 'completed_at' => today()->subDays(400),
            'contract_starts_at' => today()->addDays($endsInDays)->subYear(), 'contract_ends_at' => today()->addDays($endsInDays),
        ]);
        $later = $dueBack(20);
        $ended = $dueBack(-5);

        $dashboard = Livewire::actingAs($this->staff())->test(Dashboard::class)->assertSee('Receiving the most')->instance();

        $months = $dashboard->monthlyWorkers;
        $this->assertCount(12, $months);
        $this->assertSame(['month' => today()->startOfMonth()->toDateString(), 'workers' => 2, 'normal' => 2, 'outsource' => 0], $months[11]);
        $this->assertSame(['workers' => 1, 'normal' => 0, 'outsource' => 1], array_slice($months[8], 1));
        $this->assertSame(3, array_sum(array_column($months, 'workers')));

        $this->assertSame([['Mega Bina Sdn. Bhd.', 2], ['Kota Bina Sdn. Bhd.', 1]], array_map(fn (array $row) => [$row['label'], $row['count']], $dashboard->topReceivers));
        $this->assertSame(route('local-transfers.index', ['search' => 'Mega Bina Sdn. Bhd.']), $dashboard->topReceivers[0]['url']);
        $this->assertSame([$ended->reference_no, $later->reference_no], $dashboard->dueBackSoonest->pluck('reference_no')->all());
    }

    public function test_each_ending_ticks_a_transfer_as_done_by_whoever_took_the_last_step(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $hou = $this->hou();
        $atHou = fn (string $worker) => $this->transfer($bina, $mega, [$this->worker($bina, $worker)], attributes: ['approval_step' => 'hou_verified']);
        $done = fn (LocalTransfer $transfer) => [$transfer->fresh()->done_by, $transfer->fresh()->done_note, $transfer->fresh()->done_user_id];

        $rejectedByHou = $atHou('Ram Bahadur Rai');
        $rejectedByHou->rejectAtStep($hou, 'No quota left.');
        $this->assertSame(['Lim Siew Peng', 'Rejected by HOU Operation: No quota left.', $hou->id], $done($rejectedByHou));

        $rejectedByCeo = $atHou('Hari Magar');
        $rejectedByCeo->verify($hou);
        $rejectedByCeo->fresh()->approvalRequest->reject($ceo = $this->management(), 'Under review.');
        $this->assertSame(['Datuk Hamid', 'Rejected by the CEO: Under review.', $ceo->id], $done($rejectedByCeo));

        $cancelled = $atHou('Bal Gurung');
        $cancelled->cancel('No longer needed.', 'Aida');
        $this->assertSame(['Aida', 'Cancelled: No longer needed.', null], $done($cancelled));

        // Approved is not the end: the handover is.
        $approved = $this->transfer($bina, $mega, [$this->worker($bina, 'Dil Tamang')], 'approved');
        $this->assertFalse($approved->isDone());
        Livewire::actingAs($this->staff('Faizal'))->test(Show::class, ['transfer' => $approved])
            ->call('startHandover')->call('handOver')->assertHasNoErrors()
            ->assertSee('Done: ticked by Faizal')->assertSee('Remark: 1 worker handed over to Mega Bina Sdn. Bhd.')
            ->assertDontSee('Undo done')->call('startMarkDone')->assertForbidden();
        $this->assertSame([['done', 'Faizal']], $approved->fresh()->doneMarks->map(fn ($mark) => [$mark->action, $mark->by])->all());
    }

    public function test_a_transfer_done_stays_locked_until_a_super_admin_undoes_it_then_staff_mark_it_done_again(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $staff = $this->staff();
        $renewalOnly = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['renewal']]);
        $superAdmin = User::factory()->create(['name' => 'Faizal', 'role' => User::ROLE_SUPER_ADMIN]);
        $transfer = $this->transfer($bina, $mega, [$this->worker($bina, 'Hari Magar')], 'approved');
        $transfer->handOver(today(), 'Aida');

        // Locked: the transfer itself refuses any change.
        $transfer->refresh();
        try {
            $transfer->update(['reason' => 'Changed afterwards.']);
            $this->fail('A transfer marked as done was changed.');
        } catch (LogicException $e) {
            $this->assertSame('Transfer '.$transfer->reference_no.' is marked as done, so it is locked. A Super Admin can undo that.', $e->getMessage());
        }
        $this->assertSame('Project ended.', $transfer->fresh()->reason);
        Livewire::actingAs($staff)->test(Show::class, ['transfer' => $transfer])->call('startUndoDone')->assertForbidden();

        // A Super Admin undoes it with a reason, so it can be put right.
        Livewire::actingAs($superAdmin)->test(Show::class, ['transfer' => $transfer])
            ->call('startUndoDone')->call('undoDone')->assertHasErrors(['undoDoneReason' => 'required'])
            ->set('undoDoneReason', 'Handover date keyed in wrongly.')->call('undoDone')->assertHasNoErrors()
            ->assertSee('Next: mark it as done again')->assertSee('Reason: Handover date keyed in wrongly.')
            ->assertSeeInOrder(['Done undone by Faizal', 'Handover date keyed in wrongly.', 'Marked as done by Aida', '1 worker handed over to Mega Bina Sdn. Bhd.']);
        $transfer->refresh()->update(['completed_at' => today()->subDay()]);
        $this->assertNull($transfer->done_at);

        // Then staff who open Local Transfer mark it as done again; all three stay in its history.
        $this->assertSame([false, true], [$transfer->canMarkDone($renewalOnly), $transfer->canMarkDone($staff)]);
        Livewire::actingAs($staff)->test(Show::class, ['transfer' => $transfer])
            ->call('startMarkDone')->set('doneRemark', 'Handover date put right.')->call('markDone')->assertHasNoErrors()
            ->assertSee('Done: ticked by Aida')->assertSee('Remark: Handover date put right.');
        $this->assertSame([['done', 'Aida', 'Handover date put right.'], ['undone', 'Faizal', 'Handover date keyed in wrongly.'], ['done', 'Aida', '1 worker handed over to Mega Bina Sdn. Bhd.']],
            $transfer->fresh()->doneMarks->map(fn ($mark) => [$mark->action, $mark->by, $mark->note])->all());
    }

    public function test_transfers_that_ended_before_ticking_was_automatic_are_ticked_from_the_step_that_ended_them(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $hou = $this->hou();
        $ceo = $this->management();
        $ended = fn (string $worker, string $status, array $attributes) => $this->transfer($bina, $mega, [$this->worker($bina, $worker)], $status, attributes: $attributes);

        $handedOver = $ended('Ram Bahadur Rai', 'completed', ['completed_at' => today()->subWeek(), 'completed_by' => 'Aida', 'updated_at' => now()->subDays(6)]);
        $cancelled = $ended('Hari Magar', 'cancelled', ['cancelled_at' => now()->subDays(5), 'cancelled_by' => 'Aida', 'cancel_reason' => 'No longer needed.']);
        $rejectedByHou = $ended('Bal Gurung', 'rejected', ['hou_outcome' => 'rejected', 'hou_user_id' => $hou->id, 'hou_by' => $hou->name, 'hou_at' => now()->subDays(4), 'hou_note' => 'No quota left.']);
        $rejectedByCeo = $ended('Dil Tamang', 'rejected', ['hou_outcome' => 'verified']);
        ApprovalRequest::submit($rejectedByCeo, $this->staff())->update(['status' => 'rejected', 'decided_by' => $ceo->id, 'decided_at' => now()->subDays(3), 'decision_note' => 'Under review.']);
        $stillOpen = $ended('Mohan Thapa', 'approved', []);
        $undone = $ended('Arjun Rai', 'completed', ['completed_by' => 'Aida']);
        $undone->doneMarks()->create(['action' => 'undone', 'by' => 'Faizal', 'note' => 'Keyed in wrongly.']);

        $this->assertSame(4, LocalTransfer::closeOffEnded());

        $tick = fn (LocalTransfer $transfer) => [$transfer->fresh()->done_by, $transfer->fresh()->done_user_id, $transfer->fresh()->done_note, $transfer->fresh()->done_at?->toDateString()];
        $this->assertSame(['Aida', null, '1 worker handed over to Mega Bina Sdn. Bhd.', today()->subDays(6)->toDateString()], $tick($handedOver));
        $this->assertSame(['Aida', null, 'Cancelled: No longer needed.', today()->subDays(5)->toDateString()], $tick($cancelled));
        $this->assertSame(['Lim Siew Peng', $hou->id, 'Rejected by HOU Operation: No quota left.', today()->subDays(4)->toDateString()], $tick($rejectedByHou));
        $this->assertSame(['Datuk Hamid', $ceo->id, 'Rejected by the CEO: Under review.', today()->subDays(3)->toDateString()], $tick($rejectedByCeo));
        $this->assertSame([null, null, null, null], $tick($stillOpen));
        $this->assertSame([null, null, null, null], $tick($undone));
        $this->assertSame(today()->subDays(5)->toDateString(), $cancelled->doneMarks()->sole()->created_at->toDateString());
    }

    public function test_each_user_tags_transfers_for_themselves_and_filters_the_list_by_their_tags(): void
    {
        $from = $this->contractor('Mega Bina Sdn. Bhd.');
        $to = $this->contractor('Puncak Jaya Sdn. Bhd.');
        $tagged = $this->transfer($from, $to, [$this->worker($from, 'Aung Min')]);
        $other = $this->transfer($from, $to, [$this->worker($from, 'Kyaw Zin')], 'completed');
        $staff = $this->staff();
        $viewOnly = User::factory()->create(['name' => 'Nurul Nadia', 'role' => User::ROLE_STAFF, 'view_only_modules' => ['local-transfer']]);

        // On the transfer's page, with Local Transfer view only too: tagging changes nothing on the transfer
        Livewire::actingAs($viewOnly)->test(Show::class, ['transfer' => $tagged])
            ->set('tags', ['blue', 'red'])->assertHasNoErrors()->assertSet('tags', ['red', 'blue'])->assertSee('Your tags: Red, Blue');
        $this->assertSame(['red', 'blue'], Tag::colorsOf($viewOnly, 'local_transfer', $tagged->id));
        Livewire::actingAs($viewOnly)->test(Index::class)->assertSet("rowTags.{$tagged->id}", ['red', 'blue'])->assertSet("rowTags.{$other->id}", []);

        // From a row's Tag menu in the list, which filters by the user's own colours: not another user's, nor a renewal's
        Tag::create(['user_id' => $staff->id, 'type' => 'renewal', 'record_id' => $tagged->id, 'color' => 'red']);
        Livewire::actingAs($staff)->test(Index::class)
            ->set("rowTags.{$other->id}", ['red'])->assertHasNoErrors()->assertSee('Your tags: Red')
            ->set('tag', 'red')->assertSee($other->reference_no)->assertDontSee($tagged->reference_no)->assertSee('Tag: Red')
            ->assertSee('Remove Red from this one')->call('clearFilters')->assertSet('tag', '')
            ->set('tag', 'red')->call('removeTag')->assertSet('tag', '');
        $this->assertSame([[], ['red', 'blue']], [Tag::colorsOf($staff, 'local_transfer', $other->id), Tag::colorsOf($viewOnly, 'local_transfer', $tagged->id)]);
    }
}
