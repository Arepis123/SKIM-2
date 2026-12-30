<?php

namespace Tests\Feature;

use App\Livewire\Auth\Login;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\HomeBox;
use App\Models\LeaveApplication;
use App\Models\LocalTransfer;
use App\Models\PaymentAdvice;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Settings > Menu: Boxes. No sidebar; Home shows a box per module instead. */
class BoxMenuTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = User::ROLE_STAFF, string $menuLayout = 'boxes'): User
    {
        return User::factory()->create(['role' => $role, 'menu_layout' => $menuLayout]);
    }

    private function contractor(array $attributes = []): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create(array_merge([
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => "Contractor {$n} Sdn. Bhd.", 'ssm_no' => "S{$n}",
            'cidb_grade' => 'G5', 'cidb_expires_at' => today()->addYears(2), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'PIC', 'phone' => '012', 'workers' => 0, 'status' => 'active', 'registered_at' => today()->subYears(3),
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(),
        ], $attributes));
    }

    private function worker(Contractor $contractor, array $attributes = []): Worker
    {
        static $n = 0;
        $n++;

        return $contractor->workerRecords()->create(array_merge([
            'name' => "Worker {$n}", 'passport_no' => sprintf('B%07d', $n), 'nationality' => 'Nepal', 'permit_no' => sprintf('EP%018d', $n),
            'permit_expires_at' => today()->addYear(), 'passport_expires_at' => today()->addYears(3), 'entered_at' => today()->subYears(2),
        ], $attributes));
    }

    private function boxCount(string $html): int
    {
        return substr_count($html, 'class="menu-box"');
    }

    public function test_the_box_menu_hides_the_sidebar_and_the_logo_leads_home(): void
    {
        $this->actingAs($this->user())->get('/contractors')
            ->assertOk()
            ->assertDontSee('<ui-sidebar', false)
            ->assertSee('<a href="'.route('home').'" wire:navigate class="header-logo"', false);
    }

    public function test_the_sidebar_layout_keeps_the_sidebar(): void
    {
        $this->actingAs($this->user(menuLayout: 'sidebar'))->get('/contractors')
            ->assertOk()
            ->assertSee('<ui-sidebar', false)
            ->assertDontSee('class="header-logo"', false);
    }

    public function test_management_with_boxes_sign_in_to_a_home_of_their_own_with_the_dashboard_box(): void
    {
        $management = $this->user(User::ROLE_MANAGEMENT);
        $management->update(['password' => 'password']);

        Livewire::test(Login::class)
            ->set('email', $management->email)->set('password', 'password')
            ->call('login')
            ->assertRedirect(route('home'));

        $home = $this->actingAs($management)->get('/home')->assertOk()
            ->assertDontSee('<ui-sidebar', false)
            ->assertSee('<a href="'.route('home').'" wire:navigate class="header-logo"', false)
            ->assertSee('All clear: nothing needs attention today')
            ->getContent();
        // Report is everyone's, modules or none
        $this->assertSame(['Dashboard', 'Report'], array_keys($this->boxes($home)));
        $this->assertStringContainsString('href="'.route('dashboard').'"', $this->boxes($home)['Dashboard']['attributes']);

        $this->actingAs($management)->get('/dashboard')->assertOk()
            ->assertDontSee('<ui-sidebar', false)
            ->assertSee('href="'.route('home').'"', false);
    }

    public function test_a_ceo_in_management_sees_the_requests_to_approve_on_their_home_and_nothing_from_the_modules(): void
    {
        $contractor = $this->contractor(['membership_expires_at' => today()->addDays(30)]);
        ApprovalRequest::send(LeaveApplication::create([
            'worker_id' => $this->worker($contractor)->id, 'contractor_id' => $contractor->id, 'reason' => 'Wedding', 'destination' => 'Dhaka',
            'leave_from' => today()->addDays(5), 'return_by' => today()->addDays(30), 'status' => 'pending', 'applied_by' => 'Aida', 'applied_at' => now(),
        ]), $this->user());
        $ceo = $this->user(User::ROLE_MANAGEMENT);
        $ceo->update(['rank' => 'ceo']);
        $this->nameApprover('leave', $ceo);

        $this->actingAs($ceo)->get('/home')->assertOk()
            ->assertSee('1 thing needs attention')
            ->assertSee('1 request to approve')
            ->assertSee('href="'.e(route('notifications', ['tab' => 'approvals'])).'"', false)
            ->assertDontSee('contractor expiring');
    }

    public function test_home_shows_a_box_for_each_module_but_not_for_home(): void
    {
        $response = $this->actingAs($this->user())->get('/home')
            ->assertOk()
            ->assertSeeInOrder(['Contractor', 'Labour', 'Local Transfer', 'VDR', 'G1G3', 'Renewal', 'Finance', 'Report'])
            ->assertSee('href="'.route('home', ['group' => 'contractor']).'"', false)
            ->assertSee('href="'.route('home', ['group' => 'local-transfer']).'"', false)
            ->assertDontSee('Super Admin')
            ->assertDontSee('Quick access');

        $this->assertSame(8, $this->boxCount($response->getContent()));
    }

    public function test_super_admin_also_get_the_dashboard_and_super_admin_boxes(): void
    {
        $response = $this->actingAs($this->user(User::ROLE_SUPER_ADMIN))->get('/home')
            ->assertOk()
            ->assertSee('href="'.route('dashboard').'"', false)
            ->assertSeeInOrder(['Dashboard', 'Finance', 'Report', 'Configuration', 'Activity Logs', 'Users'])
            ->assertDontSee('>Super Admin<', false);

        $this->assertSame(12, $this->boxCount($response->getContent()));
    }

    public function test_a_group_box_opens_its_pages(): void
    {
        $response = $this->actingAs($this->user())->get('/home?group=labour')
            ->assertOk()
            ->assertSee('href="'.route('home').'"', false)
            ->assertSeeInOrder(['Dashboard', 'All Labours', 'Outsource Contracts', 'Change Status', 'Leave Application'])
            ->assertSee('href="'.route('labour.dashboard').'"', false)
            ->assertSee('href="'.route('labour.workers').'"', false)
            ->assertSee('href="'.route('labour.contracts').'"', false)
            ->assertSee('href="'.route('labour.change-status').'"', false)
            ->assertSee('href="'.route('labour.leave').'"', false);

        $this->assertSame(5, $this->boxCount($response->getContent()));
    }

    public function test_a_module_without_pages_of_its_own_does_not_open_as_a_group(): void
    {
        $response = $this->actingAs($this->user())->get('/home?group=g1g3')->assertOk();

        $this->assertSame(8, $this->boxCount($response->getContent()));
    }

    public function test_the_breadcrumb_menu_group_links_back_to_its_boxes(): void
    {
        $groupUrl = 'href="'.route('home', ['group' => 'contractor']).'"';

        $this->actingAs($this->user())->get('/contractors')->assertSee($groupUrl, false);
        $this->actingAs($this->user(menuLayout: 'sidebar'))->get('/contractors')->assertDontSee($groupUrl, false);
    }

    public function test_the_box_menu_breadcrumbs_start_at_home(): void
    {
        $home = 'href="'.route('home').'"';
        // The breadcrumbs: from their element to the page heading under them
        $crumbs = fn (string $html): string => preg_match('/data-flux-breadcrumbs.*?data-flux-heading/s', $html, $found) ? $found[0] : '';

        $this->assertStringContainsString($home, $crumbs($this->actingAs($this->user())->get('/contractors')->assertOk()->getContent()));
        $this->assertStringContainsString($home, $crumbs($this->actingAs($this->user())->get('/settings')->assertOk()->getContent()));
        $this->assertSame(1, substr_count($crumbs($this->actingAs($this->user())->get('/home?group=contractor')->getContent()), $home));

        $this->assertStringNotContainsString($home, $crumbs($this->actingAs($this->user(menuLayout: 'sidebar'))->get('/contractors')->getContent()));
        $this->assertSame('', $crumbs($this->actingAs($this->user(menuLayout: 'sidebar'))->get('/settings')->getContent()));
    }

    public function test_a_groups_boxes_count_what_needs_attention_and_link_to_the_filtered_list(): void
    {
        $this->contractor(['membership_expires_at' => today()->addDays(60)]);
        $this->contractor(['cidb_expires_at' => today()->addDays(61)]);
        $contractor = $this->contractor();
        $this->worker($contractor, ['permit_expires_at' => today()->addDays(10)]);
        $this->worker($contractor, ['passport_expires_at' => today()->addDays(20), 'status' => 'inactive']);
        LeaveApplication::create([
            'worker_id' => $this->worker($contractor)->id, 'contractor_id' => $contractor->id, 'reason' => 'Wedding', 'destination' => 'Dhaka',
            'leave_from' => today()->subDays(30), 'return_by' => today()->subDays(2), 'status' => 'approved', 'applied_by' => 'Aida', 'applied_at' => now()->subDays(40),
        ]);
        $user = $this->user();

        $this->actingAs($user)->get('/home?group=contractor')
            ->assertSee('1 expiring')
            ->assertSee('1 contractor: membership or CIDB expires within 60 days')
            ->assertSee('href="'.e(route('contractors.index', ['expiring' => 1])).'"', false);

        $this->actingAs($user)->get('/home?group=labour')
            ->assertSeeInOrder(['1 expiring', '1 not back'])
            ->assertSee('href="'.e(route('labour.workers', ['status' => 'active', 'expiring' => 1])).'"', false)
            ->assertSee('href="'.e(route('labour.leave', ['status' => 'overdue'])).'"', false);
    }

    public function test_the_top_level_boxes_and_pages_with_nothing_to_do_have_no_count(): void
    {
        $this->contractor(['membership_expires_at' => today()->addDays(10)]);
        $user = $this->user();

        $this->actingAs($user)->get('/home')->assertOk()->assertDontSee('class="menu-alert"', false);
        $this->actingAs($user)->get('/home?group=labour')->assertOk()->assertDontSee('class="menu-alert"', false);
    }

    public function test_the_top_level_boxes_sum_up_what_needs_attention_and_link_to_each_filtered_list(): void
    {
        $contractor = $this->contractor(['membership_expires_at' => today()->addDays(30)]);
        $this->worker($contractor, ['permit_expires_at' => today()->addDays(10)]);
        $leave = LeaveApplication::create([
            'worker_id' => $this->worker($contractor)->id, 'contractor_id' => $contractor->id, 'reason' => 'Wedding', 'destination' => 'Dhaka',
            'leave_from' => today()->subDays(30), 'return_by' => today()->subDays(2), 'status' => 'approved', 'applied_by' => 'Aida', 'applied_at' => now()->subDays(40),
        ]);
        $transfer = LocalTransfer::create([
            'from_contractor_id' => $this->contractor()->id, 'to_contractor_id' => $contractor->id, 'reference_no' => 'LT-1', 'workers_count' => 1,
            'status' => 'completed', 'submitted_at' => today()->subYear(), 'worker_type' => 'outsource', 'contract_ends_at' => today()->subDays(5),
        ]);
        $transfer->workers()->attach($this->worker($contractor, ['type' => 'outsource'])->id);
        $staff = $this->user();
        ApprovalRequest::send($leave, $staff);

        $this->actingAs($staff)->get('/home')->assertOk()
            ->assertSee(now()->format('l, j F Y'))
            ->assertSee('4 things need attention')
            ->assertSeeInOrder(['1 worker not back from leave', '1 due back to CLAB, 1 overdue', '1 contractor expiring', '1 worker with permits expiring'])
            ->assertSee('href="'.e(route('labour.leave', ['status' => 'overdue'])).'"', false)
            ->assertSee('href="'.e(route('local-transfers.index', ['due_back' => 1])).'"', false)
            ->assertSee('href="'.e(route('contractors.index', ['expiring' => 1])).'"', false)
            ->assertSee('href="'.e(route('labour.workers', ['status' => 'active', 'expiring' => 1])).'"', false)
            ->assertDontSee('awaiting approval')->assertDontSee('All clear');

        // Only its approver's: their request to approve, linked to the list
        $ceo = $this->user(User::ROLE_SUPER_ADMIN);
        $ceo->update(['rank' => 'ceo']);
        $this->nameApprover('leave', $ceo);
        $this->actingAs($ceo)->get('/home')->assertSee('1 request to approve')
            ->assertSee('href="'.e(route('notifications', ['tab' => 'approvals'])).'"', false);
        ApprovalRequest::query()->update(['status' => 'approved']);
        $this->actingAs($ceo)->get('/home')->assertDontSee('to approve');
    }

    public function test_the_summary_has_applications_returned_to_the_user_and_the_finance_figures(): void
    {
        $ceo = $this->user(User::ROLE_SUPER_ADMIN);
        $this->nameApprover('leave', $ceo);
        $staff = $this->user();
        $contractor = $this->contractor();
        $leave = LeaveApplication::create([
            'reference_no' => 'LV-2612-00001', 'worker_id' => $this->worker($contractor)->id, 'contractor_id' => $contractor->id, 'reason' => 'Wedding', 'destination' => 'Dhaka',
            'leave_from' => today()->addDays(5), 'return_by' => today()->addDays(30), 'status' => 'pending', 'applied_by' => 'Aida', 'applied_at' => now(),
        ]);
        ApprovalRequest::send($leave, $staff)->returnForCorrection($ceo, 'No ticket attached.');
        PaymentAdvice::factory()->create();

        $this->actingAs($staff)->get('/home')->assertOk()
            ->assertSee('2 things need attention')
            ->assertSeeInOrder(['Leave application LV-2612-00001 returned to you', '1 payment advice awaiting payment'])
            ->assertSee('href="'.e(route('labour.leave', ['view' => $leave->id])).'"', false);

        $staff->update(['modules' => ['finance']]);
        $this->actingAs($staff->fresh())->get('/home')->assertSee('1 thing needs attention')->assertDontSee('All clear');
    }

    public function test_the_ceo_is_asked_to_approve_their_own_requests_too(): void
    {
        $superAdmin = $this->user(User::ROLE_SUPER_ADMIN);
        $superAdmin->update(['rank' => 'ceo']);
        $this->nameApprover('leave', $superAdmin);
        $contractor = $this->contractor();
        ApprovalRequest::send(LeaveApplication::create([
            'worker_id' => $this->worker($contractor)->id, 'contractor_id' => $contractor->id, 'reason' => 'Wedding', 'destination' => 'Dhaka',
            'leave_from' => today()->addDays(5), 'return_by' => today()->addDays(30), 'status' => 'pending', 'applied_by' => 'Aida', 'applied_at' => now(),
        ]), $superAdmin);

        $this->actingAs($superAdmin)->get('/home')->assertOk()->assertSee('1 request to approve')->assertDontSee('All clear');
    }

    public function test_the_summary_is_only_on_the_top_level_boxes(): void
    {
        $this->contractor(['membership_expires_at' => today()->addDays(10)]);
        $user = $this->user();

        $this->actingAs($user)->get('/home?group=contractor')->assertOk()->assertDontSee('class="menu-summary"', false);
        $this->actingAs($this->user(menuLayout: 'sidebar'))->get('/home')->assertOk()->assertDontSee('class="menu-summary"', false);
    }

    public function test_the_boxes_are_numbered_for_the_keyboard_but_not_a_groups_pages(): void
    {
        // As SKIM starts: Contractor 1 to Finance 7, as staff had them; Dashboard (Management and Super Admin) 8; Super Admin's own none
        $boxes = $this->boxes($this->actingAs($this->user(User::ROLE_SUPER_ADMIN))->get('/home')->assertOk()->getContent());
        $this->assertSame(['Dashboard' => '8', 'Contractor' => '1', 'Labour' => '2', 'Local Transfer' => '3', 'VDR' => '4', 'G1G3' => '5', 'Renewal' => '6', 'Finance' => '7', 'Report' => null, 'Configuration' => null, 'Activity Logs' => null, 'Users' => null], array_map(fn (array $box): ?string => $box['shortcut'], $boxes));

        $this->assertSame('1', $this->boxes($this->actingAs($this->user())->get('/home')->getContent())['Contractor']['shortcut']);
        $this->actingAs($this->user())->get('/home?group=labour')->assertOk()->assertDontSee('aria-keyshortcuts', false);
    }

    public function test_the_boxes_follow_the_order_number_keys_and_photos_set_in_configuration(): void
    {
        HomeBox::where('key', 'finance')->update(['sort_order' => 0, 'shortcut' => 9]);
        HomeBox::where('key', 'contractor')->update(['shortcut' => null]);
        HomeBox::where('key', 'labour')->update(['photo' => null]);
        HomeBox::where('key', 'vdr')->update(['photo_focus' => '10% 90%']);

        $boxes = $this->boxes($this->actingAs($this->user())->get('/home')->assertOk()->getContent());

        $this->assertSame(['Finance', 'Contractor', 'Labour', 'Local Transfer', 'VDR', 'G1G3', 'Renewal', 'Report'], array_keys($boxes));
        $this->assertSame('9', $boxes['Finance']['shortcut']);
        $this->assertNull($boxes['Contractor']['shortcut']);
        $this->assertStringNotContainsString('data-photo', $boxes['Labour']['attributes']);
        $this->assertStringContainsString('--box-focus: 10% 90%', $boxes['VDR']['attributes']);
    }

    /**
     * Home's boxes by label, in order: each one's number key and its link's attributes.
     *
     * @return array<string, array{shortcut: ?string, attributes: string}>
     */
    private function boxes(string $html): array
    {
        preg_match_all('/<a\s([^>]*class="menu-box"[^>]*)>.*?menu-box-label">([^<]+)</s', $html, $found, PREG_SET_ORDER);

        return collect($found)->mapWithKeys(fn (array $box): array => [$box[2] => [
            'shortcut' => preg_match('/aria-keyshortcuts="(\d)"/', $box[1], $key) ? $key[1] : null,
            'attributes' => $box[1],
        ]])->all();
    }

    public function test_the_boxes_form_a_mosaic_with_no_box_left_alone_and_show_the_modules_photo(): void
    {
        $sizes = fn (string $url, User $user) => preg_match_all('/class="menu-tile" data-size="(\w+)"/', $this->actingAs($user)->get($url)->assertOk()->getContent(), $found) ? $found[1] : [];

        // Super admin: 9 in Main (two wide; narrow, wide, narrow; two wide; two wide), then 3 in Super Admin. Staff: 8 in Main.
        $this->assertSame([...['wide', 'wide', 'narrow', 'wide', 'narrow', 'wide', 'wide', 'wide', 'wide'], ...['narrow', 'wide', 'narrow']], $sizes('/home', $this->user(User::ROLE_SUPER_ADMIN)));
        $this->assertSame(['wide', 'wide', 'narrow', 'wide', 'narrow', 'narrow', 'wide', 'narrow'], $sizes('/home', $this->user()));
        $this->assertSame(['narrow', 'wide', 'narrow'], $sizes('/home?group=contractor', $this->user()));

        $this->get('/home')->assertSee('data-photo style="--box-photo: url(\''.asset('images/boxes/contractor.jpg').'?v=', false);
    }
}
