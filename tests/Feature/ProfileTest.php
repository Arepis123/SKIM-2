<?php

namespace Tests\Feature;

use App\Livewire\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_shows_user_details(): void
    {
        $user = User::factory()->create(['name' => 'Redzuan', 'email' => 'test@example.com']);

        $this->actingAs($user)->get('/profile')
            ->assertOk()
            ->assertSee('Redzuan')
            ->assertSee('test@example.com')
            ->assertSee('Upload')
            ->assertSee('Member since');
    }

    public function test_guests_cannot_view_profile(): void
    {
        $this->get('/profile')->assertRedirect(route('login'));
    }

    public function test_name_and_email_are_read_only(): void
    {
        $user = User::factory()->create(['name' => 'Redzuan', 'email' => 'test@example.com']);

        $this->actingAs($user)->get('/profile')
            ->assertOk()
            ->assertSee('Managed by your administrator.')
            ->assertDontSee('Save changes');

        // No way to change details from this page.
        $this->assertFalse(method_exists(Profile::class, 'saveDetails'));
        $this->assertFalse(property_exists(Profile::class, 'name'));
        $this->assertFalse(property_exists(Profile::class, 'email'));
    }

    public function test_user_can_upload_replace_and_remove_picture(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $component = Livewire::actingAs($user)->test(Profile::class)
            ->set('photo', UploadedFile::fake()->image('me.jpg', 400, 400))
            ->assertHasNoErrors();

        $first = $user->fresh()->avatar_path;
        $this->assertNotNull($first);
        Storage::disk('public')->assertExists($first);
        $this->assertStringContainsString('/storage/avatars/', $user->fresh()->avatarUrl());

        // Replacing deletes the old file.
        $component->set('photo', UploadedFile::fake()->image('new.png', 400, 400));
        $second = $user->fresh()->avatar_path;
        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);

        $component->call('removePhoto');
        $this->assertNull($user->fresh()->avatar_path);
        Storage::disk('public')->assertMissing($second);
    }

    public function test_picture_must_be_an_image_under_2mb(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(Profile::class)
            ->set('photo', UploadedFile::fake()->create('notes.pdf', 100, 'application/pdf'))
            ->assertHasErrors('photo');

        Livewire::actingAs($user)->test(Profile::class)
            ->set('photo', UploadedFile::fake()->image('huge.jpg')->size(3000))
            ->assertHasErrors('photo');

        $this->assertNull($user->fresh()->avatar_path);
    }
}
