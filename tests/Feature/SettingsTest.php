<?php

namespace Tests\Feature;

use App\Livewire\Settings;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_page_shows_preferences_and_notifications(): void
    {
        $this->actingAs(User::factory()->create())->get('/settings')
            ->assertOk()
            ->assertSee('Choose how you move around SKIM')
            ->assertSee('Appearance')
            ->assertSee('Text size')
            ->assertSee('Email notifications')
            ->assertSee('Security alerts');
    }

    public function test_guests_cannot_view_settings(): void
    {
        $this->get('/settings')->assertRedirect(route('login'));
    }

    public function test_header_links_to_settings(): void
    {
        $this->actingAs(User::factory()->create())->get('/home')
            ->assertSee(route('settings'), false);
    }

    public function test_new_users_get_default_notifications(): void
    {
        $user = User::factory()->create();

        $this->assertSame(User::NOTIFICATION_DEFAULTS, $user->notificationPreferences());
    }

    public function test_toggling_a_switch_saves_it(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(Settings::class)
            ->set('notifications.announcements', true)
            ->assertDispatched('settings-saved')
            ->set('notifications.reminders', false);

        $prefs = $user->fresh()->notificationPreferences();
        $this->assertTrue($prefs['announcements']);
        $this->assertFalse($prefs['reminders']);
    }

    public function test_security_alerts_cannot_be_turned_off(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(Settings::class)
            ->set('notifications.security', false)
            ->assertSet('notifications.security', true);

        $this->assertTrue($user->fresh()->notificationPreferences()['security']);
    }

    public function test_unknown_notification_keys_are_ignored(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(Settings::class)
            ->set('notifications.hacked', true);

        $this->assertArrayNotHasKey('hacked', $user->fresh()->notification_preferences);
    }

    public function test_choosing_boxes_saves_it_and_reloads_the_page(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(Settings::class)
            ->assertSet('menuLayout', 'sidebar')
            ->set('menuLayout', 'boxes')
            ->assertRedirect(route('settings'));

        $this->assertSame('boxes', $user->fresh()->menu_layout);
    }

    public function test_an_unknown_menu_layout_is_refused(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(Settings::class)
            ->set('menuLayout', 'tiles')
            ->assertHasErrors(['menuLayout' => 'in'])
            ->assertNoRedirect();

        $this->assertSame('sidebar', $user->fresh()->menu_layout);
    }

    public function test_management_choose_their_menu_too(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MANAGEMENT]);

        $this->actingAs($user)->get('/settings')
            ->assertOk()
            ->assertSee('Choose how you move around SKIM');

        Livewire::actingAs($user)->test(Settings::class)
            ->set('menuLayout', 'boxes')
            ->assertHasNoErrors()
            ->assertRedirect(route('settings'));

        $this->assertSame('boxes', $user->fresh()->menu_layout);
    }
}
