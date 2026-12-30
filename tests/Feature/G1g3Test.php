<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** G1G3: not built yet, so its menu item opens the "page not found" screen. */
class G1g3Test extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['sidebar'])]
    #[TestWith(['boxes'])]
    public function test_the_menu_opens_a_page_that_says_g1g3_is_not_ready_with_a_link_home(string $menuLayout): void
    {
        $user = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['g1g3'], 'menu_layout' => $menuLayout]);

        $this->actingAs($user)->get(route('home'))->assertOk()->assertSee('href="'.route('g1g3.index').'"', false);

        $this->actingAs($user)->get(route('g1g3.index'))->assertOk()
            ->assertSee('Error 404: Page not found')
            ->assertSee('G1G3 is not ready yet')
            ->assertSeeInOrder(['href="'.route('home').'" wire:navigate class="crt-link"', 'Take me home'], false);
    }

    public function test_staff_without_the_module_are_refused(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['labour']]);

        $this->actingAs($user)->get(route('g1g3.index'))->assertForbidden();
    }
}
