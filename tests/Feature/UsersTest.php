<?php

namespace Tests\Feature;

use App\Livewire\Auth\Login;
use App\Livewire\Auth\SetPassword;
use App\Livewire\GlobalSearch;
use App\Livewire\Users\AccessOverview;
use App\Livewire\Users\Form;
use App\Livewire\Users\Index;
use App\Models\Contractor;
use App\Models\User;
use App\Notifications\SetPasswordLink;
use App\Support\Menu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/** Super Admin > Users: adding users (with an emailed link to set a password), their access, deactivating and deleting. */
class UsersTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_SUPER_ADMIN, 'modules' => null]);
    }

    private function staff(array $modules = ['labour'], string $menuLayout = 'sidebar'): User
    {
        return User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => $modules, 'menu_layout' => $menuLayout, 'password' => 'password']);
    }

    private function contractor(): Contractor
    {
        return Contractor::create([
            'clab_id' => 'CLAB000001', 'registration_no' => 'R1', 'name' => 'Bina Jaya Sdn. Bhd.', 'ssm_no' => 'S1', 'cidb_grade' => 'G5',
            'cidb_expires_at' => today()->addYears(2), 'state' => 'Selangor', 'hq_city' => 'Shah Alam', 'pic_name' => 'PIC', 'phone' => '012',
            'workers' => 0, 'status' => 'active', 'registered_at' => today()->subYears(3), 'membership_status' => 'active', 'membership_expires_at' => today()->addYear(),
        ]);
    }

    public function test_only_super_admin_manage_users(): void
    {
        $this->actingAs($this->superAdmin())->get(route('users.index'))->assertOk()->assertSee('Add user');

        foreach ([$this->staff(array_keys(User::MODULES)), User::factory()->create(['role' => User::ROLE_MANAGEMENT, 'modules' => null])] as $user) {
            $this->actingAs($user)->get(route('users.index'))->assertForbidden();
            $this->actingAs($user)->get(route('users.create'))->assertForbidden();
            $this->actingAs($user)->get(route('users.access'))->assertForbidden();
            Livewire::actingAs($user)->test(Index::class)->assertForbidden();
            Livewire::actingAs($user)->test(AccessOverview::class)->assertForbidden();
        }
    }

    public function test_a_new_user_is_emailed_a_link_and_sets_their_password_once(): void
    {
        Notification::fake();
        $admin = $this->superAdmin();

        $form = Livewire::actingAs($admin)->test(Form::class)
            ->set('name', '  Nur   Aisyah ')->set('email', 'Nur.Aisyah@Example.test')->set('rank', 'executive')
            ->call('submit')->assertHasErrors(['modules'])->assertSee('Tick at least one module.');

        // Ticked in any order, kept in menu order; the approval step with VDR
        $form->set('modules', ['vdr', 'labour'])->set('position', 'operation')->call('submit')->assertHasNoErrors()->assertRedirect(route('users.index'));

        $user = User::where('email', 'nur.aisyah@example.test')->sole();
        $this->assertSame(['Nur Aisyah', 'executive', ['labour', 'vdr'], 'operation'], [$user->name, $user->rank, $user->modules, $user->position]);
        $this->assertTrue($user->isInvited());

        $token = null;
        Notification::assertSentTo($user, SetPasswordLink::class, function (SetPasswordLink $link) use (&$token, $admin): bool {
            $token = $link->token;

            return $link->isNew && $link->sentBy === $admin->name;
        });

        Auth::logout();
        $this->get(route('password.set', ['token' => $token, 'email' => $user->email]))->assertOk()->assertSee('Set your password');

        $page = Livewire::withQueryParams(['email' => $user->email])->test(SetPassword::class, ['token' => $token])
            ->set('password', 'kelapa123')->set('password_confirmation', 'kelapa124')->call('save')->assertHasErrors('password')
            ->set('password_confirmation', 'kelapa123')->call('save')->assertHasNoErrors()->assertRedirect(route('home'));

        $this->assertTrue(Auth::user()->is($user));
        $this->assertFalse($user->fresh()->isInvited());

        // Once only
        Auth::logout();
        Livewire::withQueryParams(['email' => $user->email])->test(SetPassword::class, ['token' => $token])
            ->set('password', 'durian456')->set('password_confirmation', 'durian456')->call('save')
            ->assertHasErrors('password')->assertSee('This link has expired or has already been used.');
        $this->assertTrue(Auth::attempt(['email' => $user->email, 'password' => 'kelapa123']));
    }

    public function test_the_approval_step_is_kept_only_with_vdr_or_renewal_and_modules_only_for_staff_and_management(): void
    {
        $admin = $this->superAdmin();
        $user = $this->staff(['vdr']);
        $user->update(['position' => 'finance']);

        Livewire::actingAs($admin)->test(Form::class, ['user' => $user])
            ->assertSet('position', 'finance')->set('modules', ['contractor'])->call('submit')->assertHasNoErrors();
        $this->assertSame([['contractor'], null], [$user->fresh()->modules, $user->fresh()->position]);

        // Management keep the modules ticked and their approval step, as staff do, and may have the Dashboard alone
        Livewire::actingAs($admin)->test(Form::class, ['user' => $user])->set('role', User::ROLE_MANAGEMENT)
            ->set('modules', ['vdr'])->set('position', 'finance')->call('submit')->assertHasNoErrors();
        $this->assertSame([User::ROLE_MANAGEMENT, ['vdr'], 'finance'], [$user->fresh()->role, $user->fresh()->modules, $user->fresh()->position]);
        $this->assertSame([$user->id], User::inPosition('finance', 'vdr')->pluck('id')->all());
        Livewire::actingAs($admin)->test(Form::class, ['user' => $user->fresh()])->set('modules', [])->call('submit')->assertHasNoErrors();
        $this->assertSame([[], null], [$user->fresh()->modules, $user->fresh()->position]);

        // Super Admin open every module: none are kept
        Livewire::actingAs($admin)->test(Form::class, ['user' => $user])->set('role', User::ROLE_SUPER_ADMIN)->call('submit')->assertHasNoErrors();
        $this->assertNull($user->fresh()->modules);
    }

    public function test_the_form_shows_the_approval_step_in_each_chain_of_the_modules_ticked(): void
    {
        Livewire::actingAs($this->superAdmin())->test(Form::class)
            ->set('modules', ['vdr', 'renewal'])->set('position', 'operation')
            ->assertSee('VDR: step 1 of 5, Receive')->assertSee('Renewal: step 1 of 4, Mark as processed')
            ->set('position', 'operation_assistant')
            ->assertSee('VDR: step 2 of 5, Mark as processed')->assertSee('Renewal: no step for Operation Assistant')
            ->set('modules', ['renewal'])->assertDontSee('VDR: ')
            ->set('modules', ['local-transfer'])->set('position', 'hou_operation')->assertSee('Local Transfer: step 1 of 2, Verify')
            ->set('position', 'operation')->assertSee('Local Transfer: no step for Operation');
    }

    public function test_super_admins_are_alerted_when_no_ones_position_is_ceo_to_decide_approval_requests(): void
    {
        $admin = $this->superAdmin();
        $ceo = User::factory()->ceo()->create();
        $ceoAlerts = fn (): int => $admin->notifications()->where('data->title', "No one's position is CEO")->count();

        $this->artisan('skim:alerts')->assertSuccessful();
        $this->assertSame(0, $ceoAlerts());

        // Deactivating the only CEO: told at once, in notifications rather than on the list
        Livewire::actingAs($admin)->test(Index::class)->call('deactivate', $ceo->id)->assertDontSee("No one's position is CEO");
        $this->assertSame(1, $ceoAlerts());
        $this->artisan('skim:alerts')->assertSuccessful(); // same day: nothing new
        $this->assertSame(1, $ceoAlerts());

        $this->travel(1)->days();
        $this->artisan('skim:alerts')->assertSuccessful();
        $this->assertSame(2, $ceoAlerts());
    }

    public function test_staff_open_only_their_modules_by_menu_search_and_link(): void
    {
        $contractor = $this->contractor();
        $staff = $this->staff(['labour']);

        $this->actingAs($staff)->get(route('labour.workers'))->assertOk()
            ->assertSee(route('labour.dashboard'))->assertDontSee(route('vdr.dashboard'))->assertDontSee(route('contractors.index'));
        $this->actingAs($staff)->get(route('vdr.workorders.index'))->assertForbidden();
        $this->actingAs($staff)->get(route('contractors.show', $contractor))->assertForbidden();

        // Report is everyone's: each report in it is for one module
        $this->assertSame(['labour', 'report'], array_column(collect(Menu::boxes($staff)['sections'])->pluck('items')->flatten(1)->all(), 'key'));

        $search = Livewire::actingAs($staff)->test(GlobalSearch::class)->set('query', 'Bina')->instance()->groups();
        $this->assertNotContains('contractors', array_column($search, 'key'));

        // Management too: only the modules ticked
        $management = User::factory()->create(['role' => User::ROLE_MANAGEMENT, 'modules' => ['labour']]);
        $this->actingAs($management)->get(route('contractors.show', $contractor))->assertForbidden();
        $this->actingAs($management)->get(route('labour.workers'))->assertOk();
        $this->assertSame(['dashboard', 'labour', 'report'], array_column(collect(Menu::boxes($management)['sections'])->pluck('items')->flatten(1)->all(), 'key'));
    }

    public function test_a_deactivated_user_is_signed_out_and_cannot_sign_in_until_reactivated(): void
    {
        $admin = $this->superAdmin();
        $staff = $this->staff();
        Livewire::actingAs($admin)->test(Index::class)->call('deactivate', $admin->id)->assertForbidden();

        Livewire::actingAs($admin)->test(Index::class)->call('deactivate', $staff->id);
        $this->assertTrue($staff->fresh()->isDeactivated());

        Auth::logout();
        Livewire::test(Login::class)->set('email', $staff->email)->set('password', 'password')->call('login')
            ->assertHasErrors('email')->assertSee('This account is deactivated.');
        $this->assertGuest();

        Livewire::actingAs($admin)->test(Index::class)->call('reactivate', $staff->id);
        Auth::logout();
        Livewire::test(Login::class)->set('email', $staff->email)->set('password', 'password')->call('login')->assertRedirect(route('home'));

        // Signed in when deactivated: signed out on the next page
        Livewire::actingAs($admin)->test(Index::class)->call('deactivate', $staff->id);
        $this->actingAs($staff->fresh())->get(route('labour.workers'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_only_a_user_who_has_done_nothing_is_deleted(): void
    {
        $admin = $this->superAdmin();
        [$worked, $unused] = [$this->staff(), $this->staff()];
        DB::table('approval_requests')->insert(['subject_type' => 'leave', 'subject_id' => 1, 'requested_by' => $worked->id, 'requested_at' => now()]);

        Livewire::actingAs($admin)->test(Index::class)
            ->call('delete', $worked->id)->call('delete', $unused->id)->call('delete', $admin->id)->assertForbidden();

        $this->assertModelExists($worked);
        $this->assertModelMissing($unused);
    }

    public function test_super_admin_cannot_change_their_own_role_or_modules(): void
    {
        $admin = $this->superAdmin();

        Livewire::actingAs($admin)->test(Form::class, ['user' => $admin])
            ->set('name', 'Redzuan Ali')->set('role', User::ROLE_STAFF)->set('modules', ['labour'])->call('submit')->assertHasNoErrors();

        $this->assertSame(['Redzuan Ali', User::ROLE_SUPER_ADMIN], [$admin->fresh()->name, $admin->fresh()->role]);
    }

    public function test_a_new_link_is_emailed_to_a_user_who_forgot_but_not_to_a_deactivated_one(): void
    {
        Notification::fake();
        $admin = $this->superAdmin();
        [$active, $deactivated] = [$this->staff(), $this->staff()];
        $deactivated->update(['deactivated_at' => now()]);

        Livewire::actingAs($admin)->test(Index::class)->call('sendLink', $active->id)->call('sendLink', $deactivated->id);

        Notification::assertSentTo($active, SetPasswordLink::class, fn (SetPasswordLink $link): bool => ! $link->isNew);
        Notification::assertNotSentTo($deactivated, SetPasswordLink::class);
    }

    public function test_deactivating_shows_the_steps_the_user_holds_and_tells_super_admins_of_a_step_left_with_no_one(): void
    {
        $admin = $this->superAdmin();
        $hou = User::factory()->create(['name' => 'Aida Kamaruddin', 'position' => 'hou_operation']);
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        User::factory()->create(['name' => 'Chong Mei Ling', 'position' => 'hou_operation', 'view_only_modules' => ['local-transfer']]);

        // View only holds no step: Chong carries on with HOU Operation's VDR and Renewal steps, not Local Transfer's.
        $list = Livewire::actingAs($admin)->test(Index::class)
            ->assertDontSee('No one holds')
            ->call('confirmDeactivate', $hou->id)
            ->assertSee('Only they hold Local Transfer: HOU Operation (Verify)')->assertSee('Also held by Chong Mei Ling, who carries on with it.')
            ->call('confirmDeactivate', $ceo->id)->assertSee('They&#039;re the only CEO', false);

        // Operation, Operation Assistant and Finance hold none of their 5 steps; without Aida, Local Transfer's goes too.
        $list->call('deactivate', $hou->id)->assertDontSee('No one holds');
        $this->assertTrue($hou->fresh()->isDeactivated());
        $alert = $admin->notifications()->sole()->data;
        $this->assertSame(['No one holds 6 approval steps', route('users.index')], [$alert['title'], $alert['url']]);
        $this->assertStringContainsString('Local Transfer: HOU Operation (Verify); ', $alert['text']);
    }

    public function test_super_admins_are_alerted_each_morning_to_approval_steps_no_one_holds_and_again_when_they_change(): void
    {
        $admin = $this->superAdmin();
        User::factory()->ceo()->create();
        $hou = User::factory()->create(['position' => 'hou_operation']);

        $this->artisan('skim:alerts')->assertSuccessful();
        $this->artisan('skim:alerts')->assertSuccessful(); // same day, same steps: nothing new
        $this->assertSame(['No one holds 5 approval steps'], $admin->notifications()->get()->pluck('data.title')->all());
        $this->assertSame(0, $hou->notifications()->count());

        // Saving a user that leaves more steps with no one: told at once, the same day
        Livewire::actingAs($admin)->test(Form::class, ['user' => $hou])->set('position', '')->call('submit')->assertHasNoErrors();
        $this->assertEqualsCanonicalizing(['No one holds 5 approval steps', 'No one holds 8 approval steps'], $admin->notifications()->get()->pluck('data.title')->all());

        // Every step held: nothing
        foreach (array_keys(User::POSITIONS) as $position) {
            User::factory()->create(['position' => $position]);
        }
        $this->travel(1)->days();
        $this->artisan('skim:alerts')->assertSuccessful();
        $this->assertSame(2, $admin->notifications()->count());
    }

    public function test_access_is_copied_from_a_colleague_but_not_their_position(): void
    {
        $admin = $this->superAdmin();
        $colleague = User::factory()->create([
            'name' => 'Lim Siew Peng', 'rank' => 'manager', 'modules' => ['vdr', 'renewal'], 'view_only_modules' => ['renewal'], 'position' => 'operation',
        ]);
        User::factory()->create(['name' => 'Gone Already', 'deactivated_at' => now()]);

        Livewire::actingAs($admin)->test(Form::class)
            ->assertSee('Lim Siew Peng')->assertDontSee('Gone Already')
            ->set('copyFrom', (string) $colleague->id)
            ->assertSet('role', User::ROLE_STAFF)->assertSet('modules', ['vdr', 'renewal'])->assertSet('viewOnly', ['renewal'])
            ->assertSet('position', 'operation')->assertSet('rank', '')->assertSet('copyFrom', '')
            ->assertSee('Copied from Lim Siew Peng. Check it, then add the user.');

        // Not their own: Super Admin can't change their own access
        Livewire::actingAs($admin)->test(Form::class, ['user' => $admin])->set('copyFrom', (string) $colleague->id)->assertForbidden();
    }

    public function test_an_account_deactivates_itself_the_day_after_its_access_ends_and_super_admins_are_told(): void
    {
        $admin = $this->superAdmin();
        $auditor = User::factory()->create(['name' => 'Nur Aisyah']);
        $intern = User::factory()->create(['name' => 'Faizal Rahim', 'access_until' => today()->addDay()]);

        $form = Livewire::actingAs($admin)->test(Form::class, ['user' => $auditor]);
        $form->set('accessUntil', today()->subDay()->toDateString())->call('submit')->assertHasErrors(['accessUntil' => 'Pick today or a later day.']);
        // Cleared with the date picker's x, which sends null along with the save, as the browser does: no end
        $form->set('accessUntil', today()->toDateString())->call('submit')
            ->update(calls: [['method' => 'submit', 'params' => [], 'path' => '']], updates: ['accessUntil' => null])->assertHasNoErrors();
        $this->assertNull($auditor->fresh()->access_until);

        $form->set('accessUntil', today()->toDateString())->call('submit')->assertHasNoErrors();
        $this->assertTrue($auditor->fresh()->access_until->isToday());
        Livewire::actingAs($admin)->test(Index::class)->assertSee('Until '.today()->format('d M Y'));

        // Still signed in past midnight: their next page signs them out, and deactivates them
        $this->travel(1)->days();
        $this->actingAs($auditor->fresh())->get(route('home'))->assertRedirect(route('login'))->assertSessionHas('status', 'Your access to SKIM has ended. Ask a Super Admin if you need it longer.');
        $this->assertTrue($auditor->fresh()->isDeactivated());
        $this->assertSame("Nur Aisyah's access ended", $admin->notifications()->where('data->key', 'like', 'access-ended:%')->sole()->data['title']);

        // The night's job deactivates the rest; signing in after is refused, and said why
        $this->travel(1)->days();
        $this->artisan('skim:end-access')->expectsOutput('Deactivated 1 user.')->assertSuccessful();
        $this->assertTrue($intern->fresh()->isDeactivated());
        Auth::forgetGuards();
        Livewire::test(Login::class)->set('email', $intern->email)->set('password', 'password')->call('login')
            ->assertHasErrors(['email' => "This account's access ended on ".$intern->access_until->format('d M Y').'. Ask a Super Admin if you need it longer.']);
        $this->assertGuest();

        // Reactivated, they have no end date until a new one is set
        Livewire::actingAs($admin)->test(Index::class)->call('reactivate', $intern->id);
        $this->assertSame([null, null], [$intern->fresh()->deactivated_at, $intern->fresh()->access_until]);
    }

    public function test_the_access_overview_shows_what_each_user_can_do_in_each_module_and_exports_it(): void
    {
        $admin = $this->superAdmin();
        $staff = User::factory()->create(['name' => 'Aida Kamaruddin', 'modules' => ['labour', 'vdr'], 'view_only_modules' => ['vdr']]);
        $management = User::factory()->create(['name' => 'Datuk Hamid', 'role' => User::ROLE_MANAGEMENT, 'modules' => ['contractor']]);
        User::factory()->create(['name' => 'Gone Already', 'deactivated_at' => now()]);

        $page = Livewire::actingAs($admin)->test(AccessOverview::class)->assertSee('Aida Kamaruddin')->assertDontSee('Gone Already');
        $access = fn (User $user) => array_map(fn (string $column) => $page->instance()->access($user, $column), ['dashboard', 'contractor', 'labour', 'vdr', 'super-admin']);
        $this->assertSame(['–', '–', 'Full', 'View only', '–'], $access($staff));
        $this->assertSame(['Yes', 'Full', '–', '–', '–'], $access($management));
        $this->assertSame(['Yes', 'Full', 'Full', 'Full', 'Yes'], $access($admin));
        $page->set('withDeactivated', true)->assertSee('Gone Already');

        ob_start();
        $page->set('withDeactivated', false)->set('role', User::ROLE_STAFF)->instance()->export()->sendContent();
        $rows = array_map(fn (string $line) => str_getcsv($line, escape: ''), array_filter(explode("\n", substr(ob_get_clean(), 3)))); // after the UTF-8 mark for Excel
        $this->assertSame(['Name', 'Email', 'Position', 'Role', 'Dashboard', 'Contractor', 'Labour'], array_slice(array_values($rows)[0], 0, 7));
        $this->assertSame(['Aida Kamaruddin', 'Staff', '–', '–', 'Full', 'View only'], array_values(array_intersect_key(array_values($rows)[1], array_flip([0, 3, 4, 5, 6, 8]))));
        $this->assertCount(2, $rows);
    }
}
