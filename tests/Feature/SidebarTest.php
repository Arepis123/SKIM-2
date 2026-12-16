<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The sidebar's groups (Contractor, Labour…) stay as the user left them, from the cookie written in the browser. */
class SidebarTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, bool> each group's key and whether it is rendered open */
    private function menuGroups(string $html): array
    {
        preg_match_all('/<ui-disclosure\s[^>]*data-menu-group="([\w-]+)"[^>]*>/', $html, $found, PREG_SET_ORDER);

        return collect($found)->mapWithKeys(fn (array $tag): array => [$tag[1] => (bool) preg_match('/\sopen[\s>]/', $tag[0])])->all();
    }

    public function test_groups_closed_on_this_device_stay_closed_on_every_page_and_the_rest_stay_open(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['contractor', 'labour', 'vdr']]);

        $this->assertSame(['contractor' => true, 'labour' => true, 'vdr' => true], $this->menuGroups($this->actingAs($user)->get('/contractors')->assertOk()->getContent()));

        foreach (['/contractors', '/settings'] as $page) {
            $html = $this->actingAs($user)->withUnencryptedCookie('skim_sidebar_closed', 'labour,vdr,unknown')->get($page)->assertOk()->getContent();
            $this->assertSame(['contractor' => true, 'labour' => false, 'vdr' => false], $this->menuGroups($html));
        }
    }
}
