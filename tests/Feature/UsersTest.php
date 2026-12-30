<?php

namespace Tests\Feature;

use App\Livewire\Auth\Login;
use App\Livewire\Auth\SetPassword;
use App\Livewire\GlobalSearch;
use App\Livewire\Users\AccessOverview;
use App\Livewire\Users\Form;
use App\Livewire\Users\Index;
use App\Models\ApprovalDelegation;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\Contractor;
use App\Models\User;
use App\Notifications\SetPasswordLink;
use App\Support\Menu;
use App\Support\StatusLists;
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

        // Ticked in any order, kept in menu order
        $form->set('modules', ['renewal', 'labour'])->call('submit')->assertHasNoErrors()->assertRedirect(route('users.index'));

        $user = User::where('email', 'nur.aisyah@example.test')->sole();
        $this->assertSame(['Nur Aisyah', 'executive', ['labour', 'renewal']], [$user->name, $user->rank, $user->modules]);
        $this->assertTrue($user->isInvited());

        $token = null;
        Notification::assertSentTo($user, SetPasswordLink::class, function (SetPasswordLink $link) use (&$token, $admin): bool {
            $token = $link->token;

            return $link->isNew && $link->sentBy === $admin->name;
        });

        Auth::logout();
        $this->get(route('password.set', ['token' => $token, 'email' => $user->email]))->assertOk()->assertSee('Set Your Password');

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

    public function test_modules_are_kept_only_for_staff_and_management(): void
    {
        $admin = $this->superAdmin();
        $user = $this->staff(['renewal']);

        // Management keep the modules ticked, as staff do, and may have the Dashboard alone
        Livewire::actingAs($admin)->test(Form::class, ['user' => $user])->set('role', User::ROLE_MANAGEMENT)->call('submit')->assertHasNoErrors();
        $this->assertSame([User::ROLE_MANAGEMENT, ['renewal']], [$user->fresh()->role, $user->fresh()->modules]);
        Livewire::actingAs($admin)->test(Form::class, ['user' => $user->fresh()])->set('modules', [])->call('submit')->assertHasNoErrors();
        $this->assertSame([], $user->fresh()->modules);

        // Super Admin open every module: none are kept
        Livewire::actingAs($admin)->test(Form::class, ['user' => $user->fresh()])->set('role', User::ROLE_SUPER_ADMIN)->call('submit')->assertHasNoErrors();
        $this->assertNull($user->fresh()->modules);
    }

    public function test_users_shows_the_steps_each_user_approves_and_the_status_lists_they_are_on(): void
    {
        $admin = $this->superAdmin();
        $officer = $this->onStatusList($this->staff(['vdr', 'renewal']), 'vdr.received', 'payment.mark_paid');
        foreach (['permit_renewal', 'outsource_renewal'] as $type) {
            $this->nameApprover($type, $officer, 'finance_verified');
        }

        Livewire::actingAs($admin)->test(Form::class, ['user' => $officer])
            ->assertDontSee('Approval step')
            ->assertSeeInOrder(['Approves', 'Verified by Finance: PLKS renewal, Outsource renewal', 'Status lists', 'Received by Operation: VDR batch', 'Mark as paid: Renewal payment request']);
        Livewire::actingAs($admin)->test(Form::class, ['user' => $this->staff(['vdr'])])->assertSeeInOrder(['Approves', 'None', 'Status lists', 'None'])->assertDontSee('Stand-ins');
        // A Super Admin can decide and tick everything: only what they are named for is listed
        Livewire::actingAs($admin)->test(Form::class, ['user' => $admin])->assertDontSee('Approvals and status lists');
        Livewire::actingAs($admin)->test(Index::class)->assertSeeInOrder(['Approves', $officer->name]);
    }

    public function test_skim_has_one_ceo_and_no_one_else_is_given_the_position_or_signed_in_again_as_one(): void
    {
        $admin = $this->superAdmin();
        $hamid = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $manager = User::factory()->create(['role' => User::ROLE_MANAGEMENT, 'rank' => 'general_manager']);
        $secondCeo = "Datuk Hamid's position is CEO. SKIM has one CEO: change theirs first.";

        Livewire::actingAs($admin)->test(Form::class)
            ->set('name', 'Puan Siti')->set('email', 'siti@example.test')->set('role', User::ROLE_MANAGEMENT)->set('rank', 'ceo')
            ->call('submit')->assertHasErrors('rank')->assertSee($secondCeo);
        Livewire::actingAs($admin)->test(Form::class, ['user' => $manager])->set('rank', 'ceo')->call('submit')->assertHasErrors('rank');
        Livewire::actingAs($admin)->test(Form::class, ['user' => $hamid])->set('name', 'Datuk Hamid Ali')->call('submit')->assertHasNoErrors();
        $this->assertSame(['general_manager', ['Datuk Hamid Ali']], [$manager->fresh()->rank, User::approvers()->pluck('name')->all()]);

        // A former CEO, deactivated, can't sign in again as CEO while there is one; once there isn't, they can
        $former = User::factory()->ceo()->create(['name' => 'Tan Sri Ahmad', 'deactivated_at' => now()]);
        Livewire::actingAs($admin)->test(Index::class)->call('reactivate', $former->id);
        $this->assertTrue($former->fresh()->isDeactivated());
        $hamid->update(['rank' => 'general_manager']);
        Livewire::actingAs($admin)->test(Index::class)->call('reactivate', $former->id);
        $this->assertSame(['Tan Sri Ahmad'], User::approvers()->pluck('name')->all());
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

    public function test_deactivating_shows_the_steps_the_user_approves_and_tells_super_admins_of_a_step_left_with_no_one(): void
    {
        $admin = $this->superAdmin();
        $aida = User::factory()->create(['name' => 'Aida Kamaruddin']);
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $this->nameApprover('local_transfer', $aida, 'hou_verified');
        $this->nameApprover('permit_renewal', $aida, 'hou_verified');
        ApprovalFlowStep::whereNull('approver_id')->update(['approver_id' => $ceo->id]);

        $list = Livewire::actingAs($admin)->test(Index::class)
            ->call('confirmDeactivate', $aida->id)
            ->assertSee('They approve 2 steps')->assertSee('Local transfer: Verified by HOU Operation')->assertSee('PLKS renewal: Verified by HOU Operation')
            ->call('confirmDeactivate', $ceo->id)->assertSee('PLKS renewal: Approved by CEO');

        $list->call('deactivate', $aida->id);
        $this->assertTrue($aida->fresh()->isDeactivated());
        $alert = $admin->notifications()->where('data->title', '2 approval steps have no one to decide them')->sole()->data;
        $this->assertSame(route('configuration', 'approval-steps'), $alert['url']);
        $this->assertStringContainsString('PLKS renewal: Verified by HOU Operation (', $alert['text']);
    }

    public function test_super_admins_are_alerted_each_morning_to_steps_and_lists_with_no_one_and_again_when_they_change(): void
    {
        $admin = $this->superAdmin();
        $ceo = User::factory()->ceo()->create();
        $hou = $this->nameApprover('permit_renewal', User::factory()->create(), 'hou_verified');
        ApprovalFlowStep::whereNull('approver_id')->whereNot('legacy_key', 'checked')->update(['approver_id' => $ceo->id]);
        $titles = fn (): array => $admin->notifications()->get()->pluck('data.title')->all();

        $this->artisan('skim:alerts')->assertSuccessful();
        $this->artisan('skim:alerts')->assertSuccessful(); // same day, same steps: nothing new
        $this->assertEqualsCanonicalizing(['An approval step has no one to decide it', '10 status lists have no one on them'], $titles());
        $this->assertSame(0, $hou->notifications()->count());
        $lists = $admin->notifications()->get()->firstWhere('data.url', route('configuration', 'status-lists'))->data;
        $this->assertStringContainsString('VDR batch: Received by Operation; ', $lists['text']);

        // Saving a user that leaves more steps with no one: told at once, the same day
        Livewire::actingAs($admin)->test(Form::class, ['user' => $hou])->set('modules', ['labour'])->call('submit', true)->assertHasNoErrors();
        $this->assertEqualsCanonicalizing(['An approval step has no one to decide it', '10 status lists have no one on them', '2 approval steps have no one to decide them'], $titles());

        // Every step with an approver and someone on every list: nothing
        ApprovalFlowStep::query()->update(['approver_id' => $ceo->id]);
        $this->onStatusList(User::factory()->create(), ...array_keys(StatusLists::LISTS));
        $this->travel(1)->days();
        $this->artisan('skim:alerts')->assertSuccessful();
        $this->assertSame(3, $admin->notifications()->count());
    }

    public function test_access_is_copied_from_a_colleague_but_not_their_position(): void
    {
        $admin = $this->superAdmin();
        $colleague = User::factory()->create([
            'name' => 'Lim Siew Peng', 'rank' => 'manager', 'modules' => ['vdr', 'renewal'], 'view_only_modules' => ['renewal'],
        ]);
        User::factory()->create(['name' => 'Gone Already', 'deactivated_at' => now()]);

        Livewire::actingAs($admin)->test(Form::class)
            ->assertSee('Lim Siew Peng')->assertDontSee('Gone Already')
            ->set('copyFrom', (string) $colleague->id)
            ->assertSet('role', User::ROLE_STAFF)->assertSet('modules', ['vdr', 'renewal'])->assertSet('viewOnly', ['renewal'])
            ->assertSet('rank', '')->assertSet('copyFrom', '')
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

    public function test_the_access_overview_lists_who_approves_ticks_and_stands_in_and_exports_it(): void
    {
        $chong = User::factory()->create(['name' => 'Chong Mei Ling']);
        $lim = User::factory()->create(['name' => 'Lim Siew Peng']);
        User::factory()->create(['name' => 'Eko Wijaya']);
        foreach (['vdr_batch', 'permit_renewal'] as $type) {
            $this->nameApprover($type, $chong, 'finance_verified');
        }
        $this->nameApprover('payment_fomema', $chong, 'finance_approved');
        // A step taken off the setup is no longer theirs to approve
        ApprovalFlow::ofType('payment_fomema')->steps()->sole()->update(['retired_at' => now()]);
        $this->onStatusList($lim, 'vdr.mark_done', 'renewal.mark_done', 'payment.mark_paid');
        $this->travelTo('2027-03-01 10:00');
        // Now or to come; one that is over is left out
        ApprovalDelegation::factory()->create(['approver_id' => $chong->id, 'stand_in_id' => $lim->id, 'starts_on' => '2027-03-02', 'ends_on' => '2027-03-13']);
        ApprovalDelegation::factory()->create(['approver_id' => $chong->id, 'stand_in_id' => $lim->id, 'starts_on' => '2027-02-01', 'ends_on' => '2027-02-05']);

        $page = Livewire::actingAs($this->superAdmin())->test(AccessOverview::class);
        $duties = [
            'Chong Mei Ling' => ['Verified by Finance: VDR batch, PLKS renewal', '', 'Away 02 Mar 2027 to 13 Mar 2027: Lim Siew Peng stands in'],
            'Eko Wijaya' => ['', '', ''],
            'Lim Siew Peng' => ['', 'Mark as done: VDR batch, PLKS renewal; Mark as paid: Renewal payment request', 'Stands in for Chong Mei Ling, 02 Mar 2027 to 13 Mar 2027'],
        ];
        // Those with none are only in the table of modules
        $this->assertSame(['Chong Mei Ling', 'Lim Siew Peng'], $page->instance()->usersWithDuties->pluck('name')->values()->all());
        $page->assertSeeInOrder(['Approvals and Status Lists', ...explode('; ', implode('; ', array_filter(array_merge(...array_values($duties)))))]);

        ob_start();
        $page->instance()->export()->sendContent();
        $rows = array_map(fn (string $line) => str_getcsv($line, escape: ''), array_filter(explode("\n", substr(ob_get_clean(), 3))));
        $at = array_search('Approves', $rows[0], true);
        $this->assertSame(['Approves', 'Status lists', 'Stand-ins', 'Status'], array_slice($rows[0], $at, 4));
        $this->assertSame($duties, collect($rows)->keyBy(0)->only(array_keys($duties))->map(fn (array $row) => array_slice($row, $at, 3))->all());
    }
}
