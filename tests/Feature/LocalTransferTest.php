<?php

namespace Tests\Feature;

use App\Jobs\ExportList;
use App\Livewire\Labour\WorkerDetails;
use App\Livewire\LocalTransfers\Create;
use App\Livewire\LocalTransfers\Dashboard;
use App\Livewire\LocalTransfers\Index;
use App\Livewire\LocalTransfers\Show;
use App\Livewire\Notifications\Index as Notifications;
use App\Models\ActivityLog;
use App\Models\ApprovalFlow;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\Tag;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerContract;
use App\Notifications\ApprovalRequested;
use App\Notifications\SystemAlert;
use App\Support\Lists\LocalTransferList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use LogicException;
use RuntimeException;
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

    /** A transfer of $workers from $from to $to, submitted $daysAgo days ago, with no approval on record (see approved()). */
    private function transfer(Contractor $from, Contractor $to, array $workers, string $status = 'requested', int $daysAgo = 1, array $attributes = []): LocalTransfer
    {
        static $n = 0;
        $n++;

        $transfer = LocalTransfer::create(array_merge([
            'from_contractor_id' => $from->id, 'to_contractor_id' => $to->id, 'reference_no' => sprintf('LT-2612-%05d', $n),
            'workers_count' => count($workers), 'status' => $status, 'submitted_at' => today()->subDays($daysAgo), 'reason' => 'Project ended.',
        ], $attributes));
        $transfer->workers()->attach(collect($workers)->pluck('id'));

        return $transfer;
    }

    public function test_local_transfer_has_a_dashboard_and_a_list_with_worker_type_tabs_for_staff(): void
    {
        $this->actingAs($this->staff())->get(route('local-transfers.index'))->assertOk()
            ->assertSee('href="'.route('local-transfers.dashboard').'"', false)
            ->assertSeeInOrder(['Local Transfer', 'Dashboard', 'All Local Transfers', 'All Local Transfers', 'Normal', 'Outsource', 'Each transfer is for Normal or Outsource workers, never both.']);
        $this->get(route('local-transfers.dashboard'))->assertOk()->assertSee('Local Transfer Dashboard');
        $this->get(route('local-transfers.create'))->assertOk()->assertSee('New Local Transfer');

        $this->actingAs($this->management());
        $this->get(route('local-transfers.index'))->assertForbidden();
        $this->get(route('local-transfers.dashboard'))->assertForbidden();
        $this->get(route('local-transfers.create'))->assertForbidden();
    }

    public function test_transfer_details_page_shows_the_contractors_workers_approval_documents_and_tracking_log_as_tabs(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.', ['pic_name' => 'Encik Rahman']);
        $staff = $this->staff();
        $transfer = $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai')]);
        $this->approved($transfer, $staff, 'Quota checked.');

        $this->actingAs($staff)->get(route('local-transfers.show', $transfer))->assertOk()
            ->assertSeeInOrder(['Transfer Details', $transfer->reference_no, 'Handover', 'Next: hand over the workers.'])
            ->assertSeeInOrder(['Contractors', 'Workers', 'Approval', 'Documents', 'Tracking Log'])
            ->assertSeeInOrder(['Sending contractor', 'Bina Jaya Sdn. Bhd.', 'Receiving contractor', 'Mega Bina Sdn. Bhd.', 'Encik Rahman', 'Project ended.'])
            ->assertSeeInOrder(['Ram Bahadur Rai', 'Bina Jaya Sdn. Bhd.'])
            ->assertSeeInOrder(['Sent by Aida on', '1. Verified by HOU Operation', 'Approved', 'Lim Siew Peng', '2. Approved by CEO', 'Approved', 'Datuk Hamid', 'Quota checked.'])
            ->assertSeeInOrder(['Datuk Hamid', 'Approved: Quota checked.', 'Lim Siew Peng', 'Verified by HOU Operation.', 'Aida', 'Requested: 1 worker · Project ended.']);

        $this->actingAs($this->management())->get(route('local-transfers.show', $transfer))->assertForbidden();
    }

    public function test_a_transfers_workers_are_searched_sorted_and_exported_even_view_only_and_open_in_a_page_of_their_own(): void
    {
        $from = $this->contractor('Bina Jaya Sdn. Bhd.');
        $transfer = $this->transfer($from, $this->contractor('Mega Bina Sdn. Bhd.'), [
            $this->worker($from, 'Bravo Gurung', ['passport_no' => 'A1000000']),
            $this->worker($from, 'Charlie Rai', ['passport_no' => 'C3000000', 'nationality' => 'Indonesia', 'status' => 'inactive']),
            $this->worker($from, 'Alpha Tamang', ['passport_no' => 'B2000000']),
        ]);
        $viewOnly = User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['local-transfer']]);
        $page = Livewire::actingAs($viewOnly)->test(Show::class, ['transfer' => $transfer])
            ->assertSee('Export')
            ->assertSee(route('local-transfers.workers', $transfer));
        $shown = fn () => $page->instance()->shownWorkers()->pluck('name')->all();

        $this->assertSame(['Alpha Tamang', 'Bravo Gurung', 'Charlie Rai'], $shown());
        $page->call('sortWorkers', 'passport_no');
        $this->assertSame(['Bravo Gurung', 'Alpha Tamang', 'Charlie Rai'], $shown());
        $page->call('sortWorkers', 'passport_no');
        $this->assertSame(['Charlie Rai', 'Alpha Tamang', 'Bravo Gurung'], $shown());
        // Active before inactive, then by name.
        $page->call('sortWorkers', 'status');
        $this->assertSame(['Alpha Tamang', 'Bravo Gurung', 'Charlie Rai'], $shown());
        $page->call('sortWorkers', 'status');
        $this->assertSame(['Charlie Rai', 'Alpha Tamang', 'Bravo Gurung'], $shown());

        $page->set('workerSearch', 'indonesia');
        $this->assertSame(['Charlie Rai'], $shown());
        $page->set('workerSearch', 'B2000');
        $this->assertSame(['Alpha Tamang'], $shown());
        $page->set('workerSearch', 'nobody')->assertSee('No workers match');

        $page->set('workerSearch', 'nepal')->call('sortWorkers', 'name')->call('sortWorkers', 'name')
            ->call('exportWorkers')
            ->assertFileDownloaded('local-transfer-'.$transfer->reference_no.'-workers-'.today()->format('Y-m-d').'.csv');
        ob_start();
        $page->instance()->exportWorkers()->sendContent();
        $lines = array_values(array_filter(explode("\n", ob_get_clean())));
        $this->assertSame("\xEF\xBB\xBFNo.,Worker,\"Passport no.\",Nationality,\"Permit expiry\",Status,\"Now with\"", $lines[0]);
        $this->assertCount(3, $lines);
        $this->assertSame('1,"Bravo Gurung",A1000000,Nepal,'.today()->addYear()->format('Y-m-d').',Active,"Bina Jaya Sdn. Bhd."', $lines[1]);
        $this->assertStringStartsWith('2,"Alpha Tamang",B2000000', $lines[2]);

        $this->actingAs($this->staff())->get(route('local-transfers.workers', $transfer))->assertOk()
            ->assertSee(['Alpha Tamang', 'Bravo Gurung', 'Charlie Rai', 'Export'])
            ->assertDontSee('Open in new tab');
        $this->actingAs($viewOnly)->get(route('local-transfers.workers', $transfer))->assertOk();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT]))->get(route('local-transfers.workers', $transfer))->assertForbidden();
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

    public function test_worker_type_tabs_keep_normal_and_outsource_transfers_apart(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $normal = $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai')]);
        $outsource = $this->transfer($bina, $mega, [$this->worker($bina, 'Hari Magar', ['type' => 'outsource'])], 'completed', attributes: ['worker_type' => 'outsource']);
        $this->transfer($bina, $mega, [$this->worker($bina, 'Bishnu Tamang', ['type' => 'outsource'])], attributes: ['worker_type' => 'outsource']);

        $list = Livewire::actingAs($this->staff())->test(Index::class)
            ->assertSet('workerType', 'all')->assertSee([$normal->reference_no, $outsource->reference_no]);

        $list->set('workerType', 'normal')->assertSee($normal->reference_no)->assertDontSee($outsource->reference_no);
        $list->set('workerType', 'outsource')->assertSee($outsource->reference_no)->assertDontSee($normal->reference_no);
        // The status filter counts only the tab's transfers
        $this->assertEquals(['requested' => 1, 'completed' => 1], $list->instance()->statusCounts);
        $list->set('workerType', 'other')->assertSet('workerType', 'all');

        // Workers and Activity are hidden for now: their links open the transfers
        Livewire::withQueryParams(['tab' => 'workers'])->test(Index::class)->assertSet('tab', 'contractors')->assertSee($normal->reference_no);
    }

    public function test_workers_tab_lists_each_worker_in_a_transfer(): void
    {
        $this->markTestSkipped('The Workers tab is hidden for now.');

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
        $this->markTestSkipped('The Workers tab is hidden for now.');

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
        $this->markTestSkipped('The Activity tab is hidden for now.');

        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $staff = $this->staff();
        $transfer = $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai')]);
        $this->approved($transfer, $staff, 'Quota checked.');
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

    /** Staff named the approver of the Local transfer's HOU Operation step (Configuration > Approval Steps). */
    private function hou(string $name = 'Lim Siew Peng'): User
    {
        return $this->nameApprover('local_transfer', $this->staff($name), 'hou_verified');
    }

    /** $transfer sent for approval by $by, then approved at both steps: HOU Operation's, then the CEO's with $note. */
    private function approved(LocalTransfer $transfer, User $by, ?string $note = null): ApprovalRequest
    {
        $request = ApprovalRequest::send($transfer, $by);
        $this->assertNull($request->approve($this->hou()));
        $this->assertNull($request->approve($this->management(), $note));

        return $request;
    }

    /** $user decides the transfer's request in Notifications. */
    private function decide(User $user, LocalTransfer $transfer, string $decision, string $note = ''): Testable
    {
        return Livewire::actingAs($user)->test(Notifications::class)->call('showRequest', $transfer->fresh()->approvalRequest->id)
            ->set('decisionNote', $note)->call($decision);
    }

    public function test_a_new_transfer_goes_to_hou_operation_then_the_ceo_each_in_their_notifications(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $ram = $this->worker($bina, 'Ram Bahadur Rai', ['type' => 'outsource']);
        $staff = $this->staff();
        $hou = $this->hou();
        $ceo = $this->management();

        // Started from the worker (global search): the sending contractor, the worker type and the worker are filled in.
        Livewire::actingAs($staff)->withQueryParams(['worker' => $ram->id])->test(Create::class)
            ->assertSet('fromId', (string) $bina->id)->assertSet('workerType', 'outsource')->assertSet('workerIds', [(string) $ram->id])
            ->set('toId', (string) $mega->id)->set('reason', 'Workers needed at the new site.')
            ->call('submit')->assertHasNoErrors()->assertRedirect(route('local-transfers.index'));
        $transfer = LocalTransfer::sole();
        $this->assertSame("Local transfer {$transfer->reference_no} sent for approval: Verified by HOU Operation (Lim Siew Peng).", session('toast'));

        // First HOU Operation's approver is told; the CEO not yet. Aida sees where it waits.
        $request = ApprovalRequest::sole();
        $this->assertSame(['LT-'.now()->format('ym').'-00001', 'requested', 'outsource', 1, [$ram->id]],
            [$transfer->reference_no, $transfer->status, $transfer->worker_type, $transfer->workers_count, $transfer->workers->pluck('id')->all()]);
        $this->assertSame(['Pending HOU Operation', $staff->id, 'Aida'], [$transfer->stageLabel(), $transfer->requested_by_id, $transfer->requested_by_name]);
        $this->assertSame([ApprovalRequested::class, '1 outsource worker from Bina Jaya Sdn. Bhd. to Mega Bina Sdn. Bhd. Requested by Aida. Your step: Verified by HOU Operation.'],
            [$hou->notifications()->sole()->type, $hou->notifications()->sole()->data['text']]);
        $this->assertSame([0, false], [$ceo->notifications()->count(), $request->isVisibleTo($ceo)]);
        $this->assertSame([['Pending HOU Operation', 'amber'], ['Pending', 'amber']], [$request->statusFor($staff), $request->statusFor($hou)]);

        // The transfer's page says who it waits for; only its approver has the button to the request.
        Livewire::actingAs($staff)->test(Show::class, ['transfer' => $transfer])
            ->assertSee('Pending: Verified by HOU Operation (Lim Siew Peng)')->assertDontSee('Open the request');
        Livewire::actingAs($hou)->test(Show::class, ['transfer' => $transfer])
            ->assertSee('Your step: Verified by HOU Operation')->assertSee('Open the request');
        Livewire::actingAs($staff)->test(Notifications::class)->call('showRequest', $request->id)->call('approve')->assertForbidden();
        $this->decide($hou, $transfer, 'approve', 'Quota checked.')->assertHasNoErrors();

        // Then the CEO's, still asked for by Aida, who isn't told yet.
        $transfer->refresh();
        $this->assertSame(['requested', 'Pending CEO', 1], [$transfer->status, $transfer->stageLabel(), ApprovalRequest::count()]);
        $this->assertSame([['Pending CEO', 'amber'], ['Verified by you', 'sky']], [$transfer->approvalRequest->statusFor($staff), $transfer->approvalRequest->statusFor($hou)]);
        $this->assertSame([0, 1, 0], [$hou->unreadNotifications()->count(), $ceo->unreadNotifications()->count(), $staff->notifications()->count()]);
        Livewire::actingAs($staff)->withQueryParams(['tab' => 'approval'])->test(Show::class, ['transfer' => $transfer])->assertSet('tab', 'approval')
            ->assertSeeInOrder(['Sent by Aida on', '1. Verified by HOU Operation', 'Approved', 'Lim Siew Peng', 'Quota checked.', '2. Approved by CEO', 'Waiting', 'Datuk Hamid']);

        $this->decide($ceo, $transfer, 'approve')->assertHasNoErrors();
        $this->assertSame('approved', $transfer->fresh()->status);
        $this->assertSame(['Approved by Datuk Hamid. Next: generate the contract, then hand over the workers.'], $staff->notifications()->pluck('data')->pluck('text')->all());

        // A link to the old Activity tab opens the tracking log, which has the steps now
        Livewire::actingAs($staff)->withQueryParams(['tab' => 'activity'])->test(Show::class, ['transfer' => $transfer->fresh()])->assertSet('tab', 'log')
            ->assertSeeInOrder(['Datuk Hamid', 'Approved.', 'Lim Siew Peng', 'Verified by HOU Operation: Quota checked.', 'Aida', 'Requested: 1 worker · Workers needed at the new site.']);
    }

    public function test_a_transfer_goes_through_the_steps_set_in_configuration(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $this->hou();
        $chong = $this->staff('Chong Mei Ling');
        $flow = ApprovalFlow::ofType('local_transfer');
        $sent = $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai')]);
        ApprovalRequest::send($sent, $this->staff());

        // The CEO's step taken out and Finance's put after HOU Operation's: the next one sent has those, this one keeps its own
        $flow->steps()->where('legacy_key', 'ceo_approved')->sole()->update(['retired_at' => now()]);
        $flow->steps()->create(['name' => 'Checked by Finance', 'sort' => 3, 'approver_id' => $chong->id]);
        $next = $this->transfer($bina, $mega, [$this->worker($bina, 'Hari Magar')]);
        $request = ApprovalRequest::send($next, $this->staff());

        $this->assertSame(['Verified by HOU Operation', 'Approved by CEO'], $sent->approvalRequest->steps->pluck('name')->all());
        $this->assertSame(['Verified by HOU Operation', 'Checked by Finance'], $request->steps->pluck('name')->all());
        $request->approve(User::firstWhere('name', 'Lim Siew Peng'));
        $this->assertSame('Pending Finance', $next->fresh()->stageLabel());
        $request->approve($chong);
        $this->assertSame('approved', $next->fresh()->status);
    }

    public function test_hou_operation_or_the_ceo_may_reject_a_transfer_which_ends_it(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $staff = $this->staff();
        $hou = $this->hou();
        $ceo = $this->management();
        $standings = fn (LocalTransfer $transfer) => ($request = $transfer->fresh()->approvalRequest)->steps->map(fn (ApprovalRequestStep $step) => $request->standingOf($step)[0])->all();

        // HOU Operation reject it with the reason: it ends, and whoever asked is told. It never reaches the CEO.
        $first = $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai')]);
        $request = ApprovalRequest::send($first, $staff);
        $this->decide($hou, $first, 'reject')->assertHasErrors('decisionNote');
        $this->decide($hou, $first, 'reject', 'No quota left.')->assertHasNoErrors();
        $this->assertSame(['rejected', 'rejected', $hou->id], [$first->fresh()->status, $request->fresh()->status, $request->fresh()->decided_by]);
        $this->assertSame(["Local transfer {$first->reference_no} rejected", 'Rejected by Lim Siew Peng: No quota left.', 'red'],
            [$staff->notifications()->sole()->data['title'], $staff->notifications()->sole()->data['text'], $staff->notifications()->sole()->data['color']]);
        $this->assertSame(['Rejected', 'Not reached'], $standings($first));
        $this->assertSame([0, true, true, false], [$ceo->notifications()->count(), $request->fresh()->isVisibleTo($staff), $request->fresh()->isVisibleTo($hou), $request->fresh()->isVisibleTo($ceo)]);
        Livewire::actingAs($staff)->test(Show::class, ['transfer' => $first->fresh()])
            ->assertSee('Rejected by Lim Siew Peng on')->assertSee('Reason: No quota left.')->assertDontSee('wire:click="startCancel"', false);

        // Verified, then the CEO rejects it.
        $second = $this->transfer($bina, $mega, [$this->worker($bina, 'Hari Magar')]);
        ApprovalRequest::send($second, $staff)->approve($hou);
        $this->decide($ceo, $second, 'reject', 'The receiving contractor is under review.')->assertHasNoErrors();
        $this->assertSame(['rejected', ['Approved', 'Rejected']], [$second->fresh()->status, $standings($second)]);
    }

    public function test_a_transfer_returned_for_correction_is_a_draft_until_it_is_edited_and_sent_again_for_a_new_round(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $cahaya = $this->contractor('Cahaya Timur Bhd.');
        [$ram, $hari, $dil] = [$this->worker($bina, 'Ram Bahadur Rai'), $this->worker($bina, 'Hari Magar'), $this->worker($bina, 'Dil Tamang')];
        $staff = $this->staff();
        $hou = $this->hou();
        $ceo = $this->management();
        $transfer = $this->transfer($bina, $mega, [$ram, $hari]);
        ApprovalRequest::send($transfer, $staff)->approve($hou, 'Quota checked.');

        // The CEO returns it, with a reason: a draft, and Aida is told what to do
        $this->decide($ceo, $transfer, 'returnForCorrection')->assertHasErrors('decisionNote');
        $this->decide($ceo, $transfer, 'returnForCorrection', 'Wrong receiving contractor.')->assertHasNoErrors();
        $transfer->refresh();
        $this->assertSame(['draft', 'Draft', 'returned'], [$transfer->status, $transfer->stageLabel(), $transfer->approvalRequest->status]);
        $this->assertSame('Returned by Datuk Hamid: Wrong receiving contractor. It is a draft again: edit it and send it for approval again.', $staff->notifications()->sole()->data['text']);
        // Not done, and its workers are still held
        $this->assertSame([false, true], [$transfer->isDone(), $transfer->isOpen()]);
        $this->assertEqualsCanonicalizing([$ram->id, $hari->id], LocalTransfer::workerIdsInOpenTransfers());
        Livewire::actingAs($staff)->test(Show::class, ['transfer' => $transfer])
            ->assertSee('Returned for correction by Datuk Hamid on')->assertSee('Reason: Wrong receiving contractor. It is a draft until it is sent for approval again.')
            ->assertSee(route('local-transfers.edit', $transfer), false)->assertDontSee('wire:click="startTakeBack"', false);

        // Meanwhile Hari's permit expired: they can only go back to CLAB, so are left out, by name
        $hari->update(['permit_expires_at' => today()->subDay()]);
        $form = Livewire::actingAs($staff)->test(Create::class, ['transfer' => $transfer])
            ->assertSee('Edit Local Transfer '.$transfer->reference_no)->assertSet('toId', (string) $mega->id)->assertSet('reason', 'Project ended.')
            ->assertSet('workerIds', [(string) $ram->id])->assertSee('Left out: Hari Magar (permit expired: return to CLAB only).');

        // Checked as a new one is, then sent again: the same reference, from the first step
        $form->set('workerIds', [])->call('submit')->assertHasErrors('workerIds');
        $form->set('toId', (string) $cahaya->id)->set('workerIds', [(string) $ram->id, (string) $dil->id])->set('reason', 'Project ended early.')
            ->call('submit')->assertHasNoErrors()->assertRedirect(route('local-transfers.show', $transfer));
        $this->assertSame("Local transfer {$transfer->reference_no} sent for approval again: Verified by HOU Operation (Lim Siew Peng).", session('toast'));
        $transfer->refresh();
        $this->assertSame(['requested', 'Pending HOU Operation', $cahaya->id, 'Project ended early.', 2], [$transfer->status, $transfer->stageLabel(), $transfer->to_contractor_id, $transfer->reason, $transfer->workers_count]);
        $this->assertEqualsCanonicalizing([$ram->id, $dil->id], $transfer->workers->pluck('id')->all());
        $this->assertSame([['returned', 1, ['approved', 'returned']], ['pending', 2, [null, null]]],
            $transfer->approvalRequests->map(fn (ApprovalRequest $request) => [$request->status, $request->round, $request->steps->pluck('outcome')->all()])->all());

        // Whoever decides it now is told it was sent before, and why it came back
        Livewire::actingAs($hou)->test(Notifications::class)->call('showRequest', $transfer->approvalRequest->id)
            ->assertSee('Sent again (round 2)')->assertSee('Wrong receiving contractor.');
        $this->decide($hou, $transfer, 'approve');
        $this->decide($ceo, $transfer, 'approve');
        $this->assertSame('approved', $transfer->fresh()->status);

        // Both rounds stay on the Approval tab, the last one first, and in the tracking log
        Livewire::actingAs($staff)->withQueryParams(['tab' => 'approval'])->test(Show::class, ['transfer' => $transfer->fresh()])
            ->assertSeeInOrder(['Approval, round 2', '2. Approved by CEO', 'Approved', 'Approval, round 1', '1. Verified by HOU Operation', 'Quota checked.', '2. Approved by CEO', 'Returned', 'Wrong receiving contractor.']);
        $this->assertSame([['requested', 'Aida'], ['verified', 'Lim Siew Peng'], ['returned', 'Datuk Hamid'], ['sent_again', 'Aida'], ['verified', 'Lim Siew Peng'], ['approved', 'Datuk Hamid']],
            array_map(fn (array $event) => [$event['type'], $event['by']], $transfer->fresh()->activity()));
        $this->assertEqualsCanonicalizing(['requested', 'verified', 'returned', 'sent_again', 'verified', 'approved'], LocalTransfer::eventRows()->pluck('type')->all());
    }

    public function test_only_a_draft_is_edited_and_only_by_those_who_may_change_local_transfer(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $transfer = $this->transfer($bina, $this->contractor('Mega Bina Sdn. Bhd.'), [$this->worker($bina, 'Ram Bahadur Rai')], 'draft')->fresh();
        $viewOnly = User::factory()->create(['view_only_modules' => ['local-transfer']]);

        // Anyone who may change Local Transfer sends it: they are who asked that round, the first requester stays
        $this->actingAs($viewOnly)->get(route('local-transfers.edit', $transfer))->assertForbidden();
        Livewire::actingAs($viewOnly)->test(Show::class, ['transfer' => $transfer])->assertDontSee(route('local-transfers.edit', $transfer), false);
        $faizal = $this->staff('Faizal');
        $this->actingAs($faizal)->get(route('local-transfers.edit', $transfer))->assertOk()->assertSee('Send for approval (1)');
        $page = Livewire::actingAs($faizal)->test(Create::class, ['transfer' => $transfer]);
        $stale = Livewire::actingAs($faizal)->test(Create::class, ['transfer' => $transfer]);
        $page->call('submit')->assertHasNoErrors();
        $this->assertSame(['requested', 'Faizal'], [$transfer->fresh()->status, $transfer->fresh()->approvalRequest->requested_by_name]);

        // Sent already: not from another page left open, nor a new one
        $stale->call('submit')->assertForbidden();
        $this->assertSame(1, ApprovalRequest::count());
        $this->get(route('local-transfers.edit', $transfer))->assertForbidden();
    }

    public function test_whoever_sent_a_transfer_takes_it_back_to_a_draft_while_it_waits(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        [$staff, $other, $hou, $ceo] = [$this->staff(), $this->staff('Faizal'), $this->hou(), $this->management()];
        $admin = User::factory()->create(['name' => 'Redzuan', 'role' => User::ROLE_SUPER_ADMIN]);
        $transfer = $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai')]);
        ApprovalRequest::send($transfer, $staff)->approve($hou);

        // Not anyone else, its approver either
        foreach ([$other, $hou] as $user) {
            Livewire::actingAs($user)->test(Show::class, ['transfer' => $transfer->fresh()])->assertDontSee('wire:click="startTakeBack"', false)->call('takeBack')->assertForbidden();
        }

        Livewire::actingAs($staff)->test(Show::class, ['transfer' => $transfer->fresh()])->call('startTakeBack')
            ->assertSee('It then starts again from the first step, so Verified by HOU Operation is done again.')
            ->call('takeBack')->assertHasNoErrors()->assertSee('Taken back by Aida on');
        $this->assertSame(['draft', 'taken_back', 0], [$transfer->fresh()->status, $transfer->fresh()->approvalRequest->status, $staff->notifications()->count()]);
        // It no longer waits for the CEO, who can't decide it any more
        $this->assertSame([0, 0], [$ceo->unreadNotifications()->count(), ApprovalRequest::waitingForDecisionBy($ceo)->count()]);
        $this->assertSame('taken_back', collect($transfer->fresh()->activity())->last()['type']);
        $this->assertSame(['Approved', 'Taken back'], $transfer->fresh()->approvalRequest->steps->map(fn (ApprovalRequestStep $step) => $transfer->fresh()->approvalRequest->standingOf($step)[0])->all());

        // Sent again, then taken back by a Super Admin: Aida is told
        $transfer->fresh()->sendAgain($staff, [], $transfer->workers->pluck('id')->all());
        $this->assertNull($transfer->fresh()->approvalRequest->takeBack($admin));
        $this->assertSame(['draft', 'Taken back by Redzuan. It is a draft again: edit it and send it for approval again.'],
            [$transfer->fresh()->status, $staff->notifications()->sole()->data['text']]);

        // Decided meanwhile: it is too late
        $transfer->fresh()->sendAgain($staff, [], $transfer->workers->pluck('id')->all());
        $request = $transfer->fresh()->approvalRequest;
        ApprovalRequest::find($request->id)->reject($hou, 'No quota left.');
        $this->assertStringStartsWith('Already decided by Lim Siew Peng on', (string) $request->takeBack($staff));
        $this->assertSame('rejected', $transfer->fresh()->status);
    }

    public function test_a_transfer_is_checked_again_at_every_step(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        [$ram, $hari] = [$this->worker($bina, 'Ram Bahadur Rai'), $this->worker($bina, 'Hari Magar')];
        [$staff, $hou, $ceo] = [$this->staff(), $this->hou(), $this->management()];
        $transfer = $this->transfer($bina, $mega, [$ram, $hari]);
        $request = ApprovalRequest::send($transfer, $staff);
        $refused = fn (User $by, string $why) => $this->assertSame("Can't approve: {$why}", $request->approve($by));

        $mega->update(['status' => 'suspended']);
        $refused($hou, 'Mega Bina Sdn. Bhd. is suspended. Only an active contractor can take workers.');
        $mega->update(['status' => 'active']);
        $this->assertNull($request->approve($hou));

        $ram->update(['status' => 'inactive']);
        $refused($ceo, 'Ram Bahadur Rai is no longer active.');
        $ram->update(['status' => 'active', 'permit_expires_at' => today()->subDay()]);
        $refused($ceo, "Ram Bahadur Rai can't be transferred now: permit expired: return to CLAB only.");
        $ram->update(['permit_expires_at' => today()->addYear()]);
        $hari->update(['contractor_id' => $mega->id]);
        $refused($ceo, 'Hari Magar is no longer with the sending contractor.');

        // Nothing was decided, and it can still be returned, to take Hari out
        $this->assertSame(['requested', 'Pending CEO'], [$transfer->fresh()->status, $transfer->fresh()->stageLabel()]);
        $this->assertNull($request->returnForCorrection($ceo, 'Hari has moved already.'));
        Livewire::actingAs($staff)->test(Create::class, ['transfer' => $transfer->fresh()])
            ->assertSet('workerIds', [(string) $ram->id])->assertSee('Left out: Hari Magar (no longer with the sending contractor).')
            ->call('submit')->assertHasNoErrors();
        $this->assertNull($transfer->fresh()->approvalRequest->approve($hou));
        $this->assertNull($transfer->fresh()->approvalRequest->approve($ceo));
        $this->assertSame(['approved', 1], [$transfer->fresh()->status, $transfer->fresh()->workers_count]);
    }

    public function test_the_switch_over_gives_every_earlier_transfer_its_round(): void
    {
        $this->withOldApprovalColumns();
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $staff = $this->staff();
        $hou = User::factory()->create(['name' => 'Lim Siew Peng', 'position' => 'hou_operation']);
        $ceo = $this->management();
        ApprovalFlow::ofType('local_transfer')->steps()->update(['approver_id' => null]);

        // As they were before: HOU Operation's step on the transfer (hou_*), the CEO's on its request
        $at = fn (int $daysAgo) => now()->startOfDay()->subDays($daysAgo)->toDateTimeString();
        $verified = ['hou_outcome' => 'verified', 'hou_user_id' => $hou->id, 'hou_by' => 'Lim Siew Peng', 'hou_at' => $at(3), 'hou_note' => 'Quota checked.'];
        $byCeo = ['decided_by' => $ceo->id, 'decided_by_name' => 'Datuk Hamid', 'decided_at' => $at(1), 'decision_note' => 'Noted.'];
        $before = [
            'at HOU Operation' => ['requested', ['approval_step' => 'hou_verified'], ['status' => 'in_progress']],
            'at the CEO' => ['requested', ['approval_step' => 'ceo_approved'] + $verified, ['status' => 'pending', 'reached_ceo_at' => $at(3)]],
            'approved' => ['approved', $verified, ['status' => 'approved', 'reached_ceo_at' => $at(3)] + $byCeo],
            'rejected by the CEO' => ['rejected', $verified, ['status' => 'rejected', 'reached_ceo_at' => $at(3)] + $byCeo],
            'rejected by HOU Operation' => ['rejected', ['hou_outcome' => 'rejected', 'hou_note' => 'No quota left.'] + $verified, null],
            'cancelled at HOU Operation' => ['cancelled', [], ['status' => 'withdrawn', 'decided_at' => $at(2)]],
            'from before HOU Operation had a step' => ['approved', [], ['status' => 'approved', 'reached_ceo_at' => $at(4)] + $byCeo],
            'of an unknown requester' => ['requested', ['approval_step' => 'hou_verified', 'requested_by_id' => null, 'requested_by_name' => null], null],
            'with no approval on record' => ['completed', ['requested_by_id' => null, 'requested_by_name' => null], null],
        ];
        $transfers = collect($before)->map(function (array $was, string $which) use ($bina, $mega, $staff, $at): LocalTransfer {
            [$status, $attributes, $request] = $was;
            $transfer = $this->transfer($bina, $mega, [$this->worker($bina, "Worker {$which}")], $status, 4,
                $attributes + ['requested_by_id' => $staff->id, 'requested_by_name' => 'Aida', 'created_at' => $at(4)]);
            $request && DB::table('approval_requests')->insert($request + [
                'subject_type' => 'local_transfer', 'subject_id' => $transfer->id, 'requested_by' => $staff->id, 'requested_by_name' => 'Aida', 'requested_at' => $at(4),
            ]);

            return $transfer;
        });
        $migration = include database_path('migrations/2026_12_24_122033_switch_local_transfers_to_approval_rounds.php');

        $migration->up();
        $migration->up(); // again: nothing more

        $rounds = $transfers->map(fn (LocalTransfer $transfer) => ($request = $transfer->fresh()->approvalRequest)
            ? [$request->status, $request->steps->map(fn (ApprovalRequestStep $step) => $step->holder().': '.$request->standingOf($step)[0])->implode(', ')] : $transfer->fresh()->status);
        $this->assertSame([
            'at HOU Operation' => ['pending', 'HOU Operation: Waiting, CEO: Not reached'],
            'at the CEO' => ['pending', 'HOU Operation: Approved, CEO: Waiting'],
            'approved' => ['approved', 'HOU Operation: Approved, CEO: Approved'],
            'rejected by the CEO' => ['rejected', 'HOU Operation: Approved, CEO: Rejected'],
            'rejected by HOU Operation' => ['rejected', 'HOU Operation: Rejected, CEO: Not reached'],
            'cancelled at HOU Operation' => ['withdrawn', 'HOU Operation: Withdrawn, CEO: Not reached'],
            'from before HOU Operation had a step' => ['approved', 'CEO: Approved'],
            'of an unknown requester' => 'draft',
            'with no approval on record' => 'completed',
        ], $rounds->all());
        $this->assertSame([['requested', 'Aida', '1 worker · Project ended.'], ['verified', 'Lim Siew Peng', 'Quota checked.'], ['approved', 'Datuk Hamid', 'Noted.']],
            array_map(fn (array $event) => [$event['type'], $event['by'], $event['text']], $transfers['approved']->fresh()->activity()));

        // Its two steps are now approved by whoever did them, and what waits carries on from there
        $this->assertSame([$hou->id, $ceo->id], ApprovalFlow::ofType('local_transfer')->steps->pluck('approver_id')->all());
        $this->assertSame(1, $hou->unreadNotifications()->where('type', ApprovalRequested::class)->count());
        $this->assertNull($transfers['at HOU Operation']->fresh()->approvalRequest->approve($hou));
        $this->assertNull($transfers['at the CEO']->fresh()->approvalRequest->approve($ceo));
        $this->assertSame(['Pending CEO', 'approved'], [$transfers['at HOU Operation']->fresh()->stageLabel(), $transfers['at the CEO']->fresh()->status]);
    }

    public function test_handover_moves_the_workers_and_their_employment(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.', ['workers' => 2]);
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        [$ram, $hari] = [$this->worker($bina, 'Ram Bahadur Rai'), $this->worker($bina, 'Hari Magar')];
        $transfer = $this->transfer($bina, $mega, [$ram], daysAgo: 3);
        $this->approved($transfer, $this->staff());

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

    public function test_cancelling_a_transfer_withdraws_its_request(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $staff = $this->staff();
        [$hou, $ceo] = [$this->hou(), $this->management()];
        $transfer = $this->transfer($bina, $mega, [$ram = $this->worker($bina, 'Ram Bahadur Rai')]);
        $request = ApprovalRequest::send($transfer, $staff);
        $request->approve($hou);
        $openElsewhere = Livewire::actingAs($staff)->test(Show::class, ['transfer' => $transfer->fresh()]);

        $page = Livewire::actingAs($staff)->test(Show::class, ['transfer' => $transfer])->call('startCancel');
        $page->call('cancel')->assertHasErrors(['cancelReason' => 'required']);
        $page->set('cancelReason', 'No longer needed.')->call('cancel')->assertHasNoErrors();

        $this->assertSame(['cancelled', 'Aida', 'No longer needed.'], [$transfer->fresh()->status, $transfer->fresh()->cancelled_by, $transfer->fresh()->cancel_reason]);
        $this->assertSame('withdrawn', $request->fresh()->status);
        $this->assertSame([0, ['Withdrawn', 'zinc']], [$ceo->unreadNotifications()->count(), $request->fresh()->statusFor($staff)]);
        $this->assertSame(['Approved', 'Withdrawn'], $request->fresh()->steps->map(fn (ApprovalRequestStep $step) => $request->fresh()->standingOf($step)[0])->all());

        // The CEO deciding it from a page left open is told, and nothing changes; nor is it cancelled twice
        $this->assertStringStartsWith('It was withdrawn on', (string) $request->fresh()->approve($ceo));
        $this->assertFalse($openElsewhere->instance()->transfer->cancel('Again.', 'Faizal'));
        $this->assertSame(['cancelled', 'Aida'], [$transfer->fresh()->status, $transfer->fresh()->cancelled_by]);

        // A draft is cancelled too, which lets its workers go
        $draft = $this->transfer($bina, $mega, [$ram]);
        ApprovalRequest::send($draft, $staff)->returnForCorrection($hou, 'Not now.');
        $this->assertSame([$ram->id], LocalTransfer::workerIdsInOpenTransfers());
        Livewire::actingAs($staff)->test(Show::class, ['transfer' => $draft->fresh()])->call('startCancel')->set('cancelReason', 'Not needed.')->call('cancel')->assertHasNoErrors();
        $this->assertSame(['cancelled', 'returned', []], [$draft->fresh()->status, $draft->fresh()->approvalRequest->status, LocalTransfer::workerIdsInOpenTransfers()]);
    }

    public function test_a_request_opens_its_transfer(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $staff = $this->staff();
        $transfer = $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai')]);
        $request = ApprovalRequest::send($transfer, $staff);

        $this->assertSame(route('local-transfers.show', $transfer), $request->recordUrl());
        $this->actingAs($staff)->get($request->recordUrl())->assertOk()->assertSee([$transfer->reference_no, 'Ram Bahadur Rai', 'Project ended.']);
    }

    public function test_an_outsource_transfer_gets_its_contract_before_the_handover(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.', ['workers' => 1]);
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $ram = $this->worker($bina, 'Ram Bahadur Rai', ['type' => 'outsource']);
        $transfer = $this->transfer($bina, $mega, [$ram], daysAgo: 3, attributes: ['worker_type' => 'outsource']);
        $request = $this->approved($transfer, $this->staff());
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
        $this->assertSame([today()->addDays(10)->toDateString(), today()->addDays(10)->addYear()->subDay()->toDateString(), 'Faizal'],
            [$transfer->contract_starts_at->toDateString(), $transfer->contract_ends_at->toDateString(), $transfer->contract_generated_by]);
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
            'contractor_id' => $contractor->id, 'worker_id' => $worker->id, 'period_months' => 12,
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
        $transfer->approvalRequest->approve($this->hou());
        $transfer->approvalRequest->approve($this->management());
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
        $this->approved($transfer, $this->staff());

        // Usually 12 months; at most 12
        $page = Livewire::actingAs($this->staff('Faizal'))->test(Show::class, ['transfer' => $transfer->fresh()])
            ->call('startContract')->assertSet('contractMonths', '12');
        $page->set('contractMonths', '13')->call('generateContract')->assertHasErrors(['contractMonths' => 'max']);
        $page->set('contractMonths', '6')->call('generateContract')->assertHasNoErrors();
        $end = today()->addMonths(6)->subDay()->toDateString();
        $this->assertSame([6, $end], [$transfer->fresh()->contract_months, $transfer->fresh()->contract_ends_at->toDateString()]);
        $this->get(route('local-transfers.contract', $transfer))->assertSee('for a period of 6 months')->assertSee('Approved by Datuk Hamid on');

        // The handover ends the contract the worker was on and starts this one
        $page->call('startHandover')->call('handOver')->assertHasNoErrors();
        $this->assertSame([today()->toDateString(), "Transferred to Mega Bina Sdn. Bhd. by {$transfer->reference_no}."], [$before->fresh()->ended_at->toDateString(), $before->fresh()->end_reason]);
        $now = $ram->contracts()->first();
        $this->assertSame([$mega->id, $transfer->id, 6, today()->toDateString(), $end, null, 'Faizal'],
            [$now->contractor_id, $now->local_transfer_id, $now->period_months, $now->starts_at->toDateString(), $now->ends_at->toDateString(), $now->ended_at, $now->created_by]);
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
            ->assertSee(['Contract for '.$transfer->reference_no, 'Mega Bina Sdn. Bhd.', 'Ram Bahadur Rai', today()->addYear()->subDay()->format('d F Y')])
            ->assertDontSee('Contract no.');
        $this->assertSame([[$transfer->id, 'Contract (to print)']], ActivityLog::where('action', 'viewed')->get()->map(fn (ActivityLog $entry) => [$entry->subject_id, $entry->description])->all());
        $this->actingAs($this->management())->get(route('local-transfers.contract', $transfer))->assertForbidden();
    }

    public function test_the_handover_letter_prints_once_approved_and_the_other_letters_once_handed_over(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $letters = fn (LocalTransfer $transfer): array => array_map(fn (string $letter) => $this->get(route('local-transfers.letter', [$transfer, $letter]))->status(), array_keys(LocalTransfer::LETTERS));
        $transfer = fn (string $status, ?Contractor $to = null) => $this->transfer($bina, $to ?? $mega, [$this->worker($bina, 'Ram Bahadur Rai')], $status, attributes: $status === 'completed' ? ['completed_at' => today()] : []);
        $staff = $this->staff();
        $this->actingAs($staff);

        $this->assertSame([404, 404, 404], $letters($transfer('requested')));
        $this->assertSame([200, 404, 404], $letters($approved = $transfer('approved')));
        $this->assertSame([200, 200, 200], $letters($completed = $transfer('completed')));
        $this->assertSame([404, 404, 404], $letters($transfer('rejected')));
        // CLAB doesn't write to itself
        $this->assertSame([404, 404, 404], $letters($transfer('completed', Contractor::clab())));
        $this->get(route('local-transfers.letter', [$completed, 'other']))->assertNotFound();

        // The Print menu has the ones that are ready, and opening one is logged
        $this->get(route('local-transfers.show', $approved))->assertSee('Handover Letter')->assertDontSee('Confirmation Letter')->assertDontSee('Reminder Notice');
        $this->get(route('local-transfers.show', $completed))->assertSeeInOrder(['Handover Letter', 'Confirmation Letter', 'Reminder Notice']);
        $this->assertSame(['Letter: Handover Letter (to print)', 'Letter: Confirmation Letter (to print)', 'Letter: Reminder Notice (to print)'],
            ActivityLog::where('action', 'viewed')->where('subject_id', $completed->id)->orderBy('id')->pluck('description')->all());

        // Only for users who open Local Transfer
        $this->actingAs($this->management());
        $this->assertSame([403, 403, 403], $letters($completed));
    }

    public function test_the_letters_say_who_moved_from_when_and_who_signs_as_legacys_do(): void
    {
        $this->travelTo('2026-12-22');
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.', ['clab_id' => 'CLAB900001']);
        $mega = $this->contractor('Mega Bina Sdn. Bhd.', ['clab_id' => 'CLAB900002', 'ssm_no' => '1234567-W', 'pic_name' => 'Encik Rahman', 'phone' => '+60161673822']);
        $ram = $this->worker($bina, 'Ram Bahadur Rai', ['passport_no' => 'N1234567', 'permit_expires_at' => '2027-09-22', 'substatus' => 'Rekalibrasi']);
        $transfer = $this->transfer($bina, $mega, [$ram], 'completed', attributes: ['completed_at' => '2026-12-18']);
        $this->management();
        $manager = $this->hou();
        $manager->update(['name' => 'Puan Salmah', 'rank' => 'general_manager']);
        User::factory()->create(['name' => 'Encik Kamal', 'rank' => 'general_manager']);
        $letter = fn (string $letter, ?LocalTransfer $of = null) => $this->get(route('local-transfers.letter', [$of ?? $transfer, $letter]))->assertOk();
        $this->actingAs($this->staff());

        // The Handover Letter and Reminder Notice go by the sending contractor's number, the Confirmation Letter by the receiving one's
        $letter('handover')->assertSeeInOrder(['CLAB/LTV/26/900001', '22 December 2026', 'MEGA BINA SDN. BHD. (1234567-W)', '+60161673822', 'Attn: ENCIK RAHMAN',
            'HANDOVER OF ORIGINAL PASSPORTS', 'RAM BAHADUR RAI', 'N1234567', 'Acknowledgement of Receipt', 'CLAB900001/LT/Aida']);
        $letter('pengesahan')->assertSeeInOrder(['CLAB/LTV/26/900002', 'CONFIRMATION OF CHANGE OF EMPLOYER', 'BINA JAYA SDN. BHD.', 'MEGA BINA SDN. BHD.', 'Effective Date', '18-12-2026',
            'RAM BAHADUR RAI', 'N1234567', '22-09-2027', 'NEPAL', 'REKALIBRASI', 'DATUK HAMID', 'Chief Executive Officer', '/Aida']);
        $letter('reminder')->assertSeeInOrder(['CLAB\\LT\\26\\CLAB900001', 'CONFIRMATION AND REMINDER NOTICE: FOREIGN CONSTRUCTION WORKERS', 'on 18-12-2026', 'RAM BAHADUR RAI',
            '22-09-2027', 'RM50,000', 'Puan Salmah', 'General Manager, Operations Sector', 'CLAB900001/LT/Aida'])->assertDontSee('Encik Kamal');

        // Workers CLAB was holding: its full name, and not its own number, all zeros
        $fromClab = $this->transfer(Contractor::clab(), $mega, [$ram], 'completed', attributes: ['completed_at' => '2026-12-18']);
        $letter('handover', $fromClab)->assertSee('CLAB/LTV/26/900002');
        $letter('pengesahan', $fromClab)->assertSeeInOrder(['Original Company', 'CONSTRUCTION LABOUR EXCHANGE CENTRE BERHAD', 'New Company']);
    }

    public function test_outsourced_workers_due_back_to_clab_are_flagged_and_alerted(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $placed = fn (string $name, int $endsInDays, array $worker = []) => $this->transfer($bina, $mega, [$this->worker($mega, $name, ['type' => 'outsource'] + $worker)], 'completed', 400, [
            'worker_type' => 'outsource', 'completed_at' => today()->addDays($endsInDays)->subYear(), 'contract_generated_at' => today()->addDays($endsInDays)->subYear(),
            'contract_starts_at' => today()->addDays($endsInDays)->subYear(), 'contract_ends_at' => today()->addDays($endsInDays),
        ]);
        $soon = $placed('Ram Bahadur Rai', 20);
        $overdue = $placed('Hari Magar', -5);
        $returned = $placed('Bishnu Tamang', -5, ['status' => 'inactive']);
        $later = $placed('Sita Gurung', 200);
        // Their permit was renewed: they are on the contract that came with it, so this transfer's is over for them
        $renewed = $placed('Gita Rai', -5);
        WorkerContract::startFor($renewed->workers, $mega->id, today()->subDays(4), 12, [], 'Aida');
        $normal = $this->transfer($bina, $mega, [$this->worker($mega, 'Gopal Thapa')], 'completed', 30, ['completed_at' => today()->subDays(20)]);

        $this->assertSame(['soon', 'overdue', null, null, null], [$soon->returnTone(), $overdue->returnTone(), $returned->returnTone(), $later->returnTone(), $renewed->returnTone()]);

        $staff = $this->staff();
        Livewire::actingAs($staff)->test(Index::class)
            ->assertSee('2 outsource transfers due back to CLAB, 1 overdue')
            ->call('showDueBack')->assertSet('dueBack', true)
            ->assertSee([$soon->reference_no, $overdue->reference_no, 'Overdue to CLAB'])->assertDontSee([$returned->reference_no, $later->reference_no, $renewed->reference_no, $normal->reference_no])
            ->set('dueBack', false)->set('workerType', 'normal')
            ->assertSee($normal->reference_no)->assertDontSee($soon->reference_no);

        Livewire::actingAs($staff)->test(Show::class, ['transfer' => $overdue])->assertSee('Overdue: workers were due back to CLAB on');

        $this->artisan('skim:alerts')->assertSuccessful();
        $alert = $staff->notifications()->where('type', SystemAlert::class)->where('data->key', 'like', 'outsource-due-back:%')->sole();
        $this->assertSame(['2 outsource transfers due back to CLAB, 1 overdue', route('local-transfers.index', ['due_back' => 1])], [$alert->data['title'], $alert->data['url']]);
    }

    public function test_a_renewal_contract_made_ahead_counts_only_if_the_worker_had_not_moved_first(): void
    {
        $this->travelTo('2027-07-20 10:00');
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        // On a transfer's contract with Mega since $from, for $months; the renewal contract with $renewedWith, from 1 Mar 2027, ended on 10 Jan
        $placed = function (string $name, string $from, int $months, Contractor $renewedWith) use ($bina, $mega): array {
            $worker = $this->worker($mega, $name, ['type' => 'outsource']);
            $transfer = $this->transfer($bina, $mega, [$worker], 'completed', 400, ['worker_type' => 'outsource', 'completed_at' => $from, 'contract_generated_at' => $from,
                'contract_starts_at' => $from, 'contract_ends_at' => Carbon::parse($from)->addMonths($months)->subDay()]);
            $worker->employments()->sole()->update(['started_at' => $from, 'local_transfer_id' => $transfer->id]);
            WorkerContract::startFor([$worker], $renewedWith->id, Carbon::parse('2027-03-01'), 12, [], 'Aida');
            WorkerContract::endFor($worker, Carbon::parse('2027-01-10'), 'Moved or stopped working.');
            WorkerContract::startFor([$worker], $mega->id, Carbon::parse($from), $months, ['local_transfer_id' => $transfer->id], 'Aida');

            return [$transfer->fresh()->returnTone(), LocalTransfer::dueBackToClab()->whereKey($transfer->id)->exists(), $worker->fresh()->dueBackAt()->toDateString()];
        };

        // Moved to Mega before it began, or back to CLAB and to Mega again: on the transfer's contract
        $this->assertSame(['overdue', true, '2027-07-14'], $placed('Ram Bahadur Rai', '2027-01-15', 6, $bina));
        $this->assertSame(['overdue', true, '2027-07-14'], $placed('Sita Gurung', '2027-01-15', 6, $mega));
        // Runaway from Mega on 10 Jan and back at work there: on the renewal's
        $this->assertSame([null, false, '2028-02-29'], $placed('Hari Magar', '2026-03-01', 12, $mega));
    }

    public function test_a_worker_placed_again_as_normal_is_not_due_back_on_their_earlier_contract(): void
    {
        $this->travelTo('2027-02-10 10:00');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        // On contract with Mega until 4 Jan 2027, back to CLAB on $returned, and with Mega again since 24 Jan, as a Normal worker
        $due = function (string $name, string $returned) use ($mega): array {
            $worker = $this->worker($mega, $name);
            $outsource = $this->transfer(Contractor::clab(), $mega, [$worker], 'completed', 400, ['worker_type' => 'outsource', 'completed_at' => '2026-01-05',
                'contract_generated_at' => '2026-01-05', 'contract_starts_at' => '2026-01-05', 'contract_ends_at' => '2027-01-04']);
            $worker->employments()->sole()->update(['started_at' => '2026-01-05', 'ended_at' => $returned, 'local_transfer_id' => $outsource->id]);
            WorkerContract::startFor([$worker], $mega->id, Carbon::parse('2026-01-05'), 12, ['local_transfer_id' => $outsource->id], 'Aida');
            WorkerContract::endFor($worker, Carbon::parse($returned), 'Returned to CLAB.');
            $normal = $this->transfer(Contractor::clab(), $mega, [$worker], 'completed', 20, ['completed_at' => '2027-01-24']);
            $worker->employments()->create(['contractor_id' => $mega->id, 'started_at' => '2027-01-24', 'local_transfer_id' => $normal->id]);

            return [$outsource->fresh()->returnTone(), LocalTransfer::dueBackToClab()->whereKey($outsource->id)->exists(), $worker->fresh()->dueBackAt()];
        };

        $this->assertSame([null, false, null], $due('Returned Early', '2026-12-28'));
        $this->assertSame([null, false, null], $due('Returned On The Last Day', '2027-01-04'));
    }

    public function test_dashboard_shows_workers_moved_each_month_who_clab_holds_and_who_is_due_back(): void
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
        // Returned to CLAB and not taken yet; one has since gone home, so CLAB no longer holds them
        $clab = Contractor::clab();
        $this->worker($clab, 'Returned');
        $this->worker($clab, 'Returned', ['type' => 'outsource']);
        $this->worker($clab, 'Returned', ['type' => 'outsource']);
        $this->worker($clab, 'Gone home', ['status' => 'inactive']);

        $dashboard = Livewire::actingAs($this->staff())->test(Dashboard::class)
            ->assertSee(['Held by CLAB', '3 workers returned to CLAB, waiting for a new contractor.'])->instance();

        $months = $dashboard->monthlyWorkers;
        $this->assertCount(12, $months);
        $this->assertSame(['month' => today()->startOfMonth()->toDateString(), 'workers' => 2, 'normal' => 2, 'outsource' => 0], $months[11]);
        $this->assertSame(['workers' => 1, 'normal' => 0, 'outsource' => 1], array_slice($months[8], 1));
        $this->assertSame(3, array_sum(array_column($months, 'workers')));

        $this->assertSame([['Normal', 1], ['Outsource', 2]], array_map(fn (array $row) => [$row['label'], $row['count']], $dashboard->heldByClab));
        $this->assertSame(route('labour.workers', ['clab' => 1, 'status' => 'active', 'type' => 'normal']), $dashboard->heldByClab[0]['url']);
        $this->assertSame([$ended->reference_no, $later->reference_no], $dashboard->dueBackSoonest->pluck('reference_no')->all());
    }

    public function test_each_ending_ticks_a_transfer_as_done_by_whoever_took_the_last_step(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $hou = $this->hou();
        $sent = fn (string $worker) => ApprovalRequest::send($this->transfer($bina, $mega, [$this->worker($bina, $worker)]), $this->staff())->subject;
        $done = fn (LocalTransfer $transfer) => [$transfer->fresh()->done_by, $transfer->fresh()->done_note, $transfer->fresh()->done_user_id];

        $rejectedByHou = $sent('Ram Bahadur Rai');
        $rejectedByHou->approvalRequest->reject($hou, 'No quota left.');
        $this->assertSame(['Lim Siew Peng', 'Rejected by HOU Operation: No quota left.', $hou->id], $done($rejectedByHou));

        $rejectedByCeo = $sent('Hari Magar');
        $rejectedByCeo->approvalRequest->approve($hou);
        $rejectedByCeo->fresh()->approvalRequest->reject($ceo = $this->management(), 'Under review.');
        $this->assertSame(['Datuk Hamid', 'Rejected by CEO: Under review.', $ceo->id], $done($rejectedByCeo));

        // Nor is a transfer returned for correction: it is a draft
        $returned = $sent('Mohan Thapa');
        $returned->approvalRequest->returnForCorrection($hou, 'Wrong contractor.');
        $this->assertSame([null, null, null], $done($returned));

        $cancelled = $sent('Bal Gurung');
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

    public function test_a_transfer_done_stays_locked_until_a_super_admin_undoes_it_then_its_mark_as_done_list_marks_it_done_again(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $staff = $this->onStatusList($this->staff(), 'local_transfer.mark_done');
        $renewalOnly = $this->onStatusList(User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['renewal']]), 'local_transfer.mark_done');
        $offTheList = $this->staff('Chong');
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
            ->assertSeeInOrder(['Faizal', 'Done undone: Handover date keyed in wrongly.', 'Aida', 'Marked as done: 1 worker handed over to Mega Bina Sdn. Bhd.']);
        $transfer->refresh()->update(['completed_at' => today()->subDay()]);
        $this->assertNull($transfer->done_at);

        // Then those on its Mark as done list who may change Local Transfer mark it as done again; all three stay in its history.
        $this->assertSame([false, false, true], [$transfer->canMarkDone($renewalOnly), $transfer->canMarkDone($offTheList), $transfer->canMarkDone($staff)]);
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
        // As the switch-over leaves them: rejected at a step, but not ticked
        $rejectedBy = function (LocalTransfer $transfer, User $who, int $sort, string $note, int $daysAgo): LocalTransfer {
            $decision = ['decided_by_name' => $who->name, 'decided_at' => now()->subDays($daysAgo)];
            $request = ApprovalRequest::send($transfer, $this->staff());
            $request->steps->firstWhere('sort', $sort)->update($decision + ['outcome' => 'rejected', 'decided_by_id' => $who->id, 'capacity' => 'approver', 'note' => $note]);
            $request->update($decision + ['status' => 'rejected', 'decided_by' => $who->id, 'decision_note' => $note]);

            return $transfer;
        };
        $rejectedByHou = $rejectedBy($ended('Bal Gurung', 'rejected', []), $hou, 1, 'No quota left.', 4);
        $rejectedByCeo = $rejectedBy($ended('Dil Tamang', 'rejected', []), $ceo, 2, 'Under review.', 3);
        $stillOpen = $ended('Mohan Thapa', 'approved', []);
        $undone = $ended('Arjun Rai', 'completed', ['completed_by' => 'Aida']);
        $undone->doneMarks()->create(['action' => 'undone', 'by' => 'Faizal', 'note' => 'Keyed in wrongly.']);

        $this->assertSame(4, LocalTransfer::closeOffEnded());

        $tick = fn (LocalTransfer $transfer) => [$transfer->fresh()->done_by, $transfer->fresh()->done_user_id, $transfer->fresh()->done_note, $transfer->fresh()->done_at?->toDateString()];
        $this->assertSame(['Aida', null, '1 worker handed over to Mega Bina Sdn. Bhd.', today()->subDays(6)->toDateString()], $tick($handedOver));
        $this->assertSame(['Aida', null, 'Cancelled: No longer needed.', today()->subDays(5)->toDateString()], $tick($cancelled));
        $this->assertSame(['Lim Siew Peng', $hou->id, 'Rejected by HOU Operation: No quota left.', today()->subDays(4)->toDateString()], $tick($rejectedByHou));
        $this->assertSame(['Datuk Hamid', $ceo->id, 'Rejected by CEO: Under review.', today()->subDays(3)->toDateString()], $tick($rejectedByCeo));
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

    public function test_staff_add_notes_to_a_transfers_tracking_log_and_mark_them_done_with_the_action_taken(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $transfer = $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai')]);
        $other = $this->transfer($bina, $mega, [$this->worker($bina, 'Hari Magar')]);
        $staff = $this->staff();

        // Not to follow up unless switched on: a plain remark, nothing to mark done
        $page = Livewire::actingAs($staff)->test(Show::class, ['transfer' => $transfer])
            ->call('startLog')->call('addLog')->assertHasErrors('logRemarks')
            ->set('logRemarks', 'Called the sending contractor.')->call('addLog')->assertHasNoErrors();
        $remark = $transfer->logs()->sole();
        $this->assertSame(['remark', 'Aida', false], [$remark->kind, $remark->attend_by, $remark->isOpen()]);
        Livewire::test(Show::class, ['transfer' => $transfer])->call('startComplete', $remark->id)->assertStatus(400);

        $page->call('startLog')->set('logRemarks', 'Release letter not received yet.')->set('logFollowUp', true)->call('addLog')->assertHasNoErrors();
        $note = $transfer->logs()->where('kind', 'note')->sole();
        $this->assertTrue($note->isOpen());
        $this->actingAs($staff)->get(route('local-transfers.show', ['transfer' => $transfer, 'tab' => 'log']))
            ->assertSeeInOrder(['To follow up', 'Release letter not received yet.', 'Called the sending contractor.']);

        // Each transfer keeps its own log
        Livewire::test(Show::class, ['transfer' => $other])->assertDontSee('Release letter not received yet.')
            ->call('startComplete', $note->id)->assertNotFound();

        $page->call('startComplete', $note->id)->set('logAction', 'Letter received from Bina Jaya.')
            ->set('logCompletedAt', today()->subDay()->toDateString())->call('completeLog')->assertHasErrors(['logCompletedAt' => 'after_or_equal'])
            ->set('logCompletedAt', today()->toDateString())->call('completeLog')->assertHasNoErrors();
        $note->refresh();
        $this->assertSame(['Letter received from Bina Jaya.', 'Aida', today()->toDateString()], [$note->action, $note->action_by, $note->completed_at->toDateString()]);

        // With Local Transfer view only, the log is there to read but not to add to
        $viewOnly = User::factory()->create(['name' => 'Nurul Nadia', 'role' => User::ROLE_STAFF, 'view_only_modules' => ['local-transfer']]);
        Livewire::actingAs($viewOnly)->test(Show::class, ['transfer' => $transfer])->assertSee('Release letter not received yet.')
            ->assertDontSeeHtml('wire:click="startLog"')->call('startLog')->assertForbidden();
    }

    public function test_staff_upload_a_transfers_documents_then_download_or_delete_them(): void
    {
        Storage::fake();
        $pdf = fn (string $name) => UploadedFile::fake()->create($name, 200, 'application/pdf');
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $transfer = $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai')]);
        $other = $this->transfer($bina, $mega, [$this->worker($bina, 'Hari Magar')]);
        $this->actingAs($this->staff());

        $page = Livewire::test(Show::class, ['transfer' => $transfer])
            ->set('incoming', [$pdf('Surat_Pelepasan.pdf'), $pdf('Kontrak.pdf')])->set('fileNotes.0', 'Release letter')
            ->call('uploadDocuments')->assertHasNoErrors();

        $letter = $transfer->documents()->where('file_name', 'Surat_Pelepasan.pdf')->sole();
        $this->assertSame(['Release letter', 'Aida'], [$letter->description, $letter->uploaded_by]);
        Storage::assertExists($letter->path);
        $this->assertSame('2 documents uploaded: Surat_Pelepasan.pdf, Kontrak.pdf.', $transfer->logs()->first()->remarks);
        $this->get(route('local-transfers.show', ['transfer' => $transfer, 'tab' => 'documents']))->assertSee(['Surat_Pelepasan.pdf', 'Release letter', 'Kontrak.pdf']);

        // Downloaded under the name it was uploaded with; not another transfer's to give out or delete
        $page->call('downloadDocument', $letter->id)->assertFileDownloaded('Surat_Pelepasan.pdf');
        Livewire::test(Show::class, ['transfer' => $other])->call('downloadDocument', $letter->id)->assertNotFound();
        Livewire::test(Show::class, ['transfer' => $other])->call('confirmDeleteDocument', $letter->id)->assertNotFound();

        $page->call('confirmDeleteDocument', $letter->id)->call('deleteDocument');
        $this->assertModelMissing($letter);
        Storage::assertMissing($letter->path);
        $this->assertSame('Document deleted: Surat_Pelepasan.pdf.', $transfer->logs()->first()->remarks);

        // With Local Transfer view only, documents can be downloaded but not deleted
        $contract = $transfer->documents()->sole();
        $viewOnly = User::factory()->create(['name' => 'Nurul Nadia', 'role' => User::ROLE_STAFF, 'view_only_modules' => ['local-transfer']]);
        Livewire::actingAs($viewOnly)->test(Show::class, ['transfer' => $transfer])->call('downloadDocument', $contract->id)->assertFileDownloaded('Kontrak.pdf');
        Livewire::test(Show::class, ['transfer' => $transfer])->call('confirmDeleteDocument', $contract->id)->assertForbidden();
    }

    public function test_tracking_log_shows_the_transfers_steps_among_the_staffs_notes_newest_first(): void
    {
        $this->travelTo(today()->setTime(15, 0));
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        // Contract generated this morning, handed over today: the handover is kept by its date alone
        $transfer = $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai', ['type' => 'outsource'])], 'completed', 3, [
            'worker_type' => 'outsource', 'contract_generated_at' => today()->setTime(9, 30), 'contract_generated_by' => 'Aida',
            'contract_starts_at' => today(), 'contract_ends_at' => today()->addYear()->subDay(), 'completed_at' => today(), 'completed_by' => 'Aida',
        ]);
        $transfer->logs()->create(['kind' => 'note', 'logged_at' => today()->subDay()->setTime(10, 0), 'attend_by' => 'Aida', 'remarks' => 'Release letter not received yet.']);

        $log = $transfer->fresh()->trackingLog();

        $this->assertSame([
            'Transferred: 1 worker moved.', 'Contract generated: 1 year with Mega Bina Sdn. Bhd.', 'Release letter not received yet.', 'Requested: 1 worker · Project ended.',
        ], $log->pluck('remarks')->all());
        $this->assertSame([false, true, true, false], $log->map->timed->all());
        $this->actingAs($this->staff())->get(route('local-transfers.show', ['transfer' => $transfer, 'tab' => 'log']))
            ->assertSeeInOrder([today()->format('d M Y'), 'Transferred: 1 worker moved.', today()->format('d M Y').', 9:30 am', 'Contract generated']);
    }

    public function test_a_transfer_done_when_it_ends_takes_no_more_documents_or_notes(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $transfer = $this->transfer($bina, $this->contractor('Mega Bina Sdn. Bhd.'), [$this->worker($bina, 'Ram Bahadur Rai')]);
        $staff = $this->staff();
        $transfer->cancel('No longer needed.', $staff->name);

        Livewire::actingAs($staff)->test(Show::class, ['transfer' => $transfer->fresh()])
            ->assertSee('Done: ticked by Aida')->assertDontSeeHtml('wire:click="startLog"')
            ->set('logRemarks', 'One more note.')->call('addLog')->assertForbidden();
        Livewire::test(Show::class, ['transfer' => $transfer->fresh()])->call('uploadDocuments')->assertForbidden();
        $this->assertSame(0, $transfer->logs()->count());
    }

    public function test_export_makes_a_csv_of_the_filtered_list_in_the_queue_for_the_user_to_download(): void
    {
        Queue::fake();
        Storage::fake();
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $faizal = $this->staff('Faizal');
        $this->transfer($bina, $mega, [$this->worker($bina, 'Ram Bahadur Rai')]);
        $older = $this->transfer($bina, $mega, [$this->worker($bina, 'Hari Magar', ['type' => 'outsource'])], 'completed', daysAgo: 5, attributes: ['worker_type' => 'outsource', 'completed_at' => today()->subDay()]);
        $newer = $this->transfer($mega, $bina, [$this->worker($mega, 'Bishnu Tamang', ['type' => 'outsource'])], daysAgo: 2, attributes: ['worker_type' => 'outsource', 'requested_by_id' => $faizal->id]);
        $this->approved($newer, $faizal, 'Quota checked.');
        $staff = $this->staff();
        $stale = ExportList::folder($staff->id).'/local-transfers-2026-12-01-090000.csv';
        Storage::put($stale, 'old');
        touch(Storage::path($stale), now()->subDays(ExportList::KEEP_DAYS + 1)->getTimestamp());

        Livewire::actingAs($staff)->test(Index::class)->set('workerType', 'outsource')
            ->call('startArrange')->call('moveColumn', 'status', 0)
            ->set('picked', [...LocalTransferList::DEFAULT_COLUMNS, 'from_clab_id', 'requested_by', 'ceo_approved_at', 'days_open'])->call('saveColumns')
            ->call('export');
        Queue::assertPushed(ExportList::class, 1);
        $job = Queue::pushed(ExportList::class)->sole();
        $job->handle();

        // Every transfer on the tab, newest first, with the user's columns: no Type on a worker type tab
        $notice = $staff->notifications()->sole();
        $this->assertSame(['Local transfers export ready', '2 transfers (Outsource tab). The file is kept for 7 days.', true], [$notice->data['title'], $notice->data['text'], $notice->data['download']]);
        $csv = $this->actingAs($staff)->get($notice->data['url'])->assertOk()->assertDownload()->streamedContent();
        $this->assertSame([
            ['Reference', 'Status', 'From', 'To', 'Workers', 'Submitted', 'Transferred', 'From CLAB ID', 'Requested by', 'Approved', 'Days open'],
            [$newer->reference_no, 'Approved, moving', 'Mega Bina Sdn. Bhd.', 'Bina Jaya Sdn. Bhd.', '1', today()->subDays(2)->toDateString(), '', $mega->clab_id, 'Faizal', today()->toDateString(), '2'],
            [$older->reference_no, 'Transferred', 'Bina Jaya Sdn. Bhd.', 'Mega Bina Sdn. Bhd.', '1', today()->subDays(5)->toDateString(), today()->subDay()->toDateString(), $bina->clab_id, '', '', ''],
        ], array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\n", trim(Str::after($csv, "\xEF\xBB\xBF")))));
        Storage::assertMissing($stale);
        $this->assertSame(['exported', 'downloaded'], ActivityLog::whereIn('action', ['exported', 'downloaded'])->orderBy('id')->pluck('action')->all());

        // Only the user who exported it downloads it, and only an export file
        $this->actingAs($faizal)->get($notice->data['url'])->assertNotFound();
        $this->actingAs($staff)->get(route('exports.download', 'notes.txt'))->assertNotFound();

        // Couldn't be made: the bell says so
        $job->failed(new RuntimeException('Disk full.'));
        $this->assertSame('Local transfers export failed', $staff->notifications()->where('type', SystemAlert::class)->sole()->data['title']);
    }

    public function test_each_user_picks_and_arranges_the_lists_columns_for_themselves(): void
    {
        $bina = $this->contractor('Bina Jaya Sdn. Bhd.');
        $transfer = $this->transfer($bina, $this->contractor('Mega Bina Sdn. Bhd.'), [$this->worker($bina, 'Ram Bahadur Rai')], daysAgo: 3);
        ApprovalRequest::send($transfer, $staff = $this->staff());
        $headings = fn (User $user, string $workerType = 'all') => preg_split('/\s*\n\s*/', trim(strip_tags(Str::after(Str::between(
            $this->actingAs($user)->get(route('local-transfers.index', ['worker_type' => $workerType]))->getContent(), '<thead', '</thead>'), '>'))));
        // The gear menu, Export and Edit columns, sits over the rows' own menus
        $default = ['Reference', 'From', 'To', 'Workers', 'Type', 'Status', 'Submitted', 'Transferred', 'Export', 'Edit columns'];

        // The list's other columns wait under More columns. Reference stays first; a column the list doesn't have is ignored
        Livewire::actingAs($staff)->test(Index::class)
            ->call('startArrange')->assertSet('arranging', LocalTransferList::DEFAULT_COLUMNS)
            ->assertSeeInOrder(['Shown', 'Reference', 'Always first', 'From', 'Transferred', 'More columns', 'From CLAB ID', 'To CLAB ID', 'Reason', 'Days open'])
            ->call('moveColumn', 'status', 0)->call('moveColumn', 'from', 6)->call('moveColumn', 'reference_no', 0)
            ->assertSet('arranging', ['status', 'to', 'workers_count', 'worker_type', 'submitted_at', 'completed_at', 'from'])
            // Unticking From takes it out; ticking Days open and Reason adds them to the end
            ->set('picked', ['days_open', 'reason', 'status', 'to', 'workers_count', 'worker_type', 'submitted_at', 'completed_at'])
            ->assertSet('arranging', ['status', 'to', 'workers_count', 'worker_type', 'submitted_at', 'completed_at', 'days_open', 'reason'])
            ->call('saveColumns');
        $this->assertSame(['Reference', 'Status', 'To', 'Workers', 'Type', 'Submitted', 'Transferred', 'Days open', 'Reason', 'Export', 'Edit columns'], $headings($staff));
        $this->assertSame(['Reference', 'Status', 'To', 'Workers', 'Submitted', 'Transferred', 'Days open', 'Reason', 'Export', 'Edit columns'], $headings($staff, 'outsource'));
        $this->actingAs($staff)->get(route('local-transfers.index'))->assertSeeInOrder([$transfer->reference_no, 'Pending HOU Operation', 'Mega Bina Sdn. Bhd.', '—', '3', 'Project ended.']);
        $this->assertSame($default, $headings($this->staff('Faizal')));

        // Columns sent that the list doesn't have are dropped
        Livewire::actingAs($staff)->test(Index::class)->set('arranging', ['bogus', ['to'], 'to'])->assertSet('picked', ['to'])->call('saveColumns');
        $this->assertSame(['Reference', 'To', 'Export', 'Edit columns'], $headings($staff));

        Livewire::actingAs($staff)->test(Index::class)->call('startArrange')->call('resetColumns')->call('saveColumns');
        $this->assertNull($staff->fresh()->table_columns);
        $this->assertSame($default, $headings($staff));
    }
}
