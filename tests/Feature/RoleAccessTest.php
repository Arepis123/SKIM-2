<?php

namespace Tests\Feature;

use App\Livewire\Auth\Login;
use App\Models\Contractor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    private function management(): User
    {
        return User::factory()->create(['name' => 'Management', 'role' => User::ROLE_MANAGEMENT, 'password' => 'password']);
    }

    private function staff(): User
    {
        return User::factory()->create(['name' => 'Redzuan', 'role' => User::ROLE_STAFF, 'password' => 'password']);
    }

    public function test_new_users_are_staff_by_default(): void
    {
        $this->assertFalse(User::factory()->create()->fresh()->isManagement());
    }

    public function test_management_signs_in_to_dashboard(): void
    {
        $user = $this->management();

        Livewire::test(Login::class)
            ->set('email', $user->email)->set('password', 'password')
            ->call('login')
            ->assertRedirect(route('dashboard'));
    }

    public function test_staff_sign_in_to_home(): void
    {
        $user = $this->staff();

        Livewire::test(Login::class)
            ->set('email', $user->email)->set('password', 'password')
            ->call('login')
            ->assertRedirect(route('home'));
    }

    public function test_management_only_sees_the_dashboard_in_the_menu(): void
    {
        $this->actingAs($this->management())->get('/dashboard')
            ->assertOk()
            ->assertSee(route('dashboard'), false)
            ->assertDontSee('>Home<', false)
            ->assertDontSee(route('contractors.index'), false)
            ->assertDontSee(route('contractors.change-status'), false)
            ->assertDontSee('Local Transfer')
            ->assertDontSee('Super Admin');
    }

    public function test_management_cannot_open_staff_pages(): void
    {
        $contractor = Contractor::create([
            'clab_id' => 'CLAB000001', 'registration_no' => 'CLAB-2026-00001', 'name' => 'Any Sdn. Bhd.', 'ssm_no' => '202001000001',
            'cidb_grade' => 'G3', 'cidb_expires_at' => now()->addYear(), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'Ahmad Faizal', 'phone' => '012-345 6789', 'workers' => 0, 'status' => 'active',
            'membership_status' => 'active', 'membership_expires_at' => now()->addYear(), 'registered_at' => '2026-01-01',
        ]);
        $this->actingAs($this->management());

        foreach ([route('contractors.index'), route('contractors.change-status'), route('contractors.dashboard'), route('labour.dashboard'),
            route('contractors.workers', $contractor), route('contractors.special-passes.create', $contractor)] as $url) {
            $this->get($url)->assertForbidden();
        }

        // Contractor details opens, view only (found through search).
        $this->get(route('contractors.show', $contractor))->assertOk()->assertSee('View only');

        // Account pages stay open to everyone.
        $this->get(route('profile'))->assertOk();
        $this->get(route('settings'))->assertOk();
    }

    public function test_management_visiting_home_is_sent_to_dashboard(): void
    {
        $this->actingAs($this->management())->get('/home')->assertRedirect(route('dashboard'));
    }

    public function test_staff_see_home_without_super_admin_menu(): void
    {
        $this->actingAs($this->staff())->get('/home')
            ->assertOk()
            ->assertSee('Quick access')
            ->assertDontSee('Super Admin')
            ->assertDontSee('Activity Logs')
            ->assertDontSee('Configuration')
            ->assertDontSee(route('dashboard'), false)
            ->assertSee(route('contractors.index'), false);
    }

    public function test_staff_cannot_open_dashboard(): void
    {
        $this->actingAs($this->staff())->get('/dashboard')->assertForbidden();
    }

    public function test_super_admin_sees_everything(): void
    {
        $admin = User::factory()->create(['name' => 'Redzuan', 'role' => User::ROLE_SUPER_ADMIN]);
        $this->assertTrue($admin->isSuperAdmin());
        $this->assertFalse($admin->isManagement());
        $this->assertSame('home', $admin->homeRoute());

        $this->actingAs($admin)->get('/home')
            ->assertOk()
            ->assertSee(route('dashboard'), false)
            ->assertSee(route('contractors.index'), false)
            ->assertSee('Super Admin')
            ->assertSee('Activity Logs');

        $this->get('/dashboard')->assertOk();
        $this->get(route('contractors.index'))->assertOk();
        $this->get(route('contractors.change-status'))->assertOk();
    }

    public function test_dashboard_links_each_contractor_to_its_details_page(): void
    {
        $contractor = Contractor::create([
            'clab_id' => 'CLAB000001', 'registration_no' => 'CLAB-2026-00001', 'name' => 'Linked Bina Sdn. Bhd.', 'ssm_no' => '202001000001',
            'cidb_grade' => 'G3', 'cidb_expires_at' => now()->addYear(), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'Ahmad Faizal', 'phone' => '012-345 6789', 'workers' => 0, 'status' => 'active',
            'membership_status' => 'active', 'membership_expires_at' => now()->addYear(), 'registered_at' => '2026-01-01',
        ]);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]))->get('/dashboard')
            ->assertSee('Linked Bina Sdn. Bhd.')
            ->assertSee(route('contractors.show', $contractor), false);

        $this->actingAs($this->management())->get('/dashboard')
            ->assertSee('Linked Bina Sdn. Bhd.')
            ->assertSee(route('contractors.show', $contractor), false) // view only
            ->assertDontSee('Super Admin');
    }
}
