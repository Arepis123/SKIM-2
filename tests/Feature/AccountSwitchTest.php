<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountSwitchTest extends TestCase
{
    use RefreshDatabase;

    private User $redzuan;

    private User $management;

    protected function setUp(): void
    {
        parent::setUp();

        $this->redzuan = User::factory()->create(['name' => 'Redzuan', 'email' => 'test@example.com']);
        $this->management = User::factory()->create(['name' => 'Management', 'email' => 'management@example.com', 'role' => User::ROLE_MANAGEMENT]);
    }

    public function test_header_lists_both_linked_accounts(): void
    {
        $this->actingAs($this->redzuan)
            ->get('/home')
            ->assertOk()
            ->assertSee('Switch account')
            ->assertSee('Management')
            ->assertSee(route('accounts.switch', $this->management), false)
            ->assertDontSee('Add another account');
    }

    public function test_the_second_ceo_is_listed_after_management_with_their_rank_and_can_be_switched_to(): void
    {
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid', 'email' => 'ceo@example.com']);

        $this->actingAs($this->redzuan)->get('/home')->assertOk()
            ->assertSeeInOrder(['Switch account', 'Management', 'Datuk Hamid · CEO']);

        $this->post(route('accounts.switch', $ceo))->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($ceo);
    }

    public function test_can_switch_between_linked_accounts(): void
    {
        $this->actingAs($this->redzuan)
            ->post(route('accounts.switch', $this->management))
            ->assertRedirect(route('dashboard')); // Management lands on Dashboard
        $this->assertAuthenticatedAs($this->management);

        $this->post(route('accounts.switch', $this->redzuan))->assertRedirect(route('home')); // staff land on Home
        $this->assertAuthenticatedAs($this->redzuan);
    }

    public function test_cannot_switch_to_an_unlinked_account(): void
    {
        $stranger = User::factory()->create();

        $this->actingAs($this->redzuan)
            ->post(route('accounts.switch', $stranger))
            ->assertForbidden();

        $this->assertAuthenticatedAs($this->redzuan);
    }

    public function test_guests_cannot_switch(): void
    {
        $this->post(route('accounts.switch', $this->management))->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
