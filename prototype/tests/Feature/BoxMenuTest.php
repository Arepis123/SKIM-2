<?php

namespace Tests\Feature;

use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\LocalTransfer;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_management_keep_the_sidebar_even_with_boxes_saved(): void
    {
        $this->actingAs($this->user(User::ROLE_MANAGEMENT))->get('/dashboard')
            ->assertOk()
            ->assertSee('<ui-sidebar', false);
    }

    public function test_home_shows_a_box_for_each_module_but_not_for_home(): void
    {
        $response = $this->actingAs($this->user())->get('/home')
            ->assertOk()
            ->assertSeeInOrder(['Contractor', 'Labour', 'Local Transfer', 'VDR', 'G1G3', 'Renewal', 'Finance'])
            ->assertSee('href="'.route('home', ['group' => 'contractor']).'"', false)
            ->assertSee('href="'.route('home', ['group' => 'local-transfer']).'"', false)
            ->assertDontSee('Super Admin')
            ->assertDontSee('Quick access');

        $this->assertSame(7, $this->boxCount($response->getContent()));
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
            ->assertSeeInOrder(['Dashboard', 'All labours', 'Change Status', 'Leave application'])
            ->assertSee('href="'.route('labour.dashboard').'"', false)
            ->assertSee('href="'.route('labour.workers').'"', false)
            ->assertSee('href="'.route('labour.change-status').'"', false)
            ->assertSee('href="'.route('labour.leave').'"', false);

        $this->assertSame(4, $this->boxCount($response->getContent()));
    }

    public function test_a_module_without_pages_of_its_own_does_not_open_as_a_group(): void
    {
        $response = $this->actingAs($this->user())->get('/home?group=g1g3')->assertOk();

        $this->assertSame(7, $this->boxCount($response->getContent()));
    }

    public function test_the_breadcrumb_menu_group_links_back_to_its_boxes(): void
    {
        $groupUrl = 'href="'.route('home', ['group' => 'contractor']).'"';

        $this->actingAs($this->user())->get('/contractors')->assertSee($groupUrl, false);
        $this->actingAs($this->user(menuLayout: 'sidebar'))->get('/contractors')->assertDontSee($groupUrl, false);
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
        ApprovalRequest::submit($leave, $staff);

        $this->actingAs($staff)->get('/home')->assertOk()
            ->assertSee(now()->format('l, j F Y'))
            ->assertSee('5 things need attention')
            ->assertSeeInOrder(['1 worker not back from leave', '1 due back to CLAB, 1 overdue', '1 contractor expiring', '1 worker with permits expiring', '1 request awaiting approval'])
            ->assertSee('href="'.e(route('labour.leave', ['status' => 'overdue'])).'"', false)
            ->assertSee('href="'.e(route('local-transfers.index', ['due_back' => 1])).'"', false)
            ->assertSee('href="'.e(route('contractors.index', ['expiring' => 1])).'"', false)
            ->assertSee('href="'.e(route('labour.workers', ['status' => 'active', 'expiring' => 1])).'"', false)
            ->assertSee('href="'.e(route('notifications', ['tab' => 'approvals'])).'"', false)
            ->assertDontSee('All clear');

        $this->actingAs($this->user(User::ROLE_SUPER_ADMIN))->get('/home')->assertSee('1 request to approve');
        ApprovalRequest::query()->update(['status' => 'approved']);
        $this->actingAs($staff)->get('/home')->assertDontSee('awaiting approval');
    }

    public function test_approvers_are_not_asked_to_approve_their_own_requests(): void
    {
        $superAdmin = $this->user(User::ROLE_SUPER_ADMIN);
        $contractor = $this->contractor();
        ApprovalRequest::submit(LeaveApplication::create([
            'worker_id' => $this->worker($contractor)->id, 'contractor_id' => $contractor->id, 'reason' => 'Wedding', 'destination' => 'Dhaka',
            'leave_from' => today()->addDays(5), 'return_by' => today()->addDays(30), 'status' => 'pending', 'applied_by' => 'Aida', 'applied_at' => now(),
        ]), $superAdmin);

        $this->actingAs($superAdmin)->get('/home')->assertOk()->assertDontSee('to approve')->assertSee('All clear: nothing needs attention today');
    }

    public function test_the_summary_is_only_on_the_top_level_boxes(): void
    {
        $this->contractor(['membership_expires_at' => today()->addDays(10)]);
        $user = $this->user();

        $this->actingAs($user)->get('/home?group=contractor')->assertOk()->assertDontSee('class="menu-summary"', false);
        $this->actingAs($this->user(menuLayout: 'sidebar'))->get('/home')->assertOk()->assertDontSee('class="menu-summary"', false);
    }

    public function test_the_main_boxes_are_numbered_for_the_keyboard_but_not_the_super_admin_or_a_groups_boxes(): void
    {
        $html = $this->actingAs($this->user(User::ROLE_SUPER_ADMIN))->get('/home')->assertOk()
            ->assertSeeInOrder([
                'aria-keyshortcuts="1"', 'menu-box-label">Dashboard', 'aria-keyshortcuts="2"', 'menu-box-label">Contractor',
                'aria-keyshortcuts="8"', 'menu-box-label">Finance', 'menu-box-label">Report',
            ], false)
            ->getContent();
        $this->assertSame(8, substr_count($html, 'aria-keyshortcuts='));

        $this->actingAs($this->user())->get('/home')->assertSeeInOrder(['aria-keyshortcuts="1"', 'menu-box-label">Contractor'], false);
        $this->actingAs($this->user())->get('/home?group=labour')->assertOk()->assertDontSee('aria-keyshortcuts', false);
    }

    public function test_the_boxes_form_a_mosaic_with_no_box_left_alone_and_show_the_modules_photo(): void
    {
        $sizes = fn (string $url, User $user) => preg_match_all('/class="menu-tile" data-size="(\w+)"/', $this->actingAs($user)->get($url)->assertOk()->getContent(), $found) ? $found[1] : [];

        // Super admin: 8 modules (two wide; narrow, wide, narrow; again), then 4 in Super Admin. Staff: 7 modules.
        $this->assertSame([...['wide', 'wide', 'narrow', 'wide', 'narrow', 'narrow', 'wide', 'narrow'], ...['wide', 'wide', 'wide', 'wide']], $sizes('/home', $this->user(User::ROLE_SUPER_ADMIN)));
        $this->assertSame(['wide', 'wide', 'narrow', 'wide', 'narrow', 'wide', 'wide'], $sizes('/home', $this->user()));
        $this->assertSame(['narrow', 'wide', 'narrow'], $sizes('/home?group=contractor', $this->user()));

        $this->get('/home')->assertSee('data-photo style="--box-photo: url(\''.asset('images/boxes/contractor.jpg').'?v=', false);
    }
}
