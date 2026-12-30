<?php

namespace Tests\Feature;

use App\Livewire\Configuration\CancelPermitFees;
use App\Livewire\Configuration\ClabSystems;
use App\Livewire\Configuration\FomemaFees;
use App\Livewire\Configuration\GreenCardFee;
use App\Livewire\Configuration\HomeBoxes;
use App\Livewire\Configuration\OptionList;
use App\Livewire\Configuration\Recruiters;
use App\Livewire\Configuration\SignInForm;
use App\Livewire\Contractors\SpecialPasses\Create as SpecialPassCreate;
use App\Livewire\Labour\ChangeStatus;
use App\Livewire\Labour\EditWorker;
use App\Models\ActivityLog;
use App\Models\ClabSystem;
use App\Models\Contractor;
use App\Models\GreenCardReplacement;
use App\Models\HomeBox;
use App\Models\ListOption;
use App\Models\PaymentRequest;
use App\Models\Recruiter;
use App\Models\User;
use App\Models\Worker;
use App\Support\Menu;
use App\Support\OptionLists;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
    }

    private function contractor(): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create([
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => "Bina Jaya {$n} Sdn. Bhd.", 'ssm_no' => "S{$n}", 'cidb_grade' => 'G5',
            'cidb_expires_at' => today()->addYear(), 'state' => 'Selangor', 'hq_city' => 'Shah Alam', 'pic_name' => 'PIC', 'phone' => '012',
            'workers' => 0, 'status' => 'active', 'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01',
        ]);
    }

    private function worker(string $nationality, ?Contractor $contractor = null, array $attributes = []): Worker
    {
        static $n = 0;
        $n++;

        return ($contractor ?? $this->contractor())->workerRecords()->create([
            'name' => "Worker {$n}", 'passport_no' => "A{$n}", 'nationality' => $nationality, 'gender' => 'male', 'date_of_birth' => '1995-01-01',
            ...$attributes,
        ])->fresh();
    }

    private function optionId(string $list, string $value, string $column = 'value'): int
    {
        return ListOption::where('list', $list)->where($column, $value)->value('id');
    }

    /** @return list<string> */
    private function listed(string $list): array
    {
        return ListOption::inList($list)->pluck('value')->all();
    }

    public function test_only_super_admin_open_configuration(): void
    {
        $admin = $this->superAdmin();

        $this->actingAs($admin)->get(route('configuration'))
            ->assertOk()
            ->assertSeeInOrder(['Sign-In Page', 'CLAB Systems', 'Boxes', 'Contractor', 'Special Pass Reasons', 'Labour', 'Nationalities', 'Banks', 'Recruiters', 'Leave Reasons', 'Sistem SKIM', 'e-Salary']);
        $this->actingAs($admin)->get(route('configuration', 'nationalities'))->assertOk()->assertSeeInOrder(['Bangladesh', 'Cambodia']);
        $this->actingAs($admin)->get(route('configuration', 'no-such-list'))->assertNotFound();

        foreach ([User::ROLE_STAFF, User::ROLE_MANAGEMENT] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->get(route('configuration'))->assertForbidden();

            // Its actions are refused too, whatever the route allowed.
            Livewire::actingAs($user)->test(OptionList::class, ['list' => 'nationalities'])->assertForbidden();
            Livewire::actingAs($user)->test(HomeBoxes::class)->assertForbidden();
        }
    }

    public function test_a_list_adds_orders_and_hides_values(): void
    {
        $list = Livewire::actingAs($this->superAdmin())->test(OptionList::class, ['list' => 'special-pass-reasons']);

        $list->set('newValue', '  Awaiting   court date ')->call('add')->assertHasNoErrors();
        $list->set('newValue', 'Change of employer')->call('add')->assertHasErrors(['newValue' => 'unique']);
        $list->set('newValue', '')->call('add')->assertHasErrors(['newValue' => 'required']);
        $this->assertSame(
            ['Pending repatriation', 'Change of employer', 'Pending permit renewal', 'Court proceedings', 'Medical treatment', 'Awaiting court date'],
            $this->listed('special-pass-reasons'),
        );

        // Dragged first, then Move down one place: each move is in the Activity Logs, its place before and after
        $added = ListOption::where('value', 'Awaiting court date')->value('id');
        $list->call('move', $added, 0)->call('move', $added, 1);
        $this->assertSame('Awaiting court date', $this->listed('special-pass-reasons')[1]);
        $this->assertSame([['6', '1'], ['1', '2']], ActivityLog::where('subject_type', (new ListOption)->getMorphClass())->where('subject_id', $added)
            ->where('action', 'updated')->orderBy('id')->get()->map(fn (ActivityLog $log) => $log->fields['sort_order'])->all());

        // A hidden value is no longer a choice; shown again, it is.
        $hidden = ListOption::where('value', 'Court proceedings')->value('id');
        $list->call('toggle', $hidden);
        $this->assertNotContains('Court proceedings', OptionLists::values('special-pass-reasons'));
        $list->call('toggle', $hidden);
        $this->assertContains('Court proceedings', OptionLists::values('special-pass-reasons'));
    }

    public function test_a_value_records_have_is_only_hidden_never_renamed_or_deleted(): void
    {
        $this->worker('Nepal');
        $this->worker('nepal');
        $nepal = ListOption::where('list', 'nationalities')->where('value', 'Nepal')->value('id');
        $laos = ListOption::where('list', 'nationalities')->where('value', 'Laos')->value('id');

        $list = Livewire::actingAs($this->superAdmin())->test(OptionList::class, ['list' => 'nationalities'])
            ->assertSeeInOrder(['Nepal', '2']);

        $list->call('startEdit', $nepal)->assertSet('editingId', null);
        $list->call('delete', $nepal);
        $this->assertContains('Nepal', $this->listed('nationalities'));

        // Unused: renamed (not onto another value) and deleted.
        $list->call('startEdit', $laos)->assertSet('editValue', 'Laos')
            ->set('editValue', 'Nepal')->call('saveEdit')->assertHasErrors(['editValue' => 'unique'])
            ->set('editValue', 'Lao PDR')->call('saveEdit')->assertHasNoErrors()->assertSet('editingId', null);
        $this->assertContains('Lao PDR', $this->listed('nationalities'));
        $list->call('delete', $laos);
        $this->assertNotContains('Lao PDR', $this->listed('nationalities'));
    }

    public function test_worker_details_offer_the_configured_nationalities_and_keep_a_workers_hidden_one(): void
    {
        $contractor = $this->contractor();
        $nepali = $this->worker('Nepal', $contractor);
        $other = $this->worker('India', $contractor);
        ListOption::factory()->create(['list' => 'nationalities', 'value' => 'Timor-Leste']);
        ListOption::where('list', 'nationalities')->where('value', 'Nepal')->update(['is_active' => false]);
        $staff = User::factory()->create();

        Livewire::actingAs($staff)->test(EditWorker::class, ['worker' => $other])
            ->assertSee('Timor-Leste')
            ->set('form.nationality', 'Nepal')->call('submit')->assertHasErrors('form.nationality')
            ->set('form.nationality', 'Timor-Leste')->call('submit')->assertHasNoErrors();

        Livewire::actingAs($staff)->test(EditWorker::class, ['worker' => $nepali])
            ->set('form.phone', '012-3456789')->call('submit')->assertHasNoErrors();
        $this->assertSame(['Timor-Leste', 'Nepal'], [$other->fresh()->nationality, $nepali->fresh()->nationality]);
    }

    public function test_substatuses_decide_a_workers_status_and_the_ones_skim_uses_stay_as_they_are(): void
    {
        $worker = $this->worker('Nepal');
        $staff = User::factory()->create();
        $list = Livewire::actingAs($this->superAdmin())->test(OptionList::class, ['list' => 'substatuses']);

        // Renewals and VDR set Hired, so it is never changed, hidden or deleted.
        $hired = $this->optionId('substatuses', 'Hired');
        $list->call('startEdit', $hired)->assertSet('editingId', null)->call('toggle', $hired)->call('delete', $hired);
        $this->assertDatabaseHas('list_options', ['id' => $hired, 'value' => 'Hired', 'counts_as' => 'active', 'is_active' => true]);

        $list->set('newValue', 'Medical Leave')->set('newGroup', 'inactive')->call('add')->assertHasNoErrors();
        $list->call('toggle', $this->optionId('substatuses', 'Rehiring'));

        // A new substatus counts the worker as what it was added as; a hidden one is no longer a choice.
        Livewire::actingAs($staff)->test(ChangeStatus::class)
            ->call('toggle', $worker->id)->set('newSubstatus', 'Rehiring')->set('reason', 'Back.')
            ->call('reviewSelection')->assertHasErrors('newSubstatus')
            ->set('newSubstatus', 'Medical Leave')->set('reason', 'In hospital.')
            ->call('reviewSelection')->assertHasNoErrors()->call('applyChanges');
        $this->assertSame(['inactive', 'Medical Leave'], [$worker->fresh()->status, $worker->fresh()->substatus]);
    }

    public function test_a_work_trades_name_can_change_but_its_code_stays_once_records_have_it(): void
    {
        $contractor = $this->contractor();
        $bricklayer = $this->worker('Nepal', $contractor);
        $bricklayer->trades()->create(['code' => 'BL']);
        $other = $this->worker('Nepal', $contractor);
        $list = Livewire::actingAs($this->superAdmin())->test(OptionList::class, ['list' => 'work-trades']);

        $trade = $this->optionId('work-trades', 'BL', 'code');
        $list->call('startEdit', $trade)->set('editCode', 'BR')->set('editValue', 'Bricklayer and Plasterer')->call('saveEdit')->assertHasNoErrors();
        $this->assertSame(['BL – Bricklayer and Plasterer'], $bricklayer->fresh()->workTradeLabels());
        $list->call('delete', $trade);
        $this->assertDatabaseHas('list_options', ['id' => $trade, 'code' => 'BL']);

        // Unused, its code changes too. A code is capitals and digits, once per list.
        $operator = $this->optionId('work-trades', 'MO', 'code');
        $list->call('startEdit', $operator)->set('editCode', 'mx')->call('saveEdit')->assertHasNoErrors();
        $list->set('newCode', 'GW')->set('newValue', 'Steel Fixer')->call('add')->assertHasErrors(['newCode' => 'unique'])
            ->set('newCode', 'S-F')->call('add')->assertHasErrors(['newCode' => 'regex'])
            ->set('newCode', 'sf')->call('add')->assertHasNoErrors();
        $this->assertSame(['MX' => 'Machine Operator', 'SF' => 'Steel Fixer'], array_intersect_key(OptionLists::codes('work-trades'), ['MX' => 1, 'SF' => 1]));

        // Hidden, it is no longer a choice; the worker who has it keeps it.
        $list->call('toggle', $trade);
        $staff = User::factory()->create();
        Livewire::actingAs($staff)->test(EditWorker::class, ['worker' => $other])
            ->call('addRow', 'work_trades')->set('form.work_trades.0.code', 'BL')->call('submit')->assertHasErrors('form.work_trades.0.code');
        Livewire::actingAs($staff)->test(EditWorker::class, ['worker' => $bricklayer])
            ->assertSee('BL – Bricklayer and Plasterer')
            ->set('form.work_trades.0.accredited_at', '2026-06-01')->set('form.work_trades.0.certificate_no', 'SKK/BL/2026/00001')->call('submit')->assertHasNoErrors();
    }

    public function test_each_nationality_starts_with_legacys_cancel_permit_fee_and_super_admin_change_it(): void
    {
        $this->worker('Myanmar', attributes: ['status' => 'inactive', 'substatus' => 'Runaway']);
        $admin = $this->superAdmin();
        $myanmar = $this->optionId('nationalities', 'Myanmar');

        $this->actingAs($admin)->get(route('configuration', 'cancel-permit-fees'))->assertOk()
            ->assertSeeInOrder(['Labour', 'Nationalities', 'Cancel Permit Fees', 'Banks'])
            ->assertSeeInOrder(['Bangladesh', 'RM 500.00', 'Cambodia', 'RM 250.00', 'India', 'RM 750.00', 'Indonesia', 'RM 250.00', 'Laos', 'Not set', 'Myanmar', 'RM 750.00', '1']);

        // Blank takes the fee away; a fee is a sum of money
        $fees = Livewire::actingAs($admin)->test(CancelPermitFees::class)
            ->call('startEdit', $myanmar)->assertSet('fee', '750')
            ->set('fee', '-5')->call('save')->assertHasErrors('fee')
            ->set('fee', '800')->call('save')->assertHasNoErrors();
        $this->assertSame('RM 800.00', OptionLists::cancelPermitFees()['Myanmar']);
        $fees->call('startEdit', $myanmar)->set('fee', '')->call('save')->assertHasNoErrors();
        $this->assertArrayNotHasKey('Myanmar', OptionLists::cancelPermitFees());

        Livewire::actingAs(User::factory()->create())->test(CancelPermitFees::class)->assertForbidden();
    }

    public function test_fomema_fees_start_at_the_users_rates_and_super_admin_change_them(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin)->get(route('configuration', 'fomema-fees'))->assertOk()
            ->assertSeeInOrder(['Renewal', 'FOMEMA Fees', 'FOMEMA Unfit Reasons']);

        Livewire::actingAs($admin)->test(FomemaFees::class)->assertSet('checkupFee', '223.56')->assertSet('convenienceFee', '3.00')
            ->set('checkupFee', '0')->set('convenienceFee', '')->call('save')->assertHasErrors(['checkupFee' => 'gt', 'convenienceFee' => 'required'])
            ->set('checkupFee', '230')->set('convenienceFee', '3.5')->call('save')->assertHasNoErrors()
            ->assertSet('checkupFee', '230.00')->assertSet('convenienceFee', '3.50');
        $this->assertSame([230.0, 3.5], [PaymentRequest::setAmount('fomema'), PaymentRequest::requestFee('fomema')]);

        Livewire::actingAs(User::factory()->create())->test(FomemaFees::class)->assertForbidden();
    }

    public function test_the_green_card_fees_start_at_the_users_rates_and_super_admin_change_them(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin)->get(route('configuration', 'green-card-fee'))->assertOk()->assertSee('Green Card Fee');

        Livewire::actingAs($admin)->test(GreenCardFee::class)->assertSet('fee', '35.00')->assertSet('lostFee', '60.00')->assertSet('newPassportFee', '35.00')
            ->set('fee', '0')->set('lostFee', '')->call('save')->assertHasErrors(['fee' => 'gt', 'lostFee' => 'required'])
            ->set('fee', '40')->set('lostFee', '75')->set('newPassportFee', '45')->call('save')->assertHasNoErrors()->assertSet('fee', '40.00');
        $this->assertSame([40.0, 0.0], [PaymentRequest::setAmount('green_card'), PaymentRequest::requestFee('green_card')]);
        $this->assertSame([75.0, 45.0], [(new GreenCardReplacement(['reason' => 'lost']))->fee(), (new GreenCardReplacement(['reason' => 'new_passport']))->fee()]);

        Livewire::actingAs(User::factory()->create())->test(GreenCardFee::class)->assertForbidden();
    }

    public function test_a_workers_bank_is_one_of_the_configured_banks(): void
    {
        $contractor = $this->contractor();
        $before = $this->worker('Nepal', $contractor);
        $before->bankAccounts()->create(['bank_name' => 'Agrobank', 'account_no' => '1111']);
        $other = $this->worker('Nepal', $contractor);
        $staff = User::factory()->create();

        Livewire::actingAs($staff)->test(EditWorker::class, ['worker' => $other])
            ->call('addRow', 'bank_accounts')->assertSee('MBSB Bank')
            ->set('form.bank_accounts.0.bank_name', 'Agrobank')->set('form.bank_accounts.0.account_no', '1234')
            ->call('submit')->assertHasErrors('form.bank_accounts.0.bank_name')
            ->set('form.bank_accounts.0.bank_name', 'Maybank')->call('submit')->assertHasNoErrors();

        // A bank from before the list stays on the worker who has it.
        Livewire::actingAs($staff)->test(EditWorker::class, ['worker' => $before])
            ->set('form.bank_accounts.0.account_no', '1234567890')->call('submit')->assertHasNoErrors();
        $this->assertSame(['Maybank', 'Agrobank'], [$other->fresh()->bankAccounts->sole()->bank_name, $before->fresh()->bankAccounts->sole()->bank_name]);
    }

    public function test_recruiters_are_corrected_hidden_and_deleted_only_while_no_record_has_them(): void
    {
        $used = Recruiter::factory()->create(['name' => 'Himal Crest Manpwer', 'country' => 'Nepal']);
        $unused = Recruiter::factory()->create();
        $contractor = $this->contractor();
        $worker = $this->worker('Nepal', $contractor, ['recruiter_id' => $used->id]);
        $other = $this->worker('Nepal', $contractor);
        $admin = $this->superAdmin();

        $this->actingAs($admin)->get(route('configuration', 'recruiters'))->assertOk()->assertSee('Himal Crest Manpwer');
        $page = Livewire::actingAs($admin)->test(Recruiters::class);

        // A corrected name shows on its records. Its country is one of the nationalities.
        $page->call('startEdit', $used->id)->set('name', 'Himal Crest Manpower')->set('country', 'Atlantis')->call('save')->assertHasErrors('country')
            ->set('country', 'Nepal')->call('save')->assertHasNoErrors();
        $this->assertSame('Himal Crest Manpower', $worker->fresh()->recruiter->name);
        $page->call('startNew')->set('name', 'Himal Crest Manpower')->call('save')->assertHasErrors(['name' => 'unique']);

        $page->call('delete', $used->id)->call('delete', $unused->id);
        $this->assertModelExists($used);
        $this->assertModelMissing($unused);

        // Hidden, it is no longer offered on a worker's details; the worker who has it keeps it.
        $page->call('toggle', $used->id);
        $staff = User::factory()->create();
        Livewire::actingAs($staff)->test(EditWorker::class, ['worker' => $other])
            ->set('form.recruiter_id', (string) $used->id)->call('submit')->assertHasErrors('form.recruiter_id');
        Livewire::actingAs($staff)->test(EditWorker::class, ['worker' => $worker])->set('form.salary', '1800')->call('submit')->assertHasNoErrors();
    }

    public function test_special_pass_form_suggests_the_configured_reasons(): void
    {
        ListOption::factory()->create(['list' => 'special-pass-reasons', 'value' => 'Awaiting court date']);
        ListOption::where('list', 'special-pass-reasons')->where('value', 'Medical treatment')->update(['is_active' => false]);

        Livewire::actingAs(User::factory()->create())->test(SpecialPassCreate::class, ['contractor' => $this->contractor()])
            ->assertSee('Awaiting court date')
            ->assertSee('Pending repatriation')
            ->assertDontSee('Medical treatment');
    }

    public function test_a_special_pass_reason_records_have_is_renamed_on_them_too_with_a_warning(): void
    {
        $contractor = $this->contractor();
        $application = $contractor->specialPassApplications()->create(['reason' => 'Court proceedings', 'applied_at' => today(), 'applied_by' => 'Test']);
        $other = $contractor->specialPassApplications()->create(['reason' => 'Medical treatment', 'applied_at' => today(), 'applied_by' => 'Test']);
        $court = ListOption::where('list', 'special-pass-reasons')->where('value', 'Court proceedings')->value('id');

        Livewire::actingAs($this->superAdmin())->test(OptionList::class, ['list' => 'special-pass-reasons'])
            ->call('startEdit', $court)->assertSet('editingId', $court)
            ->assertSee(['This renames past records too', '1 past record has "Court proceedings".'], false)
            ->set('editValue', 'Awaiting court date')->call('saveEdit')->assertHasNoErrors();

        $this->assertContains('Awaiting court date', OptionLists::values('special-pass-reasons'));
        $this->assertNotContains('Court proceedings', OptionLists::values('special-pass-reasons'));
        $this->assertSame(['Awaiting court date', 'Medical treatment'], [$application->fresh()->reason, $other->fresh()->reason]);
        // One entry says how many past records were renamed, beside the value's own change
        $this->assertSame(
            ['Value', 'Renamed “Court proceedings” to “Awaiting court date” on 1 past record (special pass applications).'],
            ActivityLog::where('subject_type', (new ListOption)->getMorphClass())->where('subject_id', $court)->orderBy('id')->get()->map->summary()->all(),
        );
    }

    public function test_sign_in_shows_the_systems_shown_in_the_configured_order(): void
    {
        $booking = ClabSystem::where('name', 'e-Booking')->value('id');
        ClabSystem::where('name', 'e-Salary')->update(['is_visible' => false]);

        Livewire::actingAs($this->superAdmin())->test(ClabSystems::class)->call('move', $booking, 0);
        auth()->logout();

        $this->get('/login')->assertOk()
            ->assertSeeInOrder(['System 1 of 8', 'e-Booking', 'System 2 of 8', 'Sistem SKIM', 'System 8 of 8', 'e-CLAB Online'])
            ->assertDontSee('e-Salary');

        // Nothing shown: the form has the page to itself.
        ClabSystem::query()->update(['is_visible' => false]);
        $this->get('/login')->assertOk()->assertDontSee('CLAB systems')->assertSee('Sign in');
    }

    public function test_the_sign_in_form_backdrop_turns_off_and_on(): void
    {
        $this->get('/login')->assertSee('data-shader-art', false);
        $admin = $this->superAdmin();

        Livewire::actingAs($admin)->test(SignInForm::class)->assertSet('backdrop', true)->set('backdrop', false);
        auth()->logout();
        $this->get('/login')->assertOk()->assertDontSee('data-shader-art', false);

        Livewire::actingAs($admin)->test(SignInForm::class)->assertSet('backdrop', false)->set('backdrop', true);
        auth()->logout();
        $this->get('/login')->assertSee('data-shader-art', false);
    }

    public function test_systems_are_added_edited_and_deleted_with_their_screenshots(): void
    {
        Storage::fake('public');
        $page = Livewire::actingAs($this->superAdmin())->test(ClabSystems::class);

        // A new system needs a screenshot, and goes last.
        $page->call('startNew')->set('name', 'e-Latihan')->set('description', 'Training for contractors.')
            ->call('save')->assertHasErrors(['screenshot' => 'required'])
            ->set('screenshot', UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))->call('save')->assertHasErrors('screenshot')
            ->set('screenshot', UploadedFile::fake()->image('latihan.png', 1600, 1000))->call('save')->assertHasNoErrors();
        $system = ClabSystem::ordered()->get()->last();
        $this->assertSame('e-Latihan', $system->name);
        $first = $system->screenshot;
        Storage::disk('public')->assertExists(str($first)->after('storage/')->toString());

        // A new screenshot replaces the uploaded one; without one, the screenshot stays.
        $page->call('startEdit', $system->id)->set('screenshot', UploadedFile::fake()->image('latihan-2.jpg', 1600, 1000))->call('save')->assertHasNoErrors();
        $page->call('startEdit', $system->id)->set('description', 'Courses for contractors.')->call('save')->assertHasNoErrors();
        $system->refresh();
        $this->assertNotSame($first, $system->screenshot);
        $this->assertSame('Courses for contractors.', $system->description);
        Storage::disk('public')->assertMissing(str($first)->after('storage/')->toString());

        $page->call('delete', $system->id);
        $this->assertModelMissing($system);
        Storage::disk('public')->assertMissing(str($system->screenshot)->after('storage/')->toString());

        // SKIM needs no screenshot and stays.
        $skim = ClabSystem::where('is_skim', true)->first();
        $page->call('startEdit', $skim->id)->set('name', 'SKIM')->call('save')->assertHasNoErrors();
        $this->assertSame('SKIM', $skim->fresh()->name);
        $page->call('delete', $skim->id)->assertForbidden();
        $this->assertModelExists($skim);
    }

    public function test_a_system_with_a_web_address_has_a_go_to_button_on_its_slide(): void
    {
        $page = Livewire::actingAs($this->superAdmin())->test(ClabSystems::class);
        $salary = ClabSystem::where('name', 'e-Salary')->sole();
        $skim = ClabSystem::where('is_skim', true)->sole();

        $page->call('startEdit', $salary->id)->set('url', 'esalary.example.test')->call('save')
            ->assertHasErrors('url')->assertSee('Enter the full web address, starting with https://.')
            ->set('url', ' https://esalary.example.test/login ')->call('save')->assertHasNoErrors();
        $this->assertSame('https://esalary.example.test/login', $salary->fresh()->url);

        // Staff sign in to SKIM on that page, so its slide never has one.
        $page->call('startEdit', $skim->id)->assertDontSee('Web address')->set('url', 'https://skim.example.test')->call('save')->assertHasNoErrors();
        $this->assertNull($skim->fresh()->url);

        auth()->logout();
        $this->get('/login')->assertOk()
            ->assertSee(['href="https://esalary.example.test/login" target="_blank"', 'Go to e-Salary'], false)
            ->assertDontSee('Go to e-Booking')->assertDontSee('Go to Sistem SKIM');
    }

    /** @return list<string> the keys of a section's Home boxes, in order */
    private function boxOrder(string $section): array
    {
        return array_column(Menu::boxSections()[$section], 'key');
    }

    private function box(string $key): HomeBox
    {
        return HomeBox::where('key', $key)->sole();
    }

    public function test_home_boxes_are_put_in_order_within_their_section(): void
    {
        $page = Livewire::actingAs($this->superAdmin())->test(HomeBoxes::class);
        $this->get(route('configuration', 'home-boxes'))->assertOk()->assertSeeInOrder(['Home, as staff see it', 'Main', 'Dashboard', 'Finance', 'Report', 'Super Admin', 'Configuration', 'Users']);

        $page->call('move', $this->box('finance')->id, 0)->call('move', $this->box('users')->id, 0);

        $this->assertSame(['finance', 'dashboard', 'approval-requests', 'contractor', 'labour', 'local-transfer', 'vdr', 'g1g3', 'renewal', 'report'], $this->boxOrder('Main'));
        $this->assertSame(['users', 'configuration', 'activity-logs'], $this->boxOrder('Super Admin'));
    }

    public function test_the_home_boxes_preview_shows_management_the_dashboard_box_with_their_modules(): void
    {
        $page = Livewire::actingAs($this->superAdmin())->test(HomeBoxes::class)->assertSee('Management and Super Admin only');
        $boxes = fn () => array_column(collect($page->get('preview')['sections'])->pluck('items')->flatten(1)->all(), 'label');

        $this->assertNotContains('Dashboard', $boxes());
        $page->set('previewAs', 'management')->assertSee('Home, as Management see it');
        $this->assertSame(['Dashboard', 'Contractor', 'Labour', 'Local Transfer', 'VDR', 'G1G3', 'Renewal', 'Finance', 'Report'], $boxes());
    }

    public function test_a_number_key_another_box_has_moves_and_that_box_takes_the_old_one(): void
    {
        $page = Livewire::actingAs($this->superAdmin())->test(HomeBoxes::class);
        $shortcut = fn (string $key): ?int => $this->box($key)->shortcut;

        // Opening the page changes nothing anyone did
        $this->assertSame(0, ActivityLog::where('subject_type', (new HomeBox)->getMorphClass())->count());

        // VDR (4) takes 1 from Contractor, who gets 4: each box's number before and after is in the Activity Logs
        $page->set('shortcuts.'.$this->box('vdr')->id, '1')->assertHasNoErrors();
        $this->assertSame([1, 4], [$shortcut('vdr'), $shortcut('contractor')]);
        $this->assertSame([['vdr', ['4', '1']], ['contractor', ['1', '4']]], ActivityLog::where('subject_type', (new HomeBox)->getMorphClass())->orderBy('id')->get()
            ->map(fn (ActivityLog $log) => [$log->subject_name, $log->fields['shortcut']])->all());

        // A box with none takes a number: the box that had it is left with none
        $page->set('shortcuts.'.$this->box('report')->id, '2');
        $this->assertSame([2, null], [$shortcut('report'), $shortcut('labour')]);
        $page->assertSet('shortcuts.'.$this->box('labour')->id, '');

        $page->set('shortcuts.'.$this->box('report')->id, '')->set('shortcuts.'.$this->box('finance')->id, '12')->assertHasErrors('shortcuts.'.$this->box('finance')->id);
        $this->assertSame([null, 7], [$shortcut('report'), $shortcut('finance')]);
    }

    public function test_a_box_takes_an_uploaded_photo_the_one_skim_came_with_or_none(): void
    {
        Storage::fake('public');
        $page = Livewire::actingAs($this->superAdmin())->test(HomeBoxes::class);
        $labour = $this->box('labour');

        $page->call('startPhoto', $labour->id)->assertSet('focusX', 74)->assertSet('focusY', 30)
            ->set('upload', UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))->assertHasErrors('upload')
            ->call('savePhoto')->assertHasNoErrors();
        $this->assertSame('images/boxes/labour.jpg', $labour->fresh()->photo);

        // An upload is kept in view from its middle, or the point clicked
        $page->call('startPhoto', $labour->id)->set('upload', UploadedFile::fake()->image('site.jpg', 1400, 900))
            ->assertSet('background', 'upload')->assertSet('focusX', 50)->set('focusY', 80)->call('savePhoto')->assertHasNoErrors();
        $uploaded = $labour->fresh();
        $this->assertStringStartsWith('storage/'.HomeBox::UPLOAD_FOLDER.'/', $uploaded->photo);
        $this->assertSame('50% 80%', $uploaded->photo_focus);
        Storage::disk('public')->assertExists(str($uploaded->photo)->after('storage/')->toString());

        // None: the teal box, and the upload is deleted
        $page->call('startPhoto', $labour->id)->call('useTeal')->call('savePhoto');
        $this->assertNull($labour->fresh()->photo);
        Storage::disk('public')->assertMissing(str($uploaded->photo)->after('storage/')->toString());
        $this->assertNull(collect(Menu::boxes(User::factory()->create())['sections'][0]['items'])->firstWhere('key', 'labour')['photo']);

        // Back to the photo SKIM came with, and the point it keeps in view
        $page->call('startPhoto', $labour->id)->call('useOriginal')->assertSet('focusX', 74)->call('savePhoto');
        $this->assertSame(['images/boxes/labour.jpg', '74% 30%'], [$labour->fresh()->photo, $labour->fresh()->photo_focus]);
    }
}
