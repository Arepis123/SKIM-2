<?php

namespace Tests\Feature;

use App\Livewire\ActivityLogs\Index;
use App\Livewire\Auth\SetPassword;
use App\Livewire\Contractors\Show as ContractorShow;
use App\Livewire\Users\AccessOverview;
use App\Livewire\Users\Form;
use App\Models\ActivityLog;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\User;
use App\Models\Worker;
use App\Notifications\SystemAlert;
use App\Support\Menu;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Super Admin > Activity Logs: who added, changed, deleted, exported or downloaded what, and each user's latest on their page. */
class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_SUPER_ADMIN, 'modules' => null]);
    }

    private function staff(array $attributes = []): User
    {
        return User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['contractor'], ...$attributes]);
    }

    private function contractor(): Contractor
    {
        return Contractor::create([
            'clab_id' => 'CLAB000001', 'registration_no' => 'R1', 'name' => 'Bina Jaya Sdn. Bhd.', 'ssm_no' => 'S1', 'cidb_grade' => 'G5',
            'cidb_expires_at' => today()->addYears(2), 'state' => 'Selangor', 'hq_city' => 'Shah Alam', 'pic_name' => 'PIC', 'phone' => '012',
            'workers' => 0, 'status' => 'active', 'registered_at' => today()->subYears(3), 'membership_status' => 'active', 'membership_expires_at' => today()->addYear(),
        ]);
    }

    public function test_a_change_is_logged_with_only_the_fields_that_changed_before_and_after(): void
    {
        $contractor = $this->contractor();
        $officer = $this->staff();
        $this->actingAs($officer);

        $contractor->update(['status' => 'suspended', 'phone' => '012']);

        $log = ActivityLog::where('action', 'updated')->sole();
        $this->assertSame(
            [$officer->id, $officer->name, $contractor->getMorphClass(), $contractor->id, 'Bina Jaya Sdn. Bhd. (CLAB000001)', ['status' => ['active', 'suspended']]],
            [$log->user_id, $log->user_name, $log->subject_type, $log->subject_id, $log->subject_name, $log->fields],
        );
    }

    public function test_a_password_is_never_written_down_and_a_preference_change_is_not_logged(): void
    {
        $officer = $this->staff();
        $this->actingAs($officer);

        $officer->update(['menu_layout' => 'boxes']);
        $this->assertSame(0, ActivityLog::where('action', 'updated')->count());

        $officer->update(['password' => 'kelapa123']);
        $log = ActivityLog::where('action', 'updated')->sole();
        $this->assertSame(['password' => ['(hidden)', '(changed)']], $log->fields);
        $this->assertStringNotContainsString($officer->fresh()->password, json_encode($log->getAttributes()));
    }

    public function test_an_added_or_deleted_record_keeps_its_values_and_name(): void
    {
        $this->actingAs($this->staff());

        $contractor = $this->contractor();
        $added = ActivityLog::where('action', 'created')->where('subject_type', $contractor->getMorphClass())->sole();
        $this->assertSame([null, 'Bina Jaya Sdn. Bhd.'], $added->fields['name']);
        $this->assertArrayNotHasKey('created_at', $added->fields);

        $contractor->delete();
        $deleted = ActivityLog::where('action', 'deleted')->sole();
        $this->assertSame(['Bina Jaya Sdn. Bhd.', null], $deleted->fields['name']);
        $this->assertSame('Bina Jaya Sdn. Bhd. (CLAB000001)', $deleted->subject_name);
    }

    public function test_records_brought_in_without_recording_are_not_logged(): void
    {
        $this->actingAs($this->staff());

        $contractor = ActivityLog::withoutRecording(fn () => tap($this->contractor())->update(['status' => 'suspended']));

        $this->assertSame(0, ActivityLog::where('subject_type', $contractor->getMorphClass())->count());
    }

    public function test_what_skim_does_on_its_own_during_a_request_is_put_down_to_skim(): void
    {
        $ended = $this->staff(['access_until' => today()->subDay()]);

        $this->actingAs($ended)->get(route('home'))->assertRedirect(route('login'));

        $log = ActivityLog::where('action', 'updated')->where('subject_id', $ended->id)->sole();
        $this->assertSame([null, ActivityLog::SKIM], [$log->user_id, $log->user_name]);
        $this->assertArrayHasKey('deactivated_at', $log->fields);
    }

    public function test_a_password_set_from_the_emailed_link_is_put_down_to_the_user_themselves(): void
    {
        $user = $this->staff(['email_verified_at' => null]);
        $token = Password::broker($user->passwordBroker())->createToken($user);

        Livewire::withQueryParams(['email' => $user->email])->test(SetPassword::class, ['token' => $token])
            ->set('password', 'kelapa123')->set('password_confirmation', 'kelapa123')->call('save')->assertHasNoErrors();

        $log = ActivityLog::where('action', 'updated')->where('subject_id', $user->id)->sole();
        $this->assertSame([$user->id, ['(hidden)', '(changed)']], [$log->user_id, $log->fields['password']]);
    }

    public function test_exports_and_document_downloads_are_logged(): void
    {
        Storage::fake();
        $admin = $this->superAdmin();
        $contractor = $this->contractor();
        Storage::put('contractor-documents/cert.pdf', 'pdf');
        $document = $contractor->documents()->create([
            'name' => 'CIDB certificate', 'type' => 'cidb', 'file_name' => 'cert.pdf', 'size' => 3, 'path' => 'contractor-documents/cert.pdf',
            'uploaded_by' => 'Officer', 'uploaded_at' => now(),
        ]);

        Livewire::actingAs($admin)->test(AccessOverview::class)->call('export');
        Livewire::actingAs($admin)->test(ContractorShow::class, ['contractor' => $contractor])->call('downloadDocument', $document->id)->assertFileDownloaded('cert.pdf');

        $this->assertSame(
            [['exported', 'Access overview: 1 user (CSV)', null], ['downloaded', 'Document: cert.pdf', $contractor->id]],
            ActivityLog::whereIn('action', ['exported', 'downloaded'])->orderBy('id')->get()
                ->map(fn (ActivityLog $log) => [$log->action, $log->description, $log->subject_id])->all(),
        );
    }

    public function test_each_entry_has_its_module_and_the_log_is_filtered_by_it(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin);
        $contractor = $this->contractor();
        $staff = $this->staff(['name' => 'Nur Aisyah']);
        ApprovalRequest::create(['subject_type' => 'leave', 'subject_id' => 1, 'requested_by' => $staff->id, 'requested_at' => now()]);
        Livewire::test(AccessOverview::class)->call('export');

        $this->assertSame(
            [[$contractor->getMorphClass(), 'contractor'], [$staff->getMorphClass(), 'users'], [(new ApprovalRequest)->getMorphClass(), 'labour'], [null, 'users']],
            ActivityLog::where('user_id', $admin->id)->orderBy('id')->get()->map(fn (ActivityLog $log) => [$log->subject_type, $log->module])->all(),
        );

        $page = Livewire::test(Index::class)->set('module', 'users');
        $listed = fn () => $page->instance()->logs->map(fn (ActivityLog $log) => $log->subject_name ?? $log->description)->all();
        $this->assertEqualsCanonicalizing([$admin->name, 'Nur Aisyah', 'Access overview: 2 users (CSV)'], $listed());

        // Another module: its entries, and only its kinds of record to pick from
        $page->set('type', $staff->getMorphClass())->set('module', 'contractor')->assertSet('type', '');
        $this->assertSame(['Bina Jaya Sdn. Bhd. (CLAB000001)'], $listed());
        $this->assertSame([$contractor->getMorphClass() => 'Contractor'], $page->instance()->types);
    }

    public function test_notifications_sent_and_read_are_not_logged(): void
    {
        $user = $this->staff();
        $this->actingAs($user);

        $user->notify(new SystemAlert('check', 'A check', 'Only a check.'));
        $user->unreadNotifications->markAsRead();

        $this->assertSame(0, ActivityLog::where('subject_type', (new DatabaseNotification)->getMorphClass())->count());
        $this->assertNotNull($user->notifications()->sole()->read_at);
    }

    public function test_a_log_entry_that_cannot_be_written_never_stops_the_change(): void
    {
        Exceptions::fake();
        $contractor = $this->contractor();
        Schema::drop('activity_logs');

        $contractor->update(['status' => 'suspended']);

        $this->assertSame('suspended', $contractor->fresh()->status);
        Exceptions::assertReported(QueryException::class);
    }

    public function test_only_super_admin_see_the_activity_logs(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin)->get(route('activity-logs'))->assertOk()->assertSee('Activity Logs');
        $this->assertContains(route('activity-logs'), collect(Menu::for($admin))->pluck('items')->flatten(1)->pluck('url')->all());

        foreach ([$this->staff(['modules' => array_keys(User::MODULES)]), User::factory()->create(['role' => User::ROLE_MANAGEMENT, 'modules' => null])] as $user) {
            $this->actingAs($user)->get(route('activity-logs'))->assertForbidden();
            Livewire::actingAs($user)->test(Index::class)->assertForbidden();
        }
    }

    public function test_the_log_is_filtered_by_who_action_record_day_and_search(): void
    {
        $this->freezeSecond();
        $admin = $this->superAdmin();
        $aida = $this->staff(['name' => 'Aida']);
        ActivityLog::factory()->for($aida)->create(['user_name' => 'Aida', 'subject_name' => 'Worker One', 'occurred_at' => now()->subDays(10)]);
        ActivityLog::factory()->bySkim()->create(['subject_name' => 'Worker Two', 'occurred_at' => now()->subDay()]);
        ActivityLog::factory()->for($aida)->exported('Workers list: 3 workers (CSV)')->create(['user_name' => 'Aida', 'occurred_at' => now()]);

        $page = Livewire::actingAs($admin)->test(Index::class)->assertSee(['Worker One', 'Worker Two', 'Workers list: 3 workers (CSV)']);

        $page->set('user', (string) $aida->id)->assertSee(['Worker One', 'Workers list'])->assertDontSee('Worker Two')
            ->set('user', Index::BY_SKIM)->assertSee('Worker Two')->assertDontSee(['Worker One', 'Workers list'])
            ->call('clearFilters')
            ->set('action', 'exported')->assertSee('Workers list')->assertDontSee(['Worker One', 'Worker Two'])
            ->call('clearFilters')
            ->set('type', (new Worker)->getMorphClass())->assertSee(['Worker One', 'Worker Two'])->assertDontSee('Workers list')
            ->call('clearFilters')
            ->set('range', ['start' => now()->subDays(2)->toDateString(), 'end' => now()->subDay()->toDateString()])->assertSee('Worker Two')->assertDontSee(['Worker One', 'Workers list'])
            ->set('range', null)->assertSee(['Worker One', 'Worker Two', 'Workers list']) // cleared with the picker's x
            ->call('clearFilters')
            ->set('search', 'one')->assertSee('Worker One')->assertDontSee(['Worker Two', 'Workers list']);
    }

    public function test_an_entry_shows_what_changed_and_links_to_its_record_while_it_exists(): void
    {
        $admin = $this->superAdmin();
        $contractor = $this->contractor();
        $this->actingAs($this->staff());
        $contractor->update(['status' => 'suspended', 'pic_name' => 'Encik Rahman']);
        $log = ActivityLog::where('action', 'updated')->sole();

        $page = Livewire::actingAs($admin)->test(Index::class)
            ->assertSee('PIC name and Status')
            ->assertSeeHtml(route('contractors.show', $contractor))
            ->call('view', $log->id)
            ->assertSeeInOrder(['PIC name', 'PIC', 'Encik Rahman', 'Status', 'active', 'suspended']);

        ActivityLog::withoutRecording(fn () => $contractor->delete());
        $page->call('clearFilters')->assertSee('Bina Jaya Sdn. Bhd. (CLAB000001)')->assertDontSeeHtml(route('contractors.show', $contractor));
    }

    public function test_a_users_page_shows_their_latest_activity_and_links_to_the_rest(): void
    {
        $admin = $this->superAdmin();
        $aida = $this->staff();
        ActivityLog::factory()->for($aida)->create(['user_name' => $aida->name, 'subject_name' => 'Worker One']);
        ActivityLog::factory()->bySkim()->create(['subject_name' => 'Worker Two']);

        Livewire::actingAs($admin)->test(Form::class, ['user' => $aida])
            ->assertSee('Worker One')->assertDontSee('Worker Two')
            ->assertSeeHtml(e(route('activity-logs', ['user' => $aida->id])));
    }

    public function test_entries_are_kept_two_years_then_pruned(): void
    {
        $this->freezeSecond();
        $kept = ActivityLog::factory()->create(['occurred_at' => now()->subYears(2)->addDay()]);
        $old = ActivityLog::factory()->create(['occurred_at' => now()->subYears(2)->subDay()]);

        $this->artisan('model:prune', ['--model' => [ActivityLog::class]])->assertSuccessful();

        $this->assertModelExists($kept);
        $this->assertModelMissing($old);
    }
}
