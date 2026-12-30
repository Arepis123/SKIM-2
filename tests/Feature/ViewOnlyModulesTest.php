<?php

namespace Tests\Feature;

use App\Livewire\GlobalSearch;
use App\Livewire\Labour\ChangeStatus;
use App\Livewire\Labour\LeaveApplications;
use App\Livewire\Labour\WorkerDetails;
use App\Livewire\LocalTransfers\Show as TransferShow;
use App\Livewire\Notifications\Index as Notifications;
use App\Livewire\Users\Form;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

class ViewOnlyModulesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Staff with every module, those in $viewOnly view only.
     *
     * @param  list<string>  $viewOnly
     * @param  array<string, mixed>  $attributes
     */
    private function staff(array $viewOnly = [], array $attributes = []): User
    {
        return User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => $viewOnly ?: null, ...$attributes]);
    }

    private function contractor(): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create([
            'clab_id' => sprintf('CLAB0049%02d', $n), 'registration_no' => "R{$n}", 'name' => "Bina Jaya {$n} Sdn. Bhd.", 'ssm_no' => sprintf('2020010%05d', $n),
            'cidb_grade' => 'G5', 'cidb_expires_at' => today()->addYears(2), 'state' => 'Johor', 'hq_city' => 'Johor Bahru',
            'pic_name' => 'PIC', 'phone' => '012', 'workers' => 12, 'status' => 'active', 'registered_at' => today()->subYears(3),
        ]);
    }

    private function worker(Contractor $contractor): Worker
    {
        return $contractor->workerRecords()->create([
            'name' => 'Ram Bahadur Rai', 'passport_no' => 'L9103663', 'nationality' => 'Nepal', 'permit_no' => 'EP000000000000000001',
            'permit_expires_at' => today()->addYear(), 'passport_expires_at' => today()->addYears(3), 'entered_at' => today()->subYears(2),
        ])->fresh();
    }

    public function test_super_admin_sets_ticked_modules_to_view_only(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $user = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['labour']]);

        Livewire::actingAs($admin)->test(Form::class, ['user' => $user])
            ->set('modules', ['labour', 'vdr'])->set('viewOnly', ['vdr'])->assertSee('View only')
            ->call('submit')->assertHasNoErrors();

        $user->refresh();
        $this->assertSame([['labour', 'vdr'], ['vdr']], [$user->modules, $user->view_only_modules]);
        $this->assertSame([true, false, true], [$user->canOpen('vdr'), $user->canEdit('vdr'), $user->canEdit('labour')]);
        $this->assertSame('Labour, VDR (view only: VDR)', $user->accessSummary());

        // Unticking the module takes it off view only too
        Livewire::actingAs($admin)->test(Form::class, ['user' => $user])
            ->set('modules', ['labour'])->assertSet('viewOnly', [])->call('submit')->assertHasNoErrors();
        $this->assertNull($user->fresh()->view_only_modules);

        // Only a module ticked can be view only
        Livewire::actingAs($admin)->test(Form::class, ['user' => $user->fresh()])
            ->set('viewOnly', ['vdr'])->call('submit')->assertHasErrors('viewOnly.0');
    }

    public function test_view_only_users_open_the_module_but_not_the_pages_that_add_or_change(): void
    {
        $worker = $this->worker($this->contractor());
        $this->actingAs($this->staff(['labour']));

        $this->get(route('labour.workers'))->assertOk()->assertDontSee('Apply for leave');
        $this->get(route('labour.workers.show', $worker))->assertOk()->assertDontSee('Apply for leave')->assertDontSee('Edit worker');
        $this->get(route('labour.leave'))->assertOk()->assertDontSee('New application');
        $this->get(route('labour.change-status'))->assertOk()->assertSee('Status history')->assertDontSee('New Change')->assertDontSee('Select from list');
        $this->get(route('labour.leave.create'))->assertForbidden();
        $this->get(route('labour.workers.edit', $worker))->assertForbidden();
        $this->get(route('labour.workers.upload-documents', $worker))->assertForbidden();

        // Their other modules as before
        $this->get(route('local-transfers.create'))->assertOk();

        $this->actingAs($this->staff());
        $this->get(route('labour.workers.show', $worker))->assertSee('Apply for leave')->assertSee('Edit worker');
        $this->get(route('labour.leave.create'))->assertOk();
    }

    public function test_the_server_refuses_view_only_users_whatever_would_change_the_module(): void
    {
        $worker = $this->worker($this->contractor());
        $user = $this->staff(['labour']);

        // Reading is allowed: tabs, filters, paging through the activity
        Livewire::actingAs($user)->test(WorkerDetails::class, ['worker' => $worker])
            ->set('tab', 'documents')->assertOk()->call('showMoreActivity')->assertOk();
        Livewire::actingAs($user)->test(LeaveApplications::class)->set('status', 'approved')->assertOk();

        // Changing is not, even when called directly
        Livewire::actingAs($user)->test(WorkerDetails::class, ['worker' => $worker])->call('confirmDelete', 1)->assertForbidden();
        Livewire::actingAs($user)->test(LeaveApplications::class)->call('act', 1, 'cancel')->assertForbidden();
        Livewire::actingAs($user)->test(ChangeStatus::class)->set('tab', 'change')->assertForbidden();
        Livewire::actingAs($user)->test(ChangeStatus::class)->set('mode', 'import')->assertForbidden();
        Livewire::actingAs($user)->test(ChangeStatus::class)->call('applyChanges')->assertForbidden();
    }

    /**
     * As in production, where each request starts a fresh app: the check must be on for the first app of a process,
     * not only once an earlier test has started one.
     */
    #[RunInSeparateProcess]
    public function test_the_server_refuses_view_only_users_from_the_first_app_started(): void
    {
        $worker = $this->worker($this->contractor());

        Livewire::actingAs($this->staff(['labour']))->test(WorkerDetails::class, ['worker' => $worker])->call('confirmDelete', 1)->assertForbidden();
    }

    public function test_change_status_opens_on_history_for_view_only_users_whatever_the_link_asks(): void
    {
        $worker = $this->worker($this->contractor());

        Livewire::actingAs($this->staff(['labour']))->withQueryParams(['worker' => $worker->id])->test(ChangeStatus::class)
            ->assertSet('tab', 'history')->assertSet('selected', [])->assertSee('Status history')->assertDontSee('Import a file')
            ->set('historySearch', 'Ram')->assertOk()->call('sortHistory', 'date')->assertOk();

        Livewire::actingAs($this->staff())->withQueryParams(['worker' => $worker->id])->test(ChangeStatus::class)
            ->assertSet('tab', 'change')->assertSet('mode', 'select')->assertSet('selected', [$worker->id]);
    }

    public function test_a_named_approver_with_the_module_view_only_decides_its_step_in_notifications(): void
    {
        $viewOnly = $this->nameApprover('local_transfer', $this->staff(['local-transfer']), 'hou_verified');
        $transfer = LocalTransfer::create([
            'from_contractor_id' => $this->contractor()->id, 'to_contractor_id' => $this->contractor()->id, 'reference_no' => 'LT-2612-00001',
            'workers_count' => 1, 'status' => 'requested', 'submitted_at' => today(), 'reason' => 'Project ended.',
        ]);
        $request = ApprovalRequest::send($transfer, $viewOnly);

        // The transfer itself stays view only, one they sent too: no cancelling it, nor taking it back
        Livewire::actingAs($viewOnly)->test(TransferShow::class, ['transfer' => $transfer])
            ->assertSee('Open the request')->assertDontSee('wire:click="startTakeBack"', false)
            ->call('takeBack')->assertForbidden();
        Livewire::actingAs($viewOnly)->test(TransferShow::class, ['transfer' => $transfer])->call('startCancel')->assertForbidden();

        Livewire::actingAs($viewOnly)->test(Notifications::class)->call('showRequest', $request->id)->call('approve')->assertHasNoErrors();
        $this->assertSame('Pending CEO', $transfer->fresh()->stageLabel());
    }

    public function test_search_finds_records_in_a_view_only_module_but_offers_nothing_there_to_change(): void
    {
        $worker = $this->worker($this->contractor());

        $groups = collect(Livewire::actingAs($this->staff(['labour']))->test(GlobalSearch::class)->set('query', $worker->passport_no)->instance()->groups());
        $actions = array_column($groups->firstWhere('key', 'actions')['items'] ?? [], 'title');

        $this->assertSame([$worker->name], array_column($groups->firstWhere('key', 'labours')['items'], 'title'));
        $this->assertSame(["Transfer {$worker->name} to another contractor"], $actions);
    }
}
