<?php

namespace Tests\Feature;

use App\Livewire\Configuration\ApprovalSteps;
use App\Livewire\Configuration\StatusLists as StatusListsPage;
use App\Livewire\Users\Index as UsersIndex;
use App\Models\ActivityLog;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalFlowStepChange;
use App\Models\StatusListMember;
use App\Models\User;
use App\Support\StatusLists;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ApprovalSetupTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        return User::factory()->create(['name' => 'Redzuan', 'role' => User::ROLE_SUPER_ADMIN, 'modules' => null]);
    }

    /** Runs the setup migration again, as it runs on a database that has users. */
    private function runSetupMigration(): void
    {
        (include database_path('migrations/2026_12_24_104806_seed_approval_setup_from_approval_steps.php'))->up();
    }

    private function approverOf(string $type, string $legacyKey): ?string
    {
        return ApprovalFlowStep::whereRelation('flow', 'type', $type)->where('legacy_key', $legacyKey)->first()?->approver?->name;
    }

    /** @return list<string> */
    private function membersOf(string $list): array
    {
        return User::whereIn('id', StatusListMember::where('list_key', $list)->select('user_id'))->orderBy('name')->pluck('name')->all();
    }

    public function test_the_setup_migration_names_todays_steps_and_fills_only_the_empty_approvers_and_lists_from_who_does_them(): void
    {
        $this->withOldApprovalColumns();

        // On a database without users: the 9 kinds and their steps, no one picked, no one on a list
        $this->assertSame(array_keys(ApprovalFlow::TYPES), ApprovalFlow::pluck('type')->sortBy(fn (string $type) => array_search($type, array_keys(ApprovalFlow::TYPES), true))->values()->all());
        $this->assertSame(
            ['Checked by Operation Officer', 'Verified by Finance', 'Verified by HOU Operation', 'Approved by CEO'],
            ApprovalFlow::firstWhere('type', 'payment_lanjutan')->steps->pluck('name')->all(),
        );
        $this->assertSame(['finance_verified', 'hou_verified', 'ceo_approved'], ApprovalFlow::firstWhere('type', 'outsource_renewal')->steps->pluck('legacy_key')->all());
        $this->assertSame(['local_transfer', 'leave', 'special_pass'], ApprovalFlow::where('can_reject', true)->orderBy('id')->pluck('type')->all());
        $this->assertSame([0, 0], [ApprovalFlowStep::whereNotNull('approver_id')->count(), StatusListMember::count()]);

        User::factory()->create(['name' => 'Gone Already', 'position' => 'finance', 'deactivated_at' => now()]);
        User::factory()->create(['name' => 'Viewer Finance', 'position' => 'finance', 'view_only_modules' => ['vdr', 'renewal']]);
        User::factory()->create(['name' => 'Chong Mei Ling', 'position' => 'finance']);
        User::factory()->create(['name' => 'Lim Siew Peng', 'position' => 'hou_operation', 'modules' => ['vdr', 'renewal']]);
        User::factory()->create(['name' => 'Aida Kamaruddin', 'position' => 'operation', 'modules' => ['vdr', 'renewal']]);
        User::factory()->create(['name' => 'Faizal Rahim', 'position' => 'operation_assistant', 'modules' => ['renewal']]);
        User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $this->runSetupMigration();

        // Each step's approver: the first who does it today (active, may change the module); the CEO's step the CEO's
        $this->assertSame(
            ['Chong Mei Ling', 'Lim Siew Peng', 'Aida Kamaruddin', 'Datuk Hamid', 'Datuk Hamid', null],
            [$this->approverOf('payment_fomema', 'finance_approved'), $this->approverOf('vdr_batch', 'hou_verified'), $this->approverOf('payment_lanjutan', 'checked'),
                $this->approverOf('leave', 'ceo_approved'), $this->approverOf('vdr_batch', 'ceo_approved'), $this->approverOf('local_transfer', 'hou_verified')],
        );
        $change = ApprovalFlowStepChange::where('to_name', 'Chong Mei Ling')->first();
        $this->assertSame(['SKIM (automatic)', 'They did this step before (their approval step in Users).'], [$change->changed_by_name, $change->note]);

        // Each list: who ticks it today; Mark as done everyone who may change the module
        $this->assertSame(['Aida Kamaruddin'], $this->membersOf('vdr.received'));
        $this->assertSame([], $this->membersOf('vdr.processed'));
        $this->assertSame(['Aida Kamaruddin'], $this->membersOf('outsource.processed'));
        $this->assertSame(['Chong Mei Ling'], $this->membersOf('payment.mark_paid'));
        $this->assertSame(['Aida Kamaruddin', 'Chong Mei Ling', 'Lim Siew Peng'], $this->membersOf('vdr.mark_done'));
        $this->assertSame(['Chong Mei Ling', 'Viewer Finance'], $this->membersOf('local_transfer.mark_done')); // view only in VDR and Renewal alone

        // Again: what is filled stays as it is
        StatusListMember::where('list_key', 'payment.mark_paid')->delete();
        $counts = [ApprovalFlowStepChange::count(), StatusListMember::count()];
        $this->runSetupMigration();
        $this->assertSame(['Chong Mei Ling'], $this->membersOf('payment.mark_paid'));
        $this->assertSame([$counts[0], $counts[1] + 1], [ApprovalFlowStepChange::count(), StatusListMember::count()]);
    }

    public function test_only_super_admins_open_approval_steps_and_status_lists_and_approval_steps_shows_each_steps_approver(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_STAFF]);
        foreach (['approval-steps', 'status-lists'] as $section) {
            $this->actingAs($staff)->get(route('configuration', $section))->assertForbidden();
        }
        Livewire::actingAs($staff)->test(ApprovalSteps::class)->assertForbidden();
        Livewire::actingAs($staff)->test(StatusListsPage::class)->assertForbidden();

        $lim = User::factory()->create(['name' => 'Lim Siew Peng']);
        $chong = User::factory()->create(['name' => 'Chong Mei Ling', 'deactivated_at' => now()]);
        ApprovalFlowStep::where('legacy_key', 'hou_verified')->update(['approver_id' => $lim->id]);
        ApprovalFlowStep::where('legacy_key', 'finance_approved')->update(['approver_id' => $chong->id]);

        $this->actingAs($this->superAdmin())->get(route('configuration', 'approval-steps'))->assertOk()
            ->assertSeeInOrder(['Approvals', 'Approval Steps', 'Status Lists'])
            ->assertSeeInOrder(['Special Pass application', 'Approvers may reject', 'Approved by CEO', 'No one picked yet'])
            ->assertSeeInOrder(['VDR batch', 'Approvers may reject', 'Verified by HOU Operation', 'Lim Siew Peng', 'Lim Siew Peng', 'Verified by Finance', 'No one picked yet'])
            ->assertSeeInOrder(['FOMEMA checkup payment', 'Approved by Finance', 'Chong Mei Ling', 'Chong Mei Ling is deactivated.']);
    }

    public function test_super_admins_add_only_staff_who_may_change_the_module_and_each_change_is_logged_on_the_user(): void
    {
        $admin = $this->superAdmin();
        $aida = User::factory()->create(['name' => 'Aida Kamaruddin', 'modules' => ['vdr']]);
        $viewer = User::factory()->create(['name' => 'Viewer Only', 'modules' => ['vdr'], 'view_only_modules' => ['vdr']]);
        $renewalOnly = User::factory()->create(['name' => 'Renewal Only', 'modules' => ['renewal']]);

        $page = Livewire::actingAs($admin)->test(StatusListsPage::class)->assertSee('No one yet: only Super Admins can tick it.');
        $this->assertSame([$aida->id], $page->instance()->candidates['vdr.received']->pluck('id')->all());
        foreach ([$viewer, $renewalOnly, $admin] as $user) {
            $page->set('adding.vdr.received', (string) $user->id)->call('add', 'vdr.received')->assertHasErrors('adding.vdr.received');
        }
        $page->set('adding.vdr.received', (string) $aida->id)->call('add', 'vdr.received')->assertHasNoErrors()
            ->assertSeeInOrder(['Received by Operation', 'Aida Kamaruddin']);
        $this->assertTrue(StatusLists::allows('vdr.received', $aida));
        $this->assertSame($admin->id, StatusListMember::sole()->added_by_id);

        $page->call('remove', 'vdr.received', $aida->id);
        $this->assertFalse(StatusLists::allows('vdr.received', $aida));
        $this->assertTrue(StatusLists::allows('vdr.received', $admin));

        $entries = ActivityLog::where('subject_type', $aida->getMorphClass())->where('subject_id', $aida->id)->where('module', 'configuration')->orderBy('id')->get();
        $this->assertSame(
            [['created', 'Added to the VDR batch: Received by Operation list', 'configuration', 'Redzuan'], ['deleted', 'Removed from the VDR batch: Received by Operation list', 'configuration', 'Redzuan']],
            $entries->map(fn (ActivityLog $entry) => [$entry->action, $entry->description, $entry->module, $entry->user_name])->all(),
        );
        $this->assertSame(0, ActivityLog::where('subject_type', (new StatusListMember)->getMorphClass())->count());
    }

    public function test_deleting_a_user_takes_them_off_their_status_lists_but_a_steps_approver_is_only_deactivated(): void
    {
        $admin = $this->superAdmin();
        $listed = $this->onStatusList(User::factory()->create(['name' => 'Aida Kamaruddin']), 'vdr.received', 'renewal.mark_done');
        $approver = User::factory()->create(['name' => 'Lim Siew Peng']);
        ApprovalFlowStep::where('legacy_key', 'hou_verified')->limit(1)->update(['approver_id' => $approver->id]);

        Livewire::actingAs($admin)->test(UsersIndex::class)->call('delete', $listed->id)->call('delete', $approver->id);

        $this->assertNull(User::find($listed->id));
        $this->assertSame(0, StatusListMember::count());
        $this->assertNotNull($approver->fresh());
        $this->assertTrue($approver->hasHistory());
    }
}
