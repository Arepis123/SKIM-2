<?php

namespace Tests\Feature;

use App\Jobs\ExportList;
use App\Livewire\Contractors\ChangeStatus;
use App\Livewire\Contractors\Dashboard;
use App\Livewire\Contractors\Index;
use App\Livewire\Contractors\Show;
use App\Livewire\Contractors\SpecialPasses\Create;
use App\Mail\MembershipRenewalReminder;
use App\Models\ActivityLog;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\User;
use App\Models\Worker;
use Database\Seeders\AddressSeeder;
use Database\Seeders\ContractorSeeder;
use Database\Seeders\DirectorSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class ContractorListTest extends TestCase
{
    use RefreshDatabase;

    private function contractor(array $attributes = []): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create(array_merge([
            'clab_id' => sprintf('CLAB%06d', 5000 + $n),
            'registration_no' => sprintf('CLAB-2026-%05d', $n),
            'name' => "Contractor $n Sdn. Bhd.",
            'ssm_no' => '20200100'.str_pad($n, 4, '0', STR_PAD_LEFT),
            'cidb_grade' => 'G3',
            'cidb_expires_at' => now()->addYear()->toDateString(),
            'state' => 'Selangor',
            'hq_city' => 'Shah Alam',
            'pic_name' => 'Ahmad Faizal',
            'phone' => '012-345 6789',
            'workers' => 10,
            'status' => 'active',
            'membership_status' => 'active',
            'membership_expires_at' => now()->addYear()->toDateString(),
            'registered_at' => '2026-01-01',
        ], $attributes));
    }

    public function test_contractor_list_gear_menu_picks_columns_and_exports_them(): void
    {
        Queue::fake();
        Storage::fake();
        $older = $this->contractor(['name' => 'Alpha Bina', 'email' => 'alpha@example.com', 'workers' => 1234, 'cidb_expires_at' => today()->subDay()]);
        $newer = $this->contractor(['name' => 'Bravo Bina', 'registered_at' => '2026-03-01', 'cidb_expires_at' => null]);
        $staff = User::factory()->create();
        $headings = fn () => preg_split('/\s*\n\s*/', trim(strip_tags(Str::after(Str::between(
            $this->actingAs($staff)->get(route('contractors.index'))->getContent(), '<thead', '</thead>'), '>'))));

        Livewire::actingAs($staff)->test(Index::class)
            ->call('startArrange')->set('picked', ['name', 'workers', 'email', 'cidb_status'])->call('saveColumns');
        $this->assertSame(['CLAB ID', 'Company', 'Workers', 'Email', 'CIDB membership', 'Export', 'Edit columns'], $headings());
        $this->get(route('contractors.index'))
            ->assertSeeInOrder([$newer->clab_id, 'Bravo Bina', '10', '—', 'No expiry date', $older->clab_id, 'Alpha Bina', '1,234', 'alpha@example.com', 'Inactive']);

        Livewire::actingAs($staff)->test(Index::class)->set('search', 'alpha')->call('export');
        Queue::pushed(ExportList::class)->sole()->handle();

        $notice = $staff->notifications()->sole();
        $this->assertSame('1 contractor (search “alpha”). The file is kept for 7 days.', $notice->data['text']);
        $csv = $this->get($notice->data['url'])->assertOk()->streamedContent();
        $this->assertSame([
            ['CLAB ID', 'Company', 'Workers', 'Email', 'CIDB membership'],
            [$older->clab_id, 'Alpha Bina', '1234', 'alpha@example.com', 'Inactive'],
        ], array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\n", trim(Str::after($csv, "\xEF\xBB\xBF")))));
    }

    public function test_list_page_shows_contractors(): void
    {
        $this->seed(ContractorSeeder::class);

        $this->actingAs(User::factory()->create())->get('/contractors')
            ->assertOk()
            ->assertSee('Contractors')
            ->assertSee('40 contractors');
    }

    public function test_guests_cannot_view_list(): void
    {
        $this->get('/contractors')->assertRedirect(route('login'));
    }

    public function test_sidebar_links_to_list_without_new_submenu(): void
    {
        $this->actingAs(User::factory()->create())->get('/contractors')
            ->assertSee(route('contractors.index'), false)
            ->assertSee('Change Status')
            ->assertDontSee('>New<', false);
    }

    public function test_breadcrumbs_start_at_the_menu_name(): void
    {
        $html = $this->actingAs(User::factory()->create())->get('/contractors')->getContent();

        preg_match('/data-flux-breadcrumbs>(.*?)<h1/s', $html, $match);
        $crumbs = trim(preg_replace('/\s+/', ' ', strip_tags($match[1] ?? '')));

        $this->assertSame('Contractor All Contractors', $crumbs);
    }

    public function test_search_matches_name_registration_ssm_and_pic(): void
    {
        $this->contractor(['name' => 'Bina Jaya Sdn. Bhd.']);
        $this->contractor(['name' => 'Teguh Maju Sdn. Bhd.', 'registration_no' => 'CLAB-2020-77777']);
        $this->contractor(['name' => 'Other Co', 'pic_name' => 'Kavitha Devi']);

        Livewire::actingAs(User::factory()->create())->test(Index::class)
            ->set('search', 'bina jaya')->assertSee('Bina Jaya')->assertDontSee('Teguh Maju')
            ->set('search', '77777')->assertSee('Teguh Maju')->assertDontSee('Bina Jaya')
            ->set('search', 'kavitha')->assertSee('Other Co')->assertDontSee('Bina Jaya');
    }

    public function test_table_shows_hq_location_cidb_and_membership_expiry(): void
    {
        $this->contractor([
            'name' => 'Bina Jaya Sdn. Bhd.',
            'hq_city' => 'Johor Bahru', 'state' => 'Johor',
            'cidb_grade' => 'G7', 'cidb_expires_at' => now()->subDays(3)->toDateString(),        // expired
            'membership_status' => 'active', 'membership_expires_at' => now()->addDays(20)->toDateString(), // soon
        ]);

        Livewire::actingAs(User::factory()->create())->test(Index::class)
            ->assertSee('HQ location')
            ->assertSee('Johor Bahru, Johor')
            ->assertSee('G7')
            ->assertSeeInOrder(['Johor Bahru, Johor', 'Active', 'Active'])
            ->assertSee('expiry-expired', false)
            ->assertSee('expiry-soon', false)
            ->assertSee(now()->addDays(20)->format('d M Y'));
    }

    public function test_membership_filter_and_location_search(): void
    {
        $this->contractor(['name' => 'Member Co', 'membership_status' => 'active']);
        $this->contractor(['name' => 'Lapsed Co', 'membership_status' => 'expired', 'membership_expires_at' => now()->subMonth()->toDateString(), 'hq_city' => 'Kuching', 'state' => 'Sarawak']);

        Livewire::actingAs(User::factory()->create())->test(Index::class)
            ->set('membership', 'expired')->assertSee('Lapsed Co')->assertDontSee('Member Co')->assertSee('CLAB membership: Inactive')
            ->call('clearFilters')->assertSet('membership', '')
            ->set('search', 'kuching')->assertSee('Lapsed Co')->assertDontSee('Member Co');
    }

    public function test_can_sort_by_expiry_dates(): void
    {
        $this->contractor(['name' => 'Early Co', 'cidb_expires_at' => '2027-01-01', 'membership_expires_at' => '2028-01-01']);
        $this->contractor(['name' => 'Late Co', 'cidb_expires_at' => '2028-01-01', 'membership_expires_at' => '2027-01-01']);

        Livewire::actingAs(User::factory()->create())->test(Index::class)
            ->call('sort', 'cidb_expires_at')->assertSeeInOrder(['Early Co', 'Late Co'])
            ->call('sort', 'membership_expires_at')->assertSeeInOrder(['Late Co', 'Early Co']);
    }

    public function test_clab_id_is_first_sticky_column_and_searchable(): void
    {
        $this->contractor(['name' => 'Bina Jaya Sdn. Bhd.', 'clab_id' => 'CLAB005097']);
        $this->contractor(['name' => 'Other Co', 'clab_id' => 'CLAB009999']);

        Livewire::actingAs(User::factory()->create())->test(Index::class)
            ->assertSeeInOrder(['CLAB ID', 'Company'])
            ->assertSee('CLAB005097')
            ->set('search', '005097')->assertSee('Bina Jaya')->assertDontSee('Other Co')
            ->set('search', '')
            ->call('sort', 'clab_id')->assertSeeInOrder(['CLAB005097', 'CLAB009999']);
    }

    public function test_status_filter(): void
    {
        $this->contractor(['name' => 'Active Co', 'status' => 'active']);
        $this->contractor(['name' => 'Suspended Co', 'status' => 'suspended']);

        Livewire::actingAs(User::factory()->create())->test(Index::class)
            ->set('status', 'suspended')
            ->assertSee('Suspended Co')
            ->assertDontSee('Active Co');
    }

    public function test_sorting_toggles_direction_and_ignores_unknown_columns(): void
    {
        $this->contractor(['name' => 'Alpha Co', 'workers' => 5]);
        $this->contractor(['name' => 'Zulu Co', 'workers' => 500]);

        Livewire::actingAs(User::factory()->create())->test(Index::class)
            ->call('sort', 'workers')->assertSet('sortDirection', 'asc')->assertSeeInOrder(['Alpha Co', 'Zulu Co'])
            ->call('sort', 'workers')->assertSet('sortDirection', 'desc')->assertSeeInOrder(['Zulu Co', 'Alpha Co'])
            ->call('sort', 'password')->assertSet('sortBy', 'workers');
    }

    public function test_paginates_ten_per_page(): void
    {
        foreach (range(1, 12) as $i) {
            $this->contractor(['name' => sprintf('Company %02d', $i), 'registered_at' => "2026-01-$i"]);
        }

        Livewire::actingAs(User::factory()->create())->test(Index::class)
            ->assertSee('Company 12')      // newest first
            ->assertDontSee('Company 02')
            ->call('gotoPage', 2)
            ->assertSee('Company 02')
            ->assertDontSee('Company 12');
    }

    public function test_empty_state_and_clear_filters(): void
    {
        $this->contractor(['name' => 'Bina Jaya Sdn. Bhd.']);

        Livewire::actingAs(User::factory()->create())->test(Index::class)
            ->set('search', 'no such company')
            ->assertSee('No contractors found')
            ->call('clearFilters')
            ->assertSet('search', '')
            ->assertSee('Bina Jaya');
    }

    public function test_advanced_filters_count_and_chips(): void
    {
        $this->contractor(['name' => 'Penang G7', 'state' => 'Pulau Pinang', 'cidb_grade' => 'G7']);
        $this->contractor(['name' => 'Selangor G3']);
        $this->contractor(['name' => 'Expiring Soon', 'cidb_expires_at' => now()->addDays(20)->toDateString()]);

        $component = Livewire::actingAs(User::factory()->create())->test(Index::class)
            ->set('state', 'Pulau Pinang')
            ->set('grade', 'G7')
            ->assertSee('Penang G7')
            ->assertDontSee('Selangor G3')
            ->assertSee('HQ: Pulau Pinang')
            ->assertSee('CIDB: G7')
            ->assertSee('Clear filters');

        $this->assertSame(2, $component->instance()->advancedFilterCount());

        $component->call('removeFilter', 'grade')->call('removeFilter', 'state')
            ->set('expiring', true)
            ->assertSee('Expiring Soon')
            ->assertDontSee('Penang G7');

        $component->call('removeFilter', 'expiring')
            ->set('cidb', 'expired')
            ->assertDontSee('Selangor G3')
            ->assertSee('CIDB membership: Inactive')
            ->set('cidb', 'valid')
            ->assertSee('Selangor G3')
            ->assertSee('Expiring Soon');
    }

    public function test_saved_views_can_be_saved_applied_and_deleted(): void
    {
        $this->contractor(['name' => 'Penang G7', 'state' => 'Pulau Pinang']);
        $this->contractor(['name' => 'Selangor G3']);

        $component = Livewire::actingAs(User::factory()->create())->test(Index::class)
            ->set('state', 'Pulau Pinang')
            ->call('saveView')
            ->assertHasErrors('viewName')
            ->set('viewName', 'Penang only')
            ->call('saveView')
            ->assertHasNoErrors();

        $views = $component->instance()->savedViews;
        $this->assertCount(1, $views);

        $component->call('clearFilters')
            ->assertSee('Selangor G3')
            ->call('applyView', $views[0]['id'])
            ->assertSet('state', 'Pulau Pinang')
            ->assertDontSee('Selangor G3')
            ->call('deleteView', $views[0]['id']);

        $this->assertCount(0, $component->instance()->savedViews);
    }

    public function test_clabs_own_record_is_left_out_of_contractor_lists_and_counts(): void
    {
        $clab = Contractor::clab();
        $this->contractor(['name' => 'Bina Jaya Sdn. Bhd.']);
        $user = User::factory()->create();

        $this->assertSame([$clab->id, 'CLAB000000', 1], [Contractor::clab()->id, $clab->clab_id, Contractor::count()]);
        $this->actingAs($user)->get('/contractors')->assertOk()->assertSee(['Bina Jaya Sdn. Bhd.', '1 contractor'])->assertDontSee('CLAB000000');

        // Its page still opens, from the workers CLAB holds
        $this->actingAs($user)->get(route('contractors.show', $clab))->assertOk()->assertSee("This is CLAB's own record, not a contractor");
    }

    public function test_details_page_shows_contractor_and_is_linked_from_list(): void
    {
        $contractor = $this->contractor(['name' => 'Detail Test Sdn. Bhd.', 'pic_name' => 'Aminah Yusof']);
        $user = User::factory()->create();

        $this->actingAs($user)->get('/contractors')
            ->assertSee(route('contractors.show', $contractor), false);

        $this->actingAs($user)->get(route('contractors.show', $contractor))
            ->assertOk()
            ->assertSee('Detail Test Sdn. Bhd.')
            ->assertSee($contractor->clab_id)
            ->assertSee($contractor->ssm_no)
            ->assertSee('Aminah Yusof')
            ->assertSee('Registered with CLAB')
            ->assertSee('View more');

        $this->actingAs($user)->get('/contractors/999999')->assertNotFound();
    }

    public function test_stat_strip_flags_expired_and_expiring_registrations(): void
    {
        $contractor = $this->contractor([
            'cidb_expires_at' => now()->subDays(3)->toDateString(),
            'membership_expires_at' => now()->addDays(10)->toDateString(),
        ]);

        $this->actingAs(User::factory()->create())->get(route('contractors.show', $contractor))
            ->assertSee('Expired '.now()->subDays(3)->format('d M Y'))
            ->assertSee('Expires '.now()->addDays(10)->format('d M Y'))
            ->assertSee('expiry-expired')
            ->assertSee('expiry-soon');
    }

    public function test_status_tab_opens_change_status_with_the_contractor_ticked(): void
    {
        $contractor = $this->contractor(['status' => 'active', 'clab_id' => 'CLAB004321']);
        $this->contractor(['name' => 'Someone Else']);
        $url = route('contractors.change-status', ['contractor' => $contractor->id]);
        $this->actingAs(User::factory()->create());

        $this->get(route('contractors.show', [$contractor, 'tab' => 'status']))
            ->assertSee($url, false)
            ->assertDontSee('wire:submit="changeStatus"', false);
        $this->get($url)->assertOk()->assertSee('1 selected.')->assertDontSee('Someone Else');

        Livewire::withQueryParams(['contractor' => $contractor->id])->test(ChangeStatus::class)
            ->assertSet('mode', 'select')
            ->assertSet('selected', [$contractor->id])
            ->assertSet('search', 'CLAB004321')
            ->set('newStatus', 'suspended')->set('reason', 'Failed site inspection.')
            ->call('reviewSelection')->call('applyChanges')
            ->assertSee('Status changed for 1 contractor');

        $this->assertSame('suspended', $contractor->fresh()->status);
    }

    public function test_details_page_lists_directors(): void
    {
        $contractor = $this->contractor();
        $contractor->directors()->createMany([
            ['name' => 'First Director', 'ic_no' => '700101-14-2222', 'phone' => '012-222 2222', 'email' => 'first@example.com'],
            ['name' => 'Second Director', 'ic_no' => '800101-01-1111', 'phone' => '012-111 1111', 'email' => 'second@example.com'],
        ]);

        $this->actingAs(User::factory()->create())->get(route('contractors.show', $contractor))
            ->assertSee('2 directors registered with SSM.')
            ->assertSeeInOrder(['Name', 'IC no.', 'Phone', 'Email', 'First Director', '700101-14-2222', '012-222 2222', 'first@example.com', 'Second Director'])
            ->assertDontSee('Shareholding')
            ->assertDontSee('Appointed');
    }

    public function test_director_seeder_gives_every_contractor_unique_directors(): void
    {
        $this->seed([ContractorSeeder::class, DirectorSeeder::class]);

        foreach (Contractor::with('directors')->get() as $contractor) {
            $this->assertNotEmpty($contractor->directors);
            $this->assertSame($contractor->directors->count(), $contractor->directors->unique('name')->count());
        }
    }

    public function test_details_page_shows_full_hq_address_and_list_search_matches_it(): void
    {
        $contractor = $this->contractor([
            'name' => 'Address Test Sdn. Bhd.',
            'address_line_1' => 'Lot 1234, Jalan Industri',
            'address_line_2' => 'Taman Perindustrian Maju',
            'postcode' => '40150',
            'hq_city' => 'Shah Alam',
            'state' => 'Selangor',
        ]);
        $this->contractor(['name' => 'Elsewhere Sdn. Bhd.']);

        $this->actingAs(User::factory()->create())->get(route('contractors.show', $contractor))
            ->assertSee('Address')
            ->assertSeeInOrder(['Lot 1234, Jalan Industri', 'Taman Perindustrian Maju', '40150 Shah Alam', 'Selangor']);

        Livewire::actingAs(User::factory()->create())->test(Index::class)
            ->set('search', 'Jalan Industri')
            ->assertSee('Address Test Sdn. Bhd.')
            ->assertDontSee('Elsewhere Sdn. Bhd.');
    }

    public function test_details_page_shows_cidb_categories_and_specializations(): void
    {
        $contractor = $this->contractor(['cidb_specializations' => ['M18', 'B05', 'CE11']]);

        $this->assertSame(['B' => 'Building', 'CE' => 'Civil Engineering', 'M' => 'Mechanical'], $contractor->categories());
        $this->assertSame(['B05', 'CE11', 'M18'], array_keys($contractor->specializations()));

        $this->actingAs(User::factory()->create())->get(route('contractors.show', $contractor))
            ->assertSee('CIDB category')
            ->assertSeeInOrder(['Building', 'Civil Engineering', 'Mechanical'])
            ->assertSeeInOrder(['B05', 'Piling', 'CE11', 'Concrete Repair', 'M18', 'Hot Water System']);
    }

    public function test_details_page_has_tabs_for_each_section(): void
    {
        $contractor = $this->contractor();

        $this->actingAs(User::factory()->create())->get(route('contractors.show', $contractor))
            ->assertSeeInOrder(['Overview', 'Membership', 'Status', 'Special Pass', 'Documents'])
            ->assertSee('Membership history')
            ->assertSee('Status history')
            ->assertSee('Special pass applications')
            ->assertSee('documents on file');

        Livewire::actingAs(User::factory()->create())
            ->withQueryParams(['tab' => 'documents'])
            ->test(Show::class, ['contractor' => $contractor])
            ->assertSet('tab', 'documents');

        Livewire::actingAs(User::factory()->create())
            ->withQueryParams(['tab' => 'nonsense'])
            ->test(Show::class, ['contractor' => $contractor])
            ->assertSet('tab', 'overview');
    }

    public function test_status_change_is_recorded_in_history(): void
    {
        $contractor = $this->contractor(['status' => 'active']);
        $user = User::factory()->create(['name' => 'Officer Aminah']);

        Livewire::actingAs($user)->withQueryParams(['contractor' => $contractor->id])->test(ChangeStatus::class)
            ->set('newStatus', 'suspended')->set('reason', 'Unpaid levy.')
            ->call('reviewSelection')->call('applyChanges');

        $this->get(route('contractors.show', [$contractor, 'tab' => 'status']))
            ->assertSeeInOrder(['Status history', 'Suspended', 'Unpaid levy.', 'Officer Aminah']);

        $change = $contractor->statusChanges()->first();
        $this->assertSame(['active', 'suspended', 'Unpaid levy.', 'Officer Aminah'], [$change->from_status, $change->to_status, $change->reason, $change->changed_by]);
    }

    public function test_documents_can_be_uploaded_and_downloaded(): void
    {
        Storage::fake();
        $contractor = $this->contractor();

        $component = Livewire::actingAs(User::factory()->create(['name' => 'Officer Aminah']))
            ->test(Show::class, ['contractor' => $contractor])
            ->call('uploadDocument')
            ->assertHasErrors(['documentFile', 'documentName', 'documentType'])
            ->set('documentFile', UploadedFile::fake()->create('cert.pdf', 120, 'application/pdf'))
            ->set('documentName', 'CIDB certificate 2026')
            ->set('documentType', 'cidb')
            ->call('uploadDocument')
            ->assertHasNoErrors()
            ->assertSee('CIDB certificate 2026');

        $document = $contractor->documents()->first();
        $this->assertSame(['pending', 'Officer Aminah', 'cert.pdf'], [$document->status, $document->uploaded_by, $document->file_name]);
        Storage::assertExists($document->path);

        $component->call('downloadDocument', $document->id)->assertFileDownloaded('cert.pdf');
    }

    public function test_contractor_email_is_shown_and_searchable(): void
    {
        $contractor = $this->contractor(['name' => 'Mail Test Sdn. Bhd.', 'email' => 'mailtest@example.com']);
        $this->contractor(['name' => 'Other Sdn. Bhd.', 'email' => 'other@example.com']);

        $this->actingAs(User::factory()->create())->get(route('contractors.show', $contractor))
            ->assertSee('mailtest@example.com');

        Livewire::actingAs(User::factory()->create())->test(Index::class)
            ->set('search', 'mailtest@')
            ->assertSee('Mail Test Sdn. Bhd.')
            ->assertDontSee('Other Sdn. Bhd.');
    }

    public function test_seeded_contractors_all_have_unique_emails(): void
    {
        $this->seed([ContractorSeeder::class, AddressSeeder::class]);

        $this->assertSame(0, Contractor::whereNull('email')->count());
        $this->assertSame(Contractor::count(), Contractor::distinct()->count('email'));
    }

    public function test_details_header_names_the_contractor_and_its_status_on_every_tab(): void
    {
        $contractor = $this->contractor(['name' => 'Sinar Gemilang Builders Sdn. Bhd.', 'status' => 'suspended']);
        $this->actingAs(User::factory()->create());

        foreach (['overview', 'membership', 'special-pass'] as $tab) {
            $this->get(route('contractors.show', [$contractor, 'tab' => $tab]))
                ->assertSeeInOrder(['Contractor Details', 'Sinar Gemilang Builders Sdn. Bhd.', $contractor->clab_id, 'Suspended']);
        }
    }

    public function test_special_pass_tab_badge_counts_applications_awaiting_approval(): void
    {
        $contractor = $this->contractor();
        $apply = fn (array $a = []) => $contractor->specialPassApplications()->create(array_merge(['reason' => 'Pending repatriation', 'applied_at' => today(), 'applied_by' => 'Test'], $a));
        $apply();                                                        // pending: counted
        $apply(['approved_at' => today()]);                              // approved: not counted
        $apply(['cancelled' => true]);                                   // withdrawn: not counted

        $html = $this->actingAs(User::factory()->create())->get(route('contractors.show', $contractor))->getContent();

        preg_match('/Special Pass\s*(?:<!--.*?-->\s*)*<div[^>]*data-flux-badge[^>]*>\s*(\d+)/s', $html, $match);
        $this->assertSame('1', $match[1] ?? null);
    }

    public function test_stat_strip_counts_special_pass_applications_and_the_active_ones(): void
    {
        $contractor = $this->contractor();
        $approved = $contractor->specialPassApplications()->create(['reason' => 'Pending repatriation', 'applied_at' => today()->subDays(3), 'approved_at' => today()->subDays(2), 'applied_by' => 'Test']);
        $pending = $contractor->specialPassApplications()->create(['reason' => 'Change of employer', 'applied_at' => today(), 'applied_by' => 'Test']);

        foreach (['Budi Santoso' => $approved, 'Agus Setiawan' => $approved, 'Hari Tamang' => $pending] as $name => $application) {
            $worker = $this->worker($contractor, $name);
            $contractor->specialPasses()->create([
                'application_id' => $application->id, 'worker_id' => $worker->id, 'worker_name' => $name, 'passport_no' => $worker->passport_no, 'nationality' => 'Indonesia',
                'issued_at' => $application->approved_at, 'expires_at' => $application->approved_at?->copy()->addDays(30),
            ]);
        }

        $this->actingAs(User::factory()->create())->get(route('contractors.show', $contractor))
            ->assertSeeInOrder(['Special pass applications', '2', '1 active now']);
    }

    public function test_membership_tab_shows_renewal_records_read_only(): void
    {
        $contractor = $this->contractor(['membership_status' => 'active', 'membership_expires_at' => today()->addYears(2)->toDateString()]);
        foreach ([[1, today()->subYears(1)], [3, today()->addYears(2)->subYears(3)->addDay()]] as [$years, $start]) {
            $contractor->membershipRenewals()->create([
                'years' => $years, 'amount' => Contractor::MEMBERSHIP_TERMS[$years], 'starts_at' => $start, 'ends_at' => $start->copy()->addYears($years)->subDay(),
                'paid_at' => $start, 'renewed_by' => 'Faizal Rahim',
            ]);
        }

        $this->actingAs(User::factory()->create())->get(route('contractors.show', [$contractor, 'tab' => 'membership']))
            ->assertSeeInOrder(['Membership history', '3 years', '50.00', 'Current', '1 year', '20.00', 'Completed'])
            ->assertDontSee('Renew membership');

        $this->assertSame([1 => 20, 2 => 40, 3 => 50, 4 => 70, 5 => 90, 10 => 170, 12 => 200], Contractor::MEMBERSHIP_TERMS);
    }

    public function test_daily_job_suspends_active_contractors_with_an_expired_worker_permit_and_tells_contractor_staff(): void
    {
        $contractorStaff = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['contractor']]);
        $labourStaff = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['labour']]);
        $lapsed = $this->contractor(['name' => 'Lapsed Permits Sdn. Bhd.']);
        $this->worker($lapsed, 'Budi Santoso')->update(['permit_expires_at' => today()->subDays(3)]);
        $this->worker($lapsed, 'Agus Setiawan')->update(['permit_expires_at' => today()->addMonths(6)]);

        $current = $this->contractor();
        $this->worker($current, 'Hari Tamang')->update(['permit_expires_at' => today()]);         // expires today: still valid

        $expired = $this->contractor(['status' => 'expired']);
        $this->worker($expired, 'Aung Kyaw')->update(['permit_expires_at' => today()->subDay()]); // rule applies to active contractors only

        $this->artisan('skim:suspend-expired-permits')->expectsOutput('Suspended 1 contractor.')->assertSuccessful();

        $this->assertSame('suspended', $lapsed->fresh()->status);
        $this->assertSame('active', $current->fresh()->status);
        $this->assertSame('expired', $expired->fresh()->status);

        $change = $lapsed->statusChanges()->first();
        $this->assertSame(['active', 'suspended', Contractor::SYSTEM_USER], [$change->from_status, $change->to_status, $change->changed_by]);
        $this->assertStringContainsString('Worker permit expired without an update to CLAB (1 worker)', $change->reason);

        $alert = $contractorStaff->notifications()->sole()->data;
        $this->assertSame(['1 contractor suspended: worker permits expired without an update to CLAB', route('contractors.index', ['status' => 'suspended'])], [$alert['title'], $alert['url']]);
        $this->assertStringStartsWith('Suspended under CLAB rules: Lapsed Permits Sdn. Bhd. It has a worker', $alert['text']);
        $this->assertSame(0, $labourStaff->notifications()->count());

        // Running again changes nothing, and tells no one.
        $this->artisan('skim:suspend-expired-permits')->expectsOutput('Suspended 0 contractors.');
        $this->assertSame(1, $contractorStaff->notifications()->count());
    }

    public function test_status_tab_lists_expired_permits_and_blocks_reactivation_until_updated(): void
    {
        $contractor = $this->contractor(['status' => 'suspended']);
        $worker = $this->worker($contractor, 'Budi Santoso');
        $worker->update(['permit_expires_at' => today()->subDays(10)]);
        $this->actingAs($user = User::factory()->create());

        $this->get(route('contractors.show', [$contractor, 'tab' => 'status']))
            ->assertSeeInOrder(['1 worker permit expired without an update to CLAB', 'Expired worker permits', 'Budi Santoso', '10']);

        $reactivate = fn () => Livewire::withQueryParams(['contractor' => $contractor->id])->test(ChangeStatus::class)
            ->set('newStatus', 'active')->set('reason', 'Paid.')
            ->call('reviewSelection');

        $blocked = $reactivate();
        $this->assertStringContainsString('permit', $blocked->get('rows.0.problem'));
        $blocked->call('applyChanges');
        $this->assertSame('suspended', $contractor->fresh()->status);

        $worker->update(['permit_expires_at' => today()->addYear()]);
        $reactivate()->assertSet('rows.0.problem', null)->call('applyChanges');
        $this->assertSame('active', $contractor->fresh()->status);
    }

    public function test_renewal_email_is_sent_to_the_contractor_and_recorded(): void
    {
        Mail::fake();
        $contractor = $this->contractor(['email' => 'pic@binajaya.example', 'membership_status' => 'active', 'membership_expires_at' => today()->addDays(20)->toDateString()]);
        $staff = User::factory()->create(['name' => 'Faizal Rahim']);

        Livewire::actingAs($staff)->test(Show::class, ['contractor' => $contractor])
            ->assertSee('Send renewal email')
            ->call('sendRenewalEmail');

        Mail::assertSent(MembershipRenewalReminder::class, fn ($mail) => $mail->hasTo('pic@binajaya.example')
            && str_contains($mail->envelope()->subject, today()->addDays(20)->format('d M Y')));

        $reminder = $contractor->membershipReminders()->first();
        $this->assertSame(['pic@binajaya.example', 'Faizal Rahim'], [$reminder->sent_to, $reminder->sent_by]);
        // One entry in the Activity Logs, on the contractor: the email, not the record of it
        $this->assertSame([['emailed', $contractor->id, 'Membership renewal reminder to pic@binajaya.example']],
            ActivityLog::where('user_id', $staff->id)->get()->map(fn (ActivityLog $log) => [$log->action, $log->subject_id, $log->description])->all());

        $this->actingAs($staff)->get(route('contractors.show', [$contractor, 'tab' => 'membership']))
            ->assertSee('Renewal email last sent '.today()->format('d M Y').' by Faizal Rahim.');

        // The email lists every term and its fee.
        $html = (new MembershipRenewalReminder($contractor))->render();
        foreach (Contractor::MEMBERSHIP_TERMS as $fee) {
            $this->assertStringContainsString('RM '.number_format($fee, 2), $html);
        }
    }

    public function test_renewal_email_needs_a_membership_and_an_email_address(): void
    {
        Mail::fake();
        $noTerm = $this->contractor(['membership_expires_at' => null]);

        Livewire::actingAs(User::factory()->create())->test(Show::class, ['contractor' => $noTerm])
            ->assertDontSee('Send renewal email')
            ->call('sendRenewalEmail')
            ->assertForbidden();

        Mail::assertNothingSent();
    }

    private function worker(Contractor $contractor, string $name): Worker
    {
        return $contractor->workerRecords()->create(['name' => $name, 'passport_no' => 'A'.random_int(1000000, 9999999), 'nationality' => 'Indonesia']);
    }

    public function test_special_pass_application_status_follows_dates(): void
    {
        $contractor = $this->contractor();
        $make = fn (array $a) => $contractor->specialPassApplications()->create(array_merge([
            'reason' => 'Pending repatriation', 'applied_at' => today()->subDays(12), 'approved_at' => today()->subDays(10), 'applied_by' => 'Test',
        ], $a));

        $this->assertSame('pending', $make(['approved_at' => null])->status());
        $this->assertSame('active', $make([])->status());
        $this->assertSame('expiring', $make(['approved_at' => today()->subDays(25)])->status());
        $this->assertSame('expired', $make(['approved_at' => today()->subDays(31)])->status());
        $this->assertSame('cancelled', $make(['cancelled' => true])->status());
        $this->assertMatchesRegularExpression('/^SPA-\d{4}-\d{5}$/', $make([])->reference_no);
    }

    public function test_special_pass_tab_lists_applications_and_links_to_new_page(): void
    {
        $contractor = $this->contractor();
        $contractor->specialPassApplications()->create(['reason' => 'Court proceedings', 'applied_at' => today(), 'applied_by' => 'Test']);

        $this->actingAs(User::factory()->create())->get(route('contractors.show', [$contractor, 'tab' => 'special-pass']))
            ->assertSee('Special pass applications')
            ->assertSee('Court proceedings')
            ->assertSee('Pending approval')
            ->assertSee(route('contractors.special-passes.create', $contractor), false);

        $this->actingAs(User::factory()->create())->get(route('contractors.special-passes.create', $contractor))
            ->assertOk()
            ->assertSee('New Special Pass Application')
            ->assertSee($contractor->clab_id);
    }

    public function test_one_application_can_cover_multiple_workers(): void
    {
        $contractor = $this->contractor();
        $a = $this->worker($contractor, 'Budi Santoso');
        $b = $this->worker($contractor, 'Agus Setiawan');
        $c = $this->worker($contractor, 'Joko Susilo');
        $foreign = $this->worker($this->contractor(), 'Not Ours');

        $create = fn () => Livewire::actingAs(User::factory()->create(['name' => 'Officer Aminah']))
            ->test(Create::class, ['contractor' => $contractor]);

        $create()->set('appliedAt', '')->call('submit')->assertHasErrors(['reason', 'appliedAt', 'workerIds']);
        $create()->set('reason', 'x')->set('workerIds', [(string) $foreign->id])->call('submit')->assertHasErrors('workerIds.0');
        $create()->set('reason', 'x')->set('workerIds', [(string) $a->id])->set('appliedAt', today()->addDay()->toDateString())->call('submit')->assertHasErrors('appliedAt');

        $create()->set('reason', 'Change of employer')->set('workerIds', [(string) $a->id, (string) $b->id])
            ->call('submit')->assertHasNoErrors()
            ->assertRedirect(route('contractors.show', [$contractor, 'tab' => 'special-pass']));

        $application = $contractor->specialPassApplications()->first();
        $this->assertSame(['Change of employer', 'Officer Aminah', 'pending'], [$application->reason, $application->applied_by, $application->status()]);
        // Sent to the CEO for approval.
        $this->assertSame(['pending', 'Officer Aminah'], [$application->approvalRequest->status, $application->approvalRequest->requester->name]);
        $this->assertEqualsCanonicalizing(['Budi Santoso', 'Agus Setiawan'], $application->passes->pluck('worker_name')->all());

        // Workers with an open pass can't go on another application; others still can.
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $contractor->workerIdsWithOpenPass());
        $create()->set('reason', 'Again')->set('workerIds', [(string) $a->id, (string) $c->id])->call('submit')->assertHasErrors('workerIds.0');
        $create()->set('reason', 'Again')->set('workerIds', [(string) $c->id])->call('submit')->assertHasNoErrors();
    }

    public function test_a_letter_uploaded_before_approvals_moved_into_skim_still_opens_and_cancelling_frees_the_workers(): void
    {
        Storage::fake();
        $contractor = $this->contractor();
        $application = $contractor->specialPassApplications()->create(['reason' => 'Court proceedings', 'applied_at' => today()->subDays(5), 'applied_by' => 'Test']);
        foreach (['Budi Santoso', 'Agus Setiawan'] as $name) {
            $w = $this->worker($contractor, $name);
            $application->passes()->create(['contractor_id' => $contractor->id, 'worker_id' => $w->id, 'worker_name' => $w->name, 'passport_no' => $w->passport_no, 'nationality' => $w->nationality]);
        }
        $application->approve(today()->subDays(2));
        Storage::put("special-pass-letters/{$application->id}/CEO approval.pdf", 'pdf');
        $application->update(['approval_letter_path' => "special-pass-letters/{$application->id}/CEO approval.pdf", 'approval_letter_name' => 'CEO approval.pdf']);
        $staff = User::factory()->create();
        $show = fn () => Livewire::actingAs($staff)->test(Show::class, ['contractor' => $contractor]);

        $this->actingAs($staff)->get(route('special-passes.approval-letter', $application))->assertOk()->assertHeader('content-disposition');
        $this->assertSame([[$application->id, "Letter: CEO's approval (CEO approval.pdf)"]], ActivityLog::where('action', 'viewed')->get()->map(fn (ActivityLog $entry) => [$entry->subject_id, $entry->description])->all());
        $show()->call('viewApplication', $application->id)->assertSee('Budi Santoso');

        $show()->call('cancelApplication', $application->id);
        $this->assertSame('cancelled', $application->fresh()->status());
        $this->assertSame([], $contractor->workerIdsWithOpenPass());
    }

    public function test_applications_the_ceo_approved_that_waited_for_a_letter_get_their_passes_as_of_the_approval(): void
    {
        $contractor = $this->contractor();
        $waiting = $contractor->specialPassApplications()->create(['reason' => 'Court proceedings', 'applied_at' => today()->subDays(10), 'applied_by' => 'Test', 'approval_status' => 'approved']);
        $pass = $waiting->passes()->create(['contractor_id' => $contractor->id, 'worker_id' => $this->worker($contractor, 'Budi Santoso')->id, 'worker_name' => 'Budi Santoso', 'passport_no' => 'A1', 'nationality' => 'Indonesia']);
        ApprovalRequest::send($waiting, User::factory()->create())->update(['status' => 'approved', 'decided_at' => today()->subDays(8)->setTime(15, 30)]);
        $pending = $contractor->specialPassApplications()->create(['reason' => 'Court proceedings', 'applied_at' => today(), 'applied_by' => 'Test']);

        (require database_path('migrations/2026_12_19_165311_issue_special_passes_approved_but_awaiting_a_letter.php'))->up();

        $this->assertSame([today()->subDays(8)->toDateString(), 'active', 'pending'], [$waiting->fresh()->approved_at->toDateString(), $waiting->fresh()->status(), $pending->fresh()->status()]);
        $pass->refresh();
        $this->assertSame([today()->subDays(8)->toDateString(), today()->addDays(22)->toDateString(), sprintf('SP%02d%06d', today()->subDays(8)->year % 100, $pass->id)],
            [$pass->issued_at->toDateString(), $pass->expires_at->toDateString(), $pass->pass_no]);
    }

    public function test_warning_letter_prints_the_application_and_its_workers(): void
    {
        $contractor = $this->contractor(['name' => 'Bina Jaya Sdn. Bhd.']);
        $application = $contractor->specialPassApplications()->create(['reason' => 'Pending repatriation', 'applied_at' => today(), 'applied_by' => 'Test']);
        $w = $this->worker($contractor, 'Budi Santoso');
        $application->passes()->create(['contractor_id' => $contractor->id, 'worker_id' => $w->id, 'worker_name' => $w->name, 'passport_no' => $w->passport_no, 'nationality' => $w->nationality]);

        $this->actingAs(User::factory()->create())->get(route('special-passes.warning-letter', $application))
            ->assertOk()
            ->assertSeeInOrder(['Bina Jaya Sdn. Bhd.', 'Warning letter', $application->reference_no, 'Budi Santoso', $w->passport_no]);
        $this->assertSame([[$application->id, 'Letter: Warning (to print)']], ActivityLog::where('action', 'viewed')->get()->map(fn (ActivityLog $entry) => [$entry->subject_id, $entry->description])->all());

        $application->update(['cancelled' => true]);
        $this->get(route('special-passes.warning-letter', $application))->assertNotFound();
    }

    public function test_actions_menu_prints_the_warning_letter_and_opens_only_a_letter_uploaded_before(): void
    {
        $contractor = $this->contractor();
        $application = $contractor->specialPassApplications()->create(['reason' => 'Court proceedings', 'applied_at' => today(), 'applied_by' => 'Test']);

        $page = fn () => $this->actingAs(User::factory()->create())->get(route('contractors.show', [$contractor, 'tab' => 'special-pass']));

        // Approved in SKIM: no letter to upload
        $page()->assertSee('Print warning letter')->assertDontSee('Upload approval letter')->assertDontSee('View approval letter');
        $application->approve();
        $page()->assertDontSee('Upload approval letter')->assertDontSee('View approval letter');

        $application->update(['approval_letter_path' => 'x.pdf', 'approval_letter_name' => 'x.pdf']);
        $page()->assertSee('View approval letter');
    }

    public function test_workers_tab_sits_between_special_pass_and_documents_and_lists_every_worker(): void
    {
        $contractor = $this->contractor();
        $this->worker($contractor, 'Zulu Worker')->update(['status' => 'inactive', 'type' => 'outsource', 'substatus' => 'Runaway', 'entered_at' => today()->subMonths(4)]);
        $this->worker($contractor, 'Alpha Worker')->update(['passport_no' => 'P1234567', 'permit_no' => 'EP900516228180525F09', 'entered_at' => today()->subYears(3)->subMonth(), 'passport_expires_at' => '2029-05-14']);
        $this->worker($contractor, 'Mike Worker');

        $this->actingAs(User::factory()->create())->get(route('contractors.show', [$contractor, 'tab' => 'workers']))
            ->assertSeeInOrder(['Special Pass', 'Workers', 'Documents'])
            ->assertSeeInOrder(['Passport no.', 'Worker', 'Nationality', 'Date entry', 'Permit expires', 'Passport expiry', 'Status', 'Substatus', 'Type', 'Year in Malaysia'])
            ->assertDontSee('EP900516228180525F09')
            ->assertSeeInOrder(['P1234567', 'Alpha Worker', '14 May 2029', 'Active', 'Hired', 'Normal', '3 years', 'Mike Worker', 'Zulu Worker', 'Inactive', 'Runaway', 'Outsource', 'Under 1 year']);

        Livewire::actingAs(User::factory()->create())->test(Show::class, ['contractor' => $contractor])
            ->set('tab', 'workers')
            ->set('workerSearch', 'P1234567')
            ->assertSee('Alpha Worker')
            ->assertDontSee('Zulu Worker')
            ->set('workerSearch', 'nobody')
            ->assertSee('No workers match');
    }

    public function test_inactive_workers_with_expired_permits_do_not_suspend_the_contractor_but_outsourced_ones_do(): void
    {
        $contractor = $this->contractor(['status' => 'active']);
        $this->worker($contractor, 'Gone')->update(['status' => 'inactive', 'substatus' => 'Runaway', 'permit_expires_at' => today()->subDays(5)]);

        $this->artisan('skim:suspend-expired-permits')->expectsOutputToContain('Suspended 0');
        $this->assertSame('active', $contractor->fresh()->status);

        // Outsourced workers' permits are the contractor's to renew too
        $this->worker($contractor, 'Outsourced')->update(['type' => 'outsource', 'permit_expires_at' => today()->subDays(5)]);
        $this->artisan('skim:suspend-expired-permits')->expectsOutputToContain('Suspended 1');
        $this->assertSame('suspended', $contractor->fresh()->status);
    }

    public function test_workers_tab_columns_sort_both_ways(): void
    {
        $contractor = $this->contractor();
        $this->worker($contractor, 'Bravo')->update(['entered_at' => today()->subYears(5), 'passport_no' => 'C3000000']);
        $this->worker($contractor, 'Alpha')->update(['entered_at' => today()->subYears(1), 'passport_no' => 'B2000000']);
        $this->worker($contractor, 'Charlie')->update(['entered_at' => today()->subYears(3), 'passport_no' => 'A1000000']);

        $page = Livewire::actingAs(User::factory()->create())->test(Show::class, ['contractor' => $contractor])
            ->set('tab', 'workers');

        $page->assertSeeInOrder(['Alpha', 'Bravo', 'Charlie']);
        $page->call('sortWorkers', 'passport_no')->assertSeeInOrder(['Charlie', 'Alpha', 'Bravo']);
        $page->call('sortWorkers', 'passport_no')->assertSeeInOrder(['Bravo', 'Alpha', 'Charlie']);
        // Fewest years in Malaysia first.
        $page->call('sortWorkers', 'years')->assertSeeInOrder(['Alpha', 'Charlie', 'Bravo']);
        $page->call('sortWorkers', 'years')->assertSeeInOrder(['Bravo', 'Charlie', 'Alpha']);
    }

    public function test_workers_tab_shows_15_workers_a_page(): void
    {
        $contractor = $this->contractor();
        foreach (range(1, 17) as $i) {
            $this->worker($contractor, sprintf('Worker %02d', $i));
        }

        $page = Livewire::actingAs(User::factory()->create())->test(Show::class, ['contractor' => $contractor])
            ->set('tab', 'workers');

        $page->assertSee('Worker 15')->assertDontSee('Worker 16');
        $page->call('nextPage', 'workersPage')->assertSee('Worker 17')->assertDontSee('Worker 01');

        // Searching or sorting goes back to page 1.
        $page->set('workerSearch', 'Worker')->assertSee('Worker 01')->assertDontSee('Worker 17');
        $page->call('nextPage', 'workersPage')->call('sortWorkers', 'nationality')->assertSee('Worker 01');
    }

    public function test_workers_can_be_exported_as_csv_following_search_and_sort(): void
    {
        $contractor = $this->contractor(['clab_id' => 'CLAB000123']);
        $this->worker($contractor, 'Bravo Worker');
        $this->worker($contractor, 'Alpha Worker');
        $this->worker($contractor, 'Other Person');

        Livewire::actingAs(User::factory()->create())->test(Show::class, ['contractor' => $contractor])
            ->set('tab', 'workers')
            ->assertSee('Export')
            ->assertSee(route('contractors.workers', $contractor))
            ->set('workerSearch', 'Worker')
            ->call('exportWorkers')
            ->assertFileDownloaded('CLAB000123-workers-'.today()->format('Y-m-d').'.csv');

        $component = new Show;
        $component->contractor = $contractor;
        $component->workerSearch = 'Worker';
        $component->workerSortDirection = 'desc';
        ob_start();
        $component->exportWorkers()->sendContent();
        $csv = ob_get_clean();

        $lines = array_values(array_filter(explode("\n", $csv)));
        $this->assertStringStartsWith("\xEF\xBB\xBF\"Passport no.\",\"Permit no.\",Worker,Nationality", $lines[0]);
        $this->assertCount(3, $lines);
        $this->assertStringContainsString('Bravo Worker', $lines[1]);
        $this->assertStringContainsString('Alpha Worker', $lines[2]);
    }

    public function test_workers_open_in_their_own_full_width_page(): void
    {
        $contractor = $this->contractor(['name' => 'Big View Sdn. Bhd.']);
        foreach (range(1, 20) as $i) {
            $this->worker($contractor, sprintf('Worker %02d', $i));
        }

        $this->actingAs(User::factory()->create())->get(route('contractors.workers', $contractor))
            ->assertOk()
            ->assertSee('Big View Sdn. Bhd.')
            ->assertSee('Worker 20')
            ->assertSee('Export')
            ->assertDontSee('Open in new tab')
            ->assertDontSee('All contractors');
    }

    public function test_bulk_change_status_by_ticking_contractors(): void
    {
        $user = User::factory()->create(['name' => 'Aida']);
        $a = $this->contractor(['name' => 'Alpha Bina', 'status' => 'active']);
        $b = $this->contractor(['name' => 'Bravo Bina', 'status' => 'active']);
        $c = $this->contractor(['name' => 'Charlie Bina', 'status' => 'suspended']);

        $this->actingAs($user)->get(route('contractors.change-status'))->assertOk()
            ->assertSeeInOrder(['New Change', 'History', 'Select from list', 'Import a file']);

        Livewire::actingAs($user)->test(ChangeStatus::class)
            ->call('reviewSelection')
            ->assertHasErrors(['selected', 'newStatus', 'reason'])
            ->call('toggle', $a->id)->call('toggle', $b->id)->call('toggle', $c->id)
            ->set('newStatus', 'suspended')
            ->set('reason', 'Annual return not submitted.')
            ->call('reviewSelection')
            ->assertSet('rows.2.problem', 'Already Suspended.')
            ->assertSee('Apply 2 changes')
            ->call('applyChanges')
            ->assertSet('applied', true)
            ->assertSee('Status changed for 2 contractors');

        $this->assertSame('suspended', $a->fresh()->status);
        $this->assertSame('Annual return not submitted.', $a->statusChanges()->first()->reason);
        $this->assertSame('Aida', $b->statusChanges()->first()->changed_by);
        $this->assertSame(0, $c->statusChanges()->count());
    }

    public function test_change_status_opens_on_new_change_with_two_ways_to_choose_the_contractors(): void
    {
        $alpha = $this->contractor(['name' => 'Alpha Bina', 'status' => 'active']);

        // The ticks and the form are kept while looking at the other way
        Livewire::actingAs(User::factory()->create())->test(ChangeStatus::class)
            ->assertSet('tab', 'change')->assertSet('mode', 'select')
            ->assertSee('Same status and reason for every contractor you tick.')->assertDontSee('Download template')
            ->call('toggle', $alpha->id)->set('reason', 'Unpaid levy.')
            ->set('mode', 'import')
            ->assertSee('Each row of the file has its own status and reason.')->assertSee('Download template')->assertDontSee('Tick the contractors to change.')
            ->set('mode', 'select')
            ->assertSee('1 selected.')->assertSet('reason', 'Unpaid levy.');

        Livewire::withQueryParams(['mode' => 'import'])->test(ChangeStatus::class)->assertSet('tab', 'change')->assertSee('Download template');
        Livewire::withQueryParams(['tab' => 'nonsense', 'mode' => 'nonsense'])->test(ChangeStatus::class)->assertSet('tab', 'change')->assertSet('mode', 'select');
    }

    public function test_change_status_history_lists_every_contractors_changes_newest_first(): void
    {
        $alpha = $this->contractor(['name' => 'Alpha Bina', 'status' => 'active']);
        $bravo = $this->contractor(['name' => 'Bravo Bina', 'status' => 'active']);
        $this->travelTo('2025-11-20 09:00', fn () => $alpha->changeStatus('suspended', 'Unpaid levy.', 'Officer Aminah'));
        $this->travelTo('2026-12-01 11:30', fn () => $alpha->changeStatus('active', 'Levy paid.', 'Officer Aminah'));
        $this->travelTo('2026-12-14 15:05');
        $bravo->changeStatus('expired', 'Closed down.', 'Aida');

        // The time today, the day this year, the full date before; the full date and time on hover
        $history = Livewire::actingAs(User::factory()->create())->withQueryParams(['tab' => 'history'])->test(ChangeStatus::class)
            ->assertSet('tab', 'history')
            ->assertSeeInOrder(['Status history', '3:05 pm', 'Bravo Bina', 'Closed down.', '01 Dec', 'Alpha Bina', 'Levy paid.', '20 Nov 2025', 'Alpha Bina', 'Unpaid levy.'])
            ->assertSee('title="01 Dec 2026, 11:30 am"', false)
            ->assertSee(route('contractors.show', ['contractor' => $bravo, 'tab' => 'status']), false);

        // Every column sorts, and again the other way; the newest first among equals
        $history->call('sortHistory', 'company')->assertSeeInOrder(['Levy paid.', 'Unpaid levy.', 'Closed down.'])
            ->call('sortHistory', 'company')->assertSeeInOrder(['Closed down.', 'Levy paid.', 'Unpaid levy.'])
            ->call('sortHistory', 'to')->assertSeeInOrder(['Levy paid.', 'Closed down.', 'Unpaid levy.'])
            ->call('sortHistory', 'changed_by')->assertSeeInOrder(['Closed down.', 'Levy paid.', 'Unpaid levy.'])
            ->call('sortHistory', 'date')->assertSeeInOrder(['Unpaid levy.', 'Levy paid.', 'Closed down.'])
            ->call('sortHistory', 'nonsense')->assertSet('historySortBy', 'date');

        $history->set('historySearch', 'Aminah')->assertSee('Levy paid.')->assertDontSee('Closed down.')
            ->set('historyStatus', 'suspended')->assertSee('Unpaid levy.')->assertDontSee('Levy paid.')
            ->call('clearHistoryFilters')->assertSee('Closed down.')
            ->set('historySearch', 'Bravo')->assertSee('Closed down.')->assertDontSee('Unpaid levy.');
    }

    public function test_bulk_change_status_from_a_csv_checks_every_row(): void
    {
        $ok = $this->contractor(['clab_id' => 'CLAB000001', 'name' => 'Alpha Bina Sdn. Bhd.', 'status' => 'active']);
        $blocked = $this->contractor(['clab_id' => 'CLAB000002', 'name' => 'Bravo Bina Sdn. Bhd.', 'status' => 'suspended']);
        $this->worker($blocked, 'Late Permit')->update(['permit_expires_at' => today()->subDay()]);
        $this->contractor(['clab_id' => 'CLAB000003', 'name' => 'Charlie Bina Sdn. Bhd.', 'status' => 'active']);

        $csv = "\u{FEFF}CLAB ID,Company name,Status,Reason\n"
            ."clab000001,alpha bina  sdn. bhd.,SUSPENDED,Late annual return\n"
            ."CLAB000002,Bravo Bina Sdn. Bhd.,Active,Appeal accepted\n"
            ."CLAB000003,Wrong Name Sdn. Bhd.,Expired,Closed\n"
            ."CLAB999999,Nobody,Active,x\n"
            ."CLAB000001,Alpha Bina Sdn. Bhd.,Expired,Again\n"
            ."CLAB000003,Charlie Bina Sdn. Bhd.,Dormant,x\n";

        $page = Livewire::actingAs(User::factory()->create())->test(ChangeStatus::class)
            ->set('mode', 'import')
            ->set('file', UploadedFile::fake()->createWithContent('changes.csv', $csv))
            ->call('reviewImport')
            ->assertHasNoErrors()
            ->assertSet('rows.0.problem', null)
            ->assertSee('1 ready')
            ->assertSee('expired permit')
            ->assertSee('Company name doesn&#039;t match CLAB records (Charlie Bina Sdn. Bhd.)', false)
            ->assertSee('No contractor with this CLAB ID')
            ->assertSee('Listed more than once')
            ->assertSee('Unknown status &quot;Dormant&quot;', false);

        $page->call('applyChanges');
        $this->assertSame('suspended', $ok->fresh()->status);
        $this->assertSame('suspended', $blocked->fresh()->status);
    }

    public function test_bulk_change_status_reads_excel_files_and_rejects_files_without_the_headings(): void
    {
        $this->contractor(['clab_id' => 'CLAB000001', 'name' => 'Alpha Bina', 'status' => 'active']);

        $xlsx = $this->xlsx([['CLAB ID', 'Company Name', 'Status', 'Reason'], ['CLAB000001', 'Alpha Bina', 'Expired', 'Closed down']]);
        Livewire::actingAs(User::factory()->create())->test(ChangeStatus::class)
            ->set('mode', 'import')
            ->set('file', UploadedFile::fake()->createWithContent('changes.xlsx', $xlsx))
            ->call('reviewImport')
            ->assertHasNoErrors()
            ->assertSet('rows.0.to', 'expired')
            ->assertSet('rows.0.reason', 'Closed down');

        Livewire::actingAs(User::factory()->create())->test(ChangeStatus::class)
            ->set('mode', 'import')
            ->set('file', UploadedFile::fake()->createWithContent('changes.csv', "CLAB ID,Status\nCLAB000001,Expired\n"))
            ->call('reviewImport')
            ->assertHasErrors('file')
            ->assertSee('Missing: Company name, Reason');
    }

    /** A minimal .xlsx with shared strings, like Excel writes. */
    private function xlsx(array $rows): string
    {
        $strings = [];
        $sheet = '';
        foreach ($rows as $r => $row) {
            $sheet .= '<row r="'.($r + 1).'">';
            foreach ($row as $c => $value) {
                $strings[] = $value;
                $sheet .= '<c r="'.chr(65 + $c).($r + 1).'" t="s"><v>'.(count($strings) - 1).'</v></c>';
            }
            $sheet .= '</row>';
        }

        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.implode('', array_map(fn ($s) => '<si><t>'.htmlspecialchars($s).'</t></si>', $strings)).'</sst>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$sheet.'</sheetData></worksheet>');
        $zip->close();

        return tap(file_get_contents($path), fn () => unlink($path));
    }

    public function test_contractor_dashboard_counts_contractors_and_links_each_row_to_the_filtered_list(): void
    {
        $big = $this->contractor(['name' => 'Big Bina Sdn. Bhd.', 'cidb_grade' => 'G7']);
        $small = $this->contractor(['name' => 'Small Bina Sdn. Bhd.', 'cidb_grade' => 'G1', 'status' => 'suspended', 'membership_status' => 'expired', 'cidb_expires_at' => today()->subDay()]);
        $this->contractor(['name' => 'New Bina Sdn. Bhd.', 'cidb_grade' => 'G1', 'status' => 'expired', 'membership_expires_at' => today()->addDays(10), 'cidb_expires_at' => today()]);
        $this->contractor(['name' => 'Paused Bina Sdn. Bhd.', 'status' => 'suspended']);
        $this->worker($big, 'Ram');
        $this->worker($big, 'Hari');
        $this->worker($small, 'Karim')->update(['permit_expires_at' => today()->subDay()]);
        $this->worker($small, 'Gone')->update(['status' => 'inactive']);
        $rows = fn (array $rows) => array_map(fn (array $row) => [$row['label'], $row['count']], $rows);

        $dashboard = Livewire::actingAs(User::factory()->create())->test(Dashboard::class)->instance();

        $this->assertSame(['total' => 4, 'active' => 1, 'suspended' => 2, 'suspended_for_permits' => 1, 'expiring' => 1, 'workers' => 3, 'employers' => 2], $dashboard->stats);
        $this->assertSame([['Active', 1], ['Suspended', 2], ['Expired', 1]], $rows($dashboard->statusRows));
        $this->assertSame([['Active', 3], ['Inactive', 1]], $rows($dashboard->membershipRows));
        $this->assertSame([['Active', 3], ['Inactive', 1]], $rows($dashboard->cidbRows));
        $this->assertSame([['Grade G1', 2], ['Grade G3', 1], ['Grade G7', 1]], $rows($dashboard->gradeRows));
        $this->assertSame([['Big Bina Sdn. Bhd.', 2], ['Small Bina Sdn. Bhd.', 1], ['New Bina Sdn. Bhd.', 0], ['Paused Bina Sdn. Bhd.', 0]], $rows($dashboard->largestRows));
        $this->assertSame(
            [route('contractors.index', ['status' => 'suspended']), route('contractors.index', ['membership' => 'expired']), route('contractors.index', ['cidb' => 'expired']), route('contractors.index', ['grade' => 'G1']), route('contractors.show', $big)],
            [$dashboard->statusRows[1]['url'], $dashboard->membershipRows[1]['url'], $dashboard->cidbRows[1]['url'], $dashboard->gradeRows[0]['url'], $dashboard->largestRows[0]['url']],
        );

        $small->update(['cidb_expires_at' => null]);
        $this->assertSame(
            [['Active', 3], ['Inactive', 0], ['No expiry date', 1]],
            $rows(Livewire::test(Dashboard::class)->instance()->cidbRows),
        );

        $this->get(route('contractors.dashboard'))->assertOk()
            ->assertSeeInOrder(['Dashboard', 'All Contractors', 'Change Status', 'Contractor Dashboard'])
            ->assertSee('href="'.route('contractors.dashboard').'"', false);
    }
}
