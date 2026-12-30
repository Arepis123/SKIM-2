<?php

namespace Tests\Feature;

use App\Livewire\Auth\Login;
use App\Models\Contractor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Livewire\Livewire;
use Tests\TestCase;

class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    /** @param  list<string>|null  $modules  those Super Admin ticked: none yet by default */
    private function management(?array $modules = null): User
    {
        return User::factory()->create(['name' => 'Management', 'role' => User::ROLE_MANAGEMENT, 'modules' => $modules, 'password' => 'password']);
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

    public function test_remember_me_keeps_staff_signed_in_for_seven_days(): void
    {
        $this->freezeTime();
        $user = $this->staff();

        Livewire::test(Login::class)
            ->set('email', $user->email)->set('password', 'password')->set('remember', true)
            ->call('login');

        $cookie = Cookie::queued(Auth::guard()->getRecallerName());
        $this->assertSame(now()->addDays(7)->getTimestamp(), $cookie->getExpiresTime());
    }

    public function test_management_have_the_dashboard_and_home_in_the_menu_with_only_the_modules_ticked(): void
    {
        $this->actingAs($this->management())->get('/dashboard')
            ->assertOk()
            ->assertSee(route('dashboard'), false)
            ->assertSee(route('home'), false)
            ->assertDontSee(route('contractors.index'), false)
            ->assertDontSee('Local Transfer')
            ->assertDontSee('Super Admin');

        $this->actingAs($this->management(['contractor']))->get('/dashboard')
            ->assertSee(route('dashboard'), false)
            ->assertSee(route('contractors.index'), false)
            ->assertSee(route('contractors.change-status'), false)
            ->assertDontSee(route('labour.workers'), false)
            ->assertDontSee('Super Admin');
    }

    public function test_management_open_only_the_modules_ticked_and_use_them_as_staff_do(): void
    {
        $contractor = Contractor::create([
            'clab_id' => 'CLAB000001', 'registration_no' => 'CLAB-2026-00001', 'name' => 'Any Sdn. Bhd.', 'ssm_no' => '202001000001',
            'cidb_grade' => 'G3', 'cidb_expires_at' => now()->addYear(), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'Ahmad Faizal', 'phone' => '012-345 6789', 'workers' => 0, 'status' => 'active',
            'membership_status' => 'active', 'membership_expires_at' => now()->addYear(), 'registered_at' => '2026-01-01',
        ]);
        $contractorPages = [route('contractors.index'), route('contractors.change-status'), route('contractors.dashboard'),
            route('contractors.workers', $contractor), route('contractors.special-passes.create', $contractor), route('contractors.show', $contractor)];

        // None ticked yet: the Dashboard, Home and their account.
        $this->actingAs($this->management());
        foreach ([...$contractorPages, route('labour.dashboard')] as $url) {
            $this->get($url)->assertForbidden();
        }
        foreach (['/dashboard', '/home', route('profile'), route('settings')] as $url) {
            $this->get($url)->assertOk();
        }

        // Contractor ticked: its pages, in full, as staff have them; the rest stay closed.
        $this->actingAs($this->management(['contractor']));
        foreach ($contractorPages as $url) {
            $this->get($url)->assertOk();
        }
        $this->get(route('labour.dashboard'))->assertForbidden();
    }

    public function test_staff_see_home_without_super_admin_menu(): void
    {
        $this->actingAs($this->staff())->get('/home')
            ->assertOk()
            ->assertSee('Waiting for you')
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

        // Management link to it only if they open Contractor
        $this->actingAs($this->management())->get('/dashboard')
            ->assertSee('Linked Bina Sdn. Bhd.')
            ->assertDontSee(route('contractors.show', $contractor), false)
            ->assertDontSee('Super Admin');
        $this->actingAs($this->management(['contractor']))->get('/dashboard')
            ->assertSee(route('contractors.show', $contractor), false);
    }
}
