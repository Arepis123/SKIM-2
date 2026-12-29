<?php

namespace Tests\Feature;

use App\Livewire\Labour\EditWorker;
use App\Livewire\Labour\UploadWorkerDocuments;
use App\Livewire\Labour\WorkerDetails;
use App\Models\ActivityLog;
use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\LocalTransfer;
use App\Models\Recruiter;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerBankAccount;
use App\Models\WorkerDocument;
use App\Models\WorkerPastPassport;
use App\Models\WorkerPastPermit;
use App\Models\WorkerTrade;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class WorkerDetailsTest extends TestCase
{
    use RefreshDatabase;

    private function contractor(array $attributes = []): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create(array_merge([
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => "Contractor {$n} Sdn. Bhd.",
            'ssm_no' => "S{$n}", 'cidb_grade' => 'G5', 'cidb_expires_at' => today()->addYear(), 'state' => 'Selangor',
            'hq_city' => 'Shah Alam', 'pic_name' => 'PIC', 'phone' => '012', 'workers' => 0, 'status' => 'active',
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01',
        ], $attributes));
    }

    /** Riadi Siahaan, as on the legacy worker form, moved from $from to $to by local transfer. */
    private function riadi(Contractor $from, Contractor $to): Worker
    {
        $worker = $to->workerRecords()->create([
            'name' => 'Riadi Siahaan', 'passport_no' => 'E2087904', 'permit_no' => 'EP900516228180525F09', 'nationality' => 'Indonesia',
            'gender' => 'male', 'date_of_birth' => '2002-12-29', 'place_of_birth' => 'Siborna', 'passport_issue_place' => 'Pematang Siantar',
            'phone' => '+601115378574', 'address_line1' => 'No. 18', 'address_line2' => 'Jalan Abdullah, Pekan Jabi', 'address_line3' => 'Segamat',
            'postcode' => '85000', 'state' => 'Johor',
            'next_of_kin_name' => 'Saut Halomoan Siahaan', 'next_of_kin_relationship' => 'Father',
            'salary' => 1500, 'socso_no' => '202302658717',
            'green_card_expires_at' => today()->addYear(),
            'entered_at' => '2023-02-28', 'permit_expires_at' => today()->addDays(30), 'passport_expires_at' => '2033-01-11',
            'contract_expires_at' => today()->subMonth(), 'person_in_charge' => 'Farhana Zainal',
        ])->fresh();
        $worker->trades()->create(['code' => 'GW']);

        $transfer = LocalTransfer::create([
            'from_contractor_id' => $from->id, 'to_contractor_id' => $to->id, 'reference_no' => 'LT-2405-00003',
            'workers_count' => 1, 'status' => 'completed', 'submitted_at' => '2024-05-02', 'completed_at' => '2024-05-10',
        ]);
        $worker->employments()->create(['contractor_id' => $from->id, 'started_at' => '2023-02-28', 'ended_at' => '2024-05-10']);
        $worker->employments()->create(['contractor_id' => $to->id, 'local_transfer_id' => $transfer->id, 'started_at' => '2024-05-10']);

        return $worker;
    }

    public function test_worker_details_has_the_five_tabs_for_those_who_open_labour(): void
    {
        $worker = $this->riadi($this->contractor(), $this->contractor(['name' => 'Seng Chong Tinsmith']));

        $this->actingAs(User::factory()->create())->get(route('labour.workers.show', $worker))
            ->assertOk()
            ->assertSeeInOrder(['Labour', 'All Labours', 'Labour Details'])
            ->assertSeeInOrder(['Riadi Siahaan', 'E2087904', 'Active'])
            ->assertSeeInOrder(['Movement status', 'Hired', 'Work permit (PLKS)', 'Expiring', 'Passport', 'Valid', 'In Malaysia', '3 years'])
            ->assertSeeInOrder(['Overview', 'Biodata', 'Skill', 'Employment', 'Documents'])
            ->assertSeeInOrder(['Passport no.', 'E2087904', 'Passport expiry', '11 Jan 2033', 'Nationality', 'Indonesia',
                'Permit no. (PLKS)', 'EP900516228180525F09', 'Permit expiry', today()->addDays(30)->format('d M Y')])
            ->assertSeeInOrder(['Work trades', 'General Worker', 'Salary', 'RM 1,500.00', 'Phone', '+601115378574'])
            ->assertSeeInOrder(['Labour compliance', '3 of 5 not in place.', 'CIDB Green Card', 'Available', 'Skill certificate (SKK)', 'Not available',
                'SOCSO', 'Available', 'EPF', 'Not available', 'Not registered'])
            ->assertSee('Local transfer');

        // Management too, once Super Admin tick Labour
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT]))->get(route('labour.workers.show', $worker))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT, 'modules' => ['labour']]))
            ->get(route('labour.workers.show', $worker))->assertOk()->assertSee('Apply for leave');
    }

    public function test_a_worker_away_on_leave_shows_its_dates_under_the_movement_status(): void
    {
        $this->travelTo('2026-12-17');
        $worker = $this->riadi($this->contractor(), $this->contractor());
        $leave = fn (string $from, string $returnBy, array $attributes = []) => LeaveApplication::create(array_merge([
            'worker_id' => $worker->id, 'contractor_id' => $worker->contractor_id, 'reason' => 'Wedding', 'destination' => 'Medan',
            'leave_from' => $from, 'return_by' => $returnBy, 'status' => 'approved', 'applied_by' => 'Aida', 'applied_at' => now()->subMonth(),
        ], $attributes));
        $page = fn () => $this->actingAs(User::factory()->create())->get(route('labour.workers.show', $worker))->assertOk();

        // Back already, not approved, or not started: nothing
        $leave('2026-11-01', '2026-11-20', ['returned_at' => '2026-11-19']);
        $leave('2026-12-12', '2026-12-20', ['status' => 'pending']);
        $next = $leave('2026-12-28', '2027-01-10');
        $page()->assertDontSee(['On leave ·', 'Not returned ·']);

        $away = $leave('2026-12-10', '2026-12-24');
        $page()->assertSeeInOrder(['Movement status', 'Hired', 'Active · Normal worker', 'On leave · 10 Dec – 24 Dec 2026', 'Work permit (PLKS)']);

        // Past the return date with no return recorded: still away, in red
        $this->travelTo('2026-12-27');
        $page()->assertSeeHtml('<span class="stat-note-line expiry-expired">Not returned · 10 Dec – 24 Dec 2026</span>');

        // Leave across the new year shows both years
        $away->update(['returned_at' => '2026-12-26']);
        $this->travelTo('2026-12-30');
        $page()->assertSee('On leave · 28 Dec 2026 – 10 Jan 2027')->assertDontSee('10 Dec – 24 Dec 2026');
    }

    public function test_the_full_activity_log_shows_20_events_at_a_time(): void
    {
        $worker = $this->riadi($this->contractor(), $this->contractor());
        foreach (range(1, 25) as $day) {
            $worker->statusChanges()->create([
                'from_status' => 'active', 'from_substatus' => 'Hired', 'to_status' => 'active', 'to_substatus' => 'Renewal In-Progress',
                'reason' => "Check {$day}", 'changed_by' => 'Aida', 'changed_at' => today()->subDays(26 - $day),
            ]);
        }
        $logged = fn (int $day) => "From Active · Hired. Check {$day}. By Aida.";

        // 25 changes, the entry and two employers
        $page = Livewire::actingAs(User::factory()->create())->test(WorkerDetails::class, ['worker' => $worker])
            ->assertSee([$logged(25), $logged(6), 'Showing 20 of 28'])->assertDontSee($logged(5))
            ->call('showMoreActivity')
            ->assertSee([$logged(5), $logged(1)])->assertDontSeeHtml('wire:click="showMoreActivity"');
    }

    public function test_biodata_skill_and_employment_tabs_show_the_legacy_form_fields(): void
    {
        $first = $this->contractor(['name' => 'Bina Awal Sdn. Bhd.', 'state' => 'Perak']);
        $current = $this->contractor(['name' => 'Seng Chong Tinsmith', 'state' => 'Johor']);
        $worker = $this->riadi($first, $current);
        $page = Livewire::actingAs(User::factory()->create())->test(WorkerDetails::class, ['worker' => $worker]);

        $page->set('tab', 'biodata')
            ->assertSeeInOrder(['Personal details', 'Male', '29 Dec 2002', 'Siborna', 'Indonesia', '+601115378574', 'No. 18, Jalan Abdullah, Pekan Jabi, Segamat, 85000 Johor'])
            ->assertSeeInOrder(['Passport and permit', 'E2087904', 'Pematang Siantar', '11 Jan 2033', 'EP900516228180525F09'])
            ->assertSeeInOrder(['Next of kin', 'Saut Halomoan Siahaan', 'Father'])
            ->assertSeeInOrder(['Bank and contributions', 'SOCSO', '202302658717', 'EPF']);

        $page->set('tab', 'skill')
            ->assertSeeInOrder(['Trade and skill', 'General Worker', 'Not accredited'])
            ->assertSeeInOrder(['CIDB Green Card', 'Status', 'Valid', 'Expiry', today()->addYear()->format('d M Y')])->assertDontSee(['Card no.', 'Biometric']);

        $page->set('tab', 'employment')
            ->assertSeeInOrder(['Current employment', 'Seng Chong Tinsmith', 'Johor', '10 May 2024', 'Expired', 'RM 1,500.00', 'Farhana Zainal'])
            ->assertSeeInOrder(['First employer', 'Bina Awal Sdn. Bhd.', 'Previous employer', 'Bina Awal Sdn. Bhd.'])
            ->assertSeeInOrder(['Employer history', '2 employers.', 'Seng Chong Tinsmith', 'Current', 'LT-2405-00003', 'Bina Awal Sdn. Bhd.', 'Perak', '28 Feb 2023', '10 May 2024']);
    }

    public function test_several_documents_are_uploaded_at_once_and_every_version_is_kept(): void
    {
        Storage::fake();
        $worker = $this->riadi($this->contractor(), $this->contractor());
        $pdf = fn (string $name) => UploadedFile::fake()->create($name, 200, 'application/pdf');
        $aida = User::factory()->create(['name' => 'Aida']);
        $upload = fn () => Livewire::actingAs($aida)->test(UploadWorkerDocuments::class, ['worker' => $worker->fresh()]);

        $page = Livewire::actingAs($aida)->test(WorkerDetails::class, ['worker' => $worker])
            ->set('tab', 'documents')
            ->assertSee('0 documents on file')
            ->assertSee(route('labour.workers.upload-documents', $worker));

        $upload()
            ->call('submit')->assertHasErrors('files')
            // Types are guessed from the file names; passport and permit rows get the worker's numbers.
            ->set('incoming', [$pdf('E2087904-PLKS_4.pdf'), UploadedFile::fake()->image('riadi.jpg'), $pdf('scan-letter.pdf'), $pdf('laporan-polis.pdf')])
            ->assertCount('files', 4)
            ->assertSet('uploads.3.type', 'police_report')->assertSet('uploads.3.description', '')
            ->call('removeUpload', 3)
            ->assertCount('files', 3)
            ->assertSet('uploads.0.type', 'permit')->assertSet('uploads.0.file_no', 'EP900516228180525F09')
            ->assertSet('uploads.1.type', 'photo')->assertSet('uploads.1.file_no', '')
            ->assertSet('uploads.2.type', 'other')
            ->set('uploads.1.type', 'passport')->assertSet('uploads.1.file_no', 'E2087904')
            ->set('uploads.1.type', 'photo')->assertSet('uploads.1.file_no', '')
            ->call('submit')
            ->assertHasErrors('uploads.2.description')
            ->set('uploads.2.description', 'Visa')
            ->set('uploads.0.file_no', '')->call('submit')->assertHasErrors('uploads.0.file_no')
            ->set('uploads.0.file_no', 'KDN/16031/EKAXT1458256')->call('submit')->assertHasErrors('uploads.0.file_no')
            ->set('uploads.0.file_no', 'EP900516228180525F09')
            ->call('submit')
            ->assertHasNoErrors()
            ->assertRedirect(route('labour.workers.show', ['worker' => $worker, 'tab' => 'documents']));
        $this->assertSame('3 documents uploaded.', session('toast'));
        $page->call('$refresh')->assertSee('3 documents on file');

        $permit = $worker->documents()->where('type', 'permit')->first();
        $this->assertSame(['E2087904-PLKS-1.pdf', 1, 'EP900516228180525F09', 'E2087904-PLKS_4.pdf', 'Aida'],
            [$permit->file_name, $permit->sequence, $permit->file_no, $permit->original_name, $permit->uploaded_by]);
        Storage::assertExists($permit->path);
        $this->assertSame('Visa', $worker->documents()->where('type', 'other')->value('description'));

        // A second permit is the next version and becomes current. Its no. replaces the worker's permit no. once staff say
        // it is a new permit, with its expiry (at most a year after the one now): the one replaced is kept.
        $other = $worker->contractor->workerRecords()->create(['name' => 'Other', 'passport_no' => 'B1', 'nationality' => 'Nepal', 'permit_no' => 'EP111111111111111A11']);
        $renewedUntil = $worker->permit_expires_at->copy()->addYear();
        $upload()->set('incoming', [$pdf('plks-2025.pdf')])
            ->set('uploads.0.file_no', 'EP111111111111111A11')->call('submit')->assertHasErrors('uploads.0.file_no')
            ->set('uploads.0.file_no', 'ep222222222222222b22')->assertSee('Permit no. (PLKS) EP900516228180525F09 → EP222222222222222B22')
            ->call('submit')->assertHasErrors(['numberChoices.permit' => 'required'])
            ->set('numberChoices.permit', 'new')->set('newDetails.permit.expires_at', $renewedUntil->copy()->addDay()->toDateString())
            ->call('submit')->assertHasErrors(['newDetails.permit.expires_at' => 'before_or_equal'])
            ->set('newDetails.permit.expires_at', $renewedUntil->toDateString())->call('submit')->assertHasNoErrors();
        $this->assertSame('1 document uploaded. New permit EP222222222222222B22, expiring '.$renewedUntil->format('d M Y').'.', session('toast'));
        $this->assertSame([$renewedUntil->toDateString(), 'EP900516228180525F09', 'New PLKS uploaded'],
            [$worker->fresh()->permit_expires_at->toDateString(), $worker->pastPermits()->sole()->permit_no, $worker->pastPermits()->sole()->note]);
        // The latest of each type: the earlier permit is listed only once its older versions are opened.
        $page->call('$refresh')->assertSee('Download E2087904-PLKS-2.pdf')->assertSee('1 older version')->assertDontSee('Download E2087904-PLKS-1.pdf');
        $this->assertSame('EP222222222222222B22', $worker->fresh()->permit_no);
        $list = $page->instance()->documentList();
        $this->assertSame(['PLKS-2', 'PLKS-1'], $list->where('type', 'permit')->map->code()->values()->all());
        $this->assertSame([true, false], $list->where('type', 'permit')->pluck('is_current')->values()->all());

        // Open the older versions, download and delete.
        $page->set('docType', 'permit')->assertSee('Download E2087904-PLKS-2.pdf')->assertSee('Download E2087904-PLKS-1.pdf')
            ->assertDontSee('Download E2087904-DOC-1.pdf');
        $latest = $worker->documents()->where('type', 'permit')->where('sequence', 2)->first();
        $page->call('downloadDocument', $latest->id)->assertFileDownloaded('E2087904-PLKS-2.pdf');
        $page->call('confirmDelete', $latest->id)->assertSee('Delete E2087904-PLKS-2.pdf?')->call('deleteDocument');
        $this->assertModelMissing($latest);
        Storage::assertMissing($latest->path);
        $this->assertSame(3, $worker->documents()->count());

        // A new passport, with its expiry: its no. becomes the worker's, the previous one becomes the old passport no.,
        // and the file is named after the new passport.
        $upload()->set('incoming', [$pdf('passport-new.pdf')])
            ->assertSet('uploads.0.type', 'passport')->assertSet('uploads.0.file_no', 'E2087904')->assertDontSee('Correcting a mistake')
            ->set('uploads.0.file_no', 'b1')->call('submit')->assertHasErrors('uploads.0.file_no')
            ->assertSee('Another worker has this passport no.')
            ->set('uploads.0.file_no', '')->call('submit')->assertHasErrors('uploads.0.file_no')
            ->set('uploads.0.file_no', 'c 3194402')->set('numberChoices.passport', 'new')->call('submit')->assertHasErrors(['newDetails.passport.expires_at' => 'required'])
            ->set('newDetails.passport.issue_place', 'Medan')->set('newDetails.passport.expires_at', '2036-01-31')->set('newDetails.passport.reason', 'Pages full')->call('submit')->assertHasNoErrors();
        $this->assertSame('1 document uploaded. New passport C3194402; E2087904 is now the old passport no.', session('toast'));
        $page->set('docType', 'passport')->assertSee('C3194402-PASS-1.pdf');
        $worker->refresh();
        $this->assertSame(['C3194402', 'E2087904', 'Medan', '2036-01-31'], [$worker->passport_no, $worker->old_passport_no, $worker->passport_issue_place, $worker->passport_expires_at->toDateString()]);
        $this->assertSame(['E2087904', 'New passport uploaded', 'Pages full'], [$worker->pastPassports()->sole()->passport_no, $worker->pastPassports()->sole()->note, $worker->pastPassports()->sole()->reason]);

        // A mistake in the no. put right by an upload: corrected in place, nothing kept or moved.
        $upload()->set('incoming', [$pdf('passport-scan.pdf')])->set('uploads.0.file_no', 'C3194403')
            ->set('numberChoices.passport', 'correction')->call('submit')->assertHasNoErrors();
        $this->assertSame('1 document uploaded. Passport no. corrected to C3194403.', session('toast'));
        $worker->refresh();
        $this->assertSame(['C3194403', 'E2087904', 1], [$worker->passport_no, $worker->old_passport_no, $worker->pastPassports()->count()]);

        // A rescan of an earlier passport or PLKS keeps the current numbers, and asks nothing.
        $upload()->set('incoming', [$pdf('old-passport.pdf'), $pdf('plks-2023.pdf')])
            ->set('uploads.0.file_no', 'E2087904')->set('uploads.1.file_no', 'EP900516228180525F09')->assertDontSee('Correcting a mistake')
            ->call('submit')->assertHasNoErrors();
        $worker->refresh();
        $this->assertSame(['C3194403', 'E2087904', 'EP222222222222222B22'], [$worker->passport_no, $worker->old_passport_no, $worker->permit_no]);
    }

    public function test_a_pdf_or_image_opens_in_the_browser_only_from_its_own_worker_and_for_those_who_open_labour(): void
    {
        Storage::fake();
        $worker = $this->riadi($this->contractor(), $this->contractor());
        $other = $worker->contractor->workerRecords()->create(['name' => 'Other', 'passport_no' => 'B1', 'nationality' => 'Nepal']);
        $staff = User::factory()->create();
        $permit = WorkerDocument::store($worker, UploadedFile::fake()->create('plks.pdf', 200, 'application/pdf'), 'permit', $staff);
        $view = route('labour.workers.document', [$worker, $permit]);

        Livewire::actingAs($staff)->test(WorkerDetails::class, ['worker' => $worker])->set('tab', 'documents')->assertSee($view);

        $this->actingAs($staff)->get($view)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename=E2087904-PLKS-1.pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('Document: E2087904-PLKS-1.pdf', ActivityLog::where('action', 'viewed')->sole()->description);

        // Not through another worker's page, and not for those who don't open Labour.
        $this->get(route('labour.workers.document', [$other, $permit]))->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT, 'modules' => ['contractor']]))->get($view)->assertForbidden();

        // Any other kind of file (one brought over from the legacy system, say) is only downloaded, never shown in the page.
        Storage::put('worker-documents/legacy.html', '<script>alert(1)</script>');
        $legacy = $worker->documents()->create(['type' => 'other', 'sequence' => 1, 'file_name' => 'E2087904-DOC-1.html', 'path' => 'worker-documents/legacy.html', 'size' => 26, 'uploaded_by' => 'Aida', 'uploaded_at' => now()]);
        $this->actingAs($staff)->get(route('labour.workers.document', [$worker, $legacy]))->assertNotFound();
    }

    public function test_staff_delete_only_the_documents_they_uploaded_and_a_super_admin_any(): void
    {
        Storage::fake();
        $worker = $this->riadi($this->contractor(), $this->contractor());
        [$aida, $faizal] = [User::factory()->create(['name' => 'Aida']), User::factory()->create(['name' => 'Faizal'])];
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $aidas = WorkerDocument::store($worker, UploadedFile::fake()->create('plks.pdf', 200, 'application/pdf'), 'permit', $aida);
        // From before uploads were linked to users: a name only.
        $unlinked = $worker->documents()->create(['type' => 'other', 'sequence' => 1, 'file_name' => 'E2087904-DOC-1.pdf', 'size' => 100, 'uploaded_by' => 'Aida', 'uploaded_at' => now()]);
        $documents = fn (User $user) => Livewire::actingAs($user)->test(WorkerDetails::class, ['worker' => $worker])->set('tab', 'documents');

        $documents($faizal)->assertSee('Only Aida or a Super Admin can delete this')->call('confirmDelete', $aidas->id)->assertForbidden();
        $documents($faizal)->set('deletingId', $aidas->id)->call('deleteDocument')->assertForbidden();
        $documents($aida)->assertSee('Only a Super Admin can delete this')->call('confirmDelete', $unlinked->id)->assertForbidden();
        $this->assertSame(2, $worker->documents()->count());

        $documents($aida)->call('confirmDelete', $aidas->id)->call('deleteDocument')->assertHasNoErrors();
        $documents($admin)->call('confirmDelete', $unlinked->id)->call('deleteDocument')->assertHasNoErrors();
        $this->assertSame(0, $worker->documents()->count());
    }

    public function test_documents_on_file_are_linked_to_their_uploader_only_where_one_user_has_that_name(): void
    {
        $worker = $this->riadi($this->contractor(), $this->contractor());
        $aida = User::factory()->create(['name' => 'Aida']);
        User::factory()->count(2)->create(['name' => 'Lim']);
        foreach (['Aida', 'Lim', 'Officer'] as $i => $name) {
            $worker->documents()->create(['type' => 'other', 'sequence' => $i + 1, 'file_name' => "doc-{$i}.pdf", 'size' => 100, 'uploaded_by' => $name, 'uploaded_at' => now()]);
        }

        $migration = require database_path('migrations/2026_12_19_175030_link_worker_documents_to_the_user_who_uploaded_them.php');
        $migration->down();
        $migration->up();

        $this->assertSame(['Aida' => $aida->id, 'Lim' => null, 'Officer' => null], $worker->documents()->reorder('sequence')->pluck('uploaded_by_id', 'uploaded_by')->all());
    }

    public function test_a_police_report_is_filed_under_its_own_type_with_its_report_no(): void
    {
        Storage::fake();
        $worker = $this->riadi($this->contractor(), $this->contractor());
        $staff = User::factory()->create();

        Livewire::actingAs($staff)->test(UploadWorkerDocuments::class, ['worker' => $worker])
            ->set('incoming', [UploadedFile::fake()->create('police-report-cancel-permit.pdf', 200, 'application/pdf')])
            ->assertSet('uploads.0.type', 'police_report')->assertSet('uploads.0.file_no', '')
            ->call('submit')->assertHasErrors('uploads.0.file_no')
            ->set('uploads.0.file_no', 'sentul/054321/26')
            ->call('submit')->assertHasNoErrors();
        Livewire::actingAs($staff)->test(WorkerDetails::class, ['worker' => $worker])->set('tab', 'documents')
            ->assertSee(['Police report', 'E2087904-POLICE-1.pdf', 'SENTUL/054321/26']);

        $report = $worker->documents()->sole();
        $this->assertSame(['police_report', 1, 'SENTUL/054321/26'], [$report->type, $report->sequence, $report->file_no]);
        // The report no. is the report's own, not the worker's permit no.
        $this->assertSame('EP900516228180525F09', $worker->fresh()->permit_no);
    }

    public function test_a_rejected_file_does_not_block_the_next_upload(): void
    {
        $worker = $this->riadi($this->contractor(), $this->contractor());

        Livewire::actingAs(User::factory()->create())->test(UploadWorkerDocuments::class, ['worker' => $worker])
            ->set('incoming', [UploadedFile::fake()->create('setup.exe', 10)])
            ->assertHasErrors(['incoming.0' => 'mimes'])
            ->assertCount('files', 0)
            ->set('incoming', [UploadedFile::fake()->create('plks.pdf', 200, 'application/pdf')])
            ->assertHasNoErrors()
            ->assertCount('files', 1);
    }

    public function test_the_details_are_edited_on_one_page_and_only_the_sections_changed_are_checked(): void
    {
        $worker = $this->riadi($this->contractor(), $this->contractor());
        $staff = User::factory()->create();
        $edit = fn (string $section = '') => Livewire::actingAs($staff)->withQueryParams(['section' => $section])->test(EditWorker::class, ['worker' => $worker->fresh()]);
        $tab = fn (string $tab) => route('labour.workers.show', ['worker' => $worker, 'tab' => $tab]);

        // Actions > Edit worker opens the page at the first card of the tab being looked at, or at the top
        $details = Livewire::actingAs($staff)->test(WorkerDetails::class, ['worker' => $worker]);
        $details->assertSee('href="'.route('labour.workers.edit', $worker).'"', false);
        $details->set('tab', 'biodata')->assertSee(route('labour.workers.edit', ['worker' => $worker, 'section' => 'personal']))
            ->assertDontSee(route('labour.workers.edit', ['worker' => $worker, 'section' => 'passport']));
        $details->set('tab', 'employment')->assertSee(route('labour.workers.edit', ['worker' => $worker, 'section' => 'employment']));
        $this->get(route('labour.workers.edit', ['worker' => $worker, 'section' => 'passport']))->assertOk()
            ->assertSeeInOrder(['Edit Worker', 'Riadi Siahaan', 'Personal details', 'Passport and permit', 'Next of kin', 'Bank and contributions', 'Trade and skill', 'CIDB Green Card', 'Current employment']);

        // Personal details: loaded into the form, checked, saved, and back on the Biodata tab.
        $edit('personal')
            ->assertSet('form.name', 'Riadi Siahaan')->assertSet('form.date_of_birth', '2002-12-29')->assertSet('form.state', 'Johor')
            ->set('form.date_of_birth', today()->subYears(17)->toDateString())->set('form.postcode', '850')->set('form.nationality', 'Atlantis')
            ->call('submit')
            ->assertHasErrors(['form.date_of_birth', 'form.postcode', 'form.nationality'])
            ->assertSee('The worker must be at least 18 years old.')
            ->set('form.date_of_birth', '2002-12-29')->set('form.postcode', '85000')->set('form.nationality', 'Indonesia')
            ->set('form.phone', '012-3456789')->set('form.place_of_birth', '  ')->set('form.home_address', 'Jl. Kenanga No. 4, RT.02/RW.011, Siborna')
            ->call('submit')
            ->assertHasNoErrors()
            ->assertRedirect($tab('biodata'));
        $this->assertSame('Personal details updated.', session('toast'));
        $worker->refresh();
        $this->assertSame(['+60123456789', null, 'Jl. Kenanga No. 4, RT.02/RW.011, Siborna'], [$worker->phone, $worker->place_of_birth, $worker->home_address]);

        // A new passport, added with its button: the one now becomes the old passport no.
        $edit('passport')->call('addRow', 'new_passport')->assertSet('form.new_passport.0.passport_no', '')->call('submit')->assertHasNoErrors();
        $this->assertSame('Nothing changed.', session('toast'), 'A new passport added and left blank is no change.');
        $edit('passport')->call('addRow', 'new_passport')->call('addRow', 'new_passport')->assertCount('form.new_passport', 1)
            ->set('form.new_passport.0.passport_no', 'e2087904')->set('form.new_passport.0.expires_at', today()->toDateString())
            ->call('submit')->assertHasErrors(['form.new_passport.0.passport_no' => 'not_in', 'form.new_passport.0.expires_at' => 'after'])
            ->assertSee('That is the passport now. To correct it, type over Passport no. above.')
            ->set('form.new_passport.0.passport_no', 'e3100200')->set('form.new_passport.0.expires_at', '2036-03-01')->call('submit')->assertHasNoErrors();
        $worker->refresh();
        $this->assertSame(['E3100200', 'E2087904', '2036-03-01', null], [$worker->passport_no, $worker->old_passport_no, $worker->passport_expires_at->toDateString(), $worker->passport_issue_place]);
        // Typed over, it is a mistake put right: nothing moves to Old passport no.
        $edit('passport')->set('form.passport_no', 'E3100201')->call('submit')->assertHasNoErrors();
        $this->assertSame(['E3100201', 'E2087904'], [$worker->fresh()->passport_no, $worker->fresh()->old_passport_no]);

        // The permit no. must be EP + 18 letters or digits, or an old sticker's PF + 7 digits; it is saved in capitals.
        foreach (['KDN/16031/EKAXT1458256', '900516228180525F09', 'EP900516228180525F0', 'PF123456', 'PF12345678', 'PA1234567', 'PF12345A7'] as $bad) {
            $edit('passport')->set('form.permit_no', $bad)->call('submit')->assertHasErrors('form.permit_no')->assertSee('The permit no. must start with EP');
        }
        $edit('passport')->set('form.permit_no', 'pf1234567')->call('submit')->assertHasNoErrors();
        $this->assertSame('PF1234567', $worker->fresh()->permit_no);
        $edit('passport')->set('form.permit_no', 'ep900516228180525f10')->call('submit')->assertHasNoErrors();
        $this->assertSame('EP900516228180525F10', $worker->fresh()->permit_no);

        // A work permit lasts a year: renewed, at most a year after the one on record
        $renewedUntil = today()->addDays(30)->addYear();
        $edit('passport')->set('form.permit_expires_at', $renewedUntil->copy()->addDay()->toDateString())->call('submit')
            ->assertHasErrors('form.permit_expires_at')->assertSee('A work permit lasts a year: the permit expiry can be at most '.$renewedUntil->format('d M Y').'.');
        $edit('passport')->set('form.permit_expires_at', $renewedUntil->toDateString())->call('submit')->assertHasNoErrors();
        $this->assertSame($renewedUntil->toDateString(), $worker->fresh()->permit_expires_at->toDateString());

        // Another worker's passport no. is refused.
        $worker->contractor->workerRecords()->create(['name' => 'Other', 'passport_no' => 'B7654321', 'nationality' => 'Nepal']);
        $edit('passport')->set('form.passport_no', 'B7654321')->call('submit')->assertHasErrors('form.passport_no');

        // Skill, Green Card and employment terms, changed together and saved at once.
        $recruiter = Recruiter::named('PT Bina Insan Mandiri', 'Indonesia');
        $edit()->assertSet('form.jtk_submitted', false)->assertSee('PT Bina Insan Mandiri · Indonesia')
            ->set('form.work_trades.0.code', 'TL')->set('form.work_trades.0.certificate_no', 'SKK/TL/2026/00012')->set('form.green_card_expires_at', null)
            ->set('form.recruiter_id', (string) ($recruiter->id + 1))->set('form.jtk_submitted', true)
            ->call('submit')->assertHasErrors(['form.work_trades.0.accredited_at', 'form.recruiter_id', 'form.jtk_reference_no'])
            ->set('form.work_trades.0.accredited_at', '2026-06-01')->set('form.recruiter_id', (string) $recruiter->id)
            ->set('form.jtk_reference_no', 'jtk/60k/2023/01234')->set('form.salary', '1800')->set('form.type', 'outsource')
            ->call('submit')->assertHasNoErrors()->assertRedirect($tab('skill'));
        $this->assertSame('3 sections updated: Trade and skill, CIDB Green Card, Current employment.', session('toast'));

        $worker->refresh();
        $this->assertSame([[['code' => 'TL', 'accredited_at' => '2026-06-01', 'certificate_no' => 'SKK/TL/2026/00012']], null, true, 'JTK/60K/2023/01234', '1800.00', 'outsource', $recruiter->id],
            [$worker->savedTrades(), $worker->green_card_expires_at, $worker->jtk_submitted, $worker->jtk_reference_no, $worker->salary, $worker->type, $worker->recruiter_id]);
        $this->assertSame(['label' => 'CIDB Green Card', 'ok' => false, 'note' => 'Not registered'], $worker->compliance()['green_card']);
        $page = Livewire::actingAs($staff)->test(WorkerDetails::class, ['worker' => $worker]);
        $page->set('tab', 'employment')->assertSee('PT Bina Insan Mandiri');
        $page->set('tab', 'skill')->assertSee('TL – Tiler', false)->assertSee('Accredited');

        // Only the sections changed are checked: a gap in another one (as in legacy records) does not block the save.
        $worker->update(['date_of_birth' => null]);
        $edit('bank')->call('addRow', 'bank_accounts')->set('form.bank_accounts.0.bank_name', 'Maybank')->set('form.bank_accounts.0.account_no', '114012345678')
            ->call('submit')->assertHasNoErrors()->assertRedirect($tab('biodata'));
        $this->assertSame([['bank_name' => 'Maybank', 'account_no' => '114012345678', 'holder_name' => null]], $worker->fresh()->savedBankAccounts());
        $edit()->call('submit')->assertHasNoErrors()->assertRedirect(route('labour.workers.show', $worker));
        $this->assertSame('Nothing changed.', session('toast'));
    }

    public function test_a_passport_or_permit_replaced_is_kept_and_listed_on_the_biodata_tab(): void
    {
        $worker = $this->riadi($this->contractor(), $this->contractor());
        $staff = User::factory()->create(['name' => 'Farah Aziz']);
        $edit = fn () => Livewire::actingAs($staff)->withQueryParams(['section' => 'passport'])->test(EditWorker::class, ['worker' => $worker->fresh()]);
        $oldPermitExpiry = $worker->permit_expires_at;

        // A mistake typed over is put right in place: nothing is kept
        $edit()->set('form.passport_no', 'E2087905')->set('form.permit_expires_at', $oldPermitExpiry->copy()->addDay()->toDateString())->call('submit')->assertHasNoErrors();
        $this->assertSame([0, 0, 'E2087905'], [$worker->pastPassports()->count(), $worker->pastPermits()->count(), $worker->fresh()->passport_no]);
        $edit()->set('form.passport_no', 'E2087904')->set('form.permit_expires_at', $oldPermitExpiry->toDateString())->call('submit')->assertHasNoErrors();

        // A new passport added: the one it replaces is kept, with its place of issue and expiry, when, by whom and how
        $edit()->call('addRow', 'new_passport')->set('form.new_passport.0.passport_no', 'E3100200')->set('form.new_passport.0.issue_place', 'Medan')
            ->set('form.new_passport.0.expires_at', '2036-03-01')->set('form.new_passport.0.reason', ' Passport lost ')->call('submit')->assertHasNoErrors();
        $passport = $worker->pastPassports()->sole();
        $this->assertSame(['E2087904', 'Pematang Siantar', '2033-01-11', today()->toDateString(), 'Farah Aziz', 'Added in Edit Worker', 'Passport lost'],
            [$passport->passport_no, $passport->issue_place, $passport->expires_at->toDateString(), $passport->replaced_on->toDateString(), $passport->replaced_by, $passport->note, $passport->reason]);
        Livewire::actingAs($staff)->test(WorkerDetails::class, ['worker' => $worker->fresh()])->assertSeeInOrder(['Past passports and permits', 'E2087904', 'Added in Edit Worker', 'Passport lost']);

        // A new permit: at most a year after the one now, the one it replaces kept
        $edit()->call('addRow', 'new_permit')->set('form.new_permit.0.expires_at', $oldPermitExpiry->copy()->addYear()->addDay()->toDateString())
            ->call('submit')->assertHasErrors(['form.new_permit.0.expires_at' => 'before_or_equal'])
            ->set('form.new_permit.0.permit_no', 'EP900516228180525F10')->set('form.new_permit.0.expires_at', $oldPermitExpiry->copy()->addYear()->toDateString())
            ->call('submit')->assertHasNoErrors();
        $permit = $worker->pastPermits()->sole();
        $this->assertSame(['EP900516228180525F09', $oldPermitExpiry->toDateString(), 'Added in Edit Worker'], [$permit->permit_no, $permit->expires_at->toDateString(), $permit->note]);
        $this->assertSame(['EP900516228180525F10', $oldPermitExpiry->copy()->addYear()->toDateString()], [$worker->fresh()->permit_no, $worker->fresh()->permit_expires_at->toDateString()]);

        // A permit no. filled in where there was none (as on some legacy records) replaces nothing
        Worker::whereKey($worker->id)->toBase()->update(['permit_no' => null]);
        $worker->refresh()->update(['permit_no' => 'EP900516228180525F11']);
        $this->assertSame(1, $worker->pastPermits()->count());

        // Biodata > Past passports and permits lists them, with an old passport no. from before they were kept
        $worker->update(['old_passport_no' => 'A1234567']);
        Livewire::actingAs($staff)->test(WorkerDetails::class, ['worker' => $worker->fresh()])->set('tab', 'biodata')
            ->assertSee('Past passports and permits')
            ->assertSeeInOrder(['Passports', 'E2087904', 'Pematang Siantar', '11 Jan 2033', today()->format('d M Y'), 'Farah Aziz', 'Added in Edit Worker',
                'A1234567', 'The old passport no. on the record', 'Work permits (PLKS)', 'EP900516228180525F09', $oldPermitExpiry->format('d M Y')]);
        $this->assertSame([], ActivityLog::whereIn('subject_type', [(new WorkerPastPassport)->getMorphClass(), (new WorkerPastPermit)->getMorphClass()])->pluck('id')->all());
    }

    public function test_a_worker_who_came_back_has_their_passport_on_both_records(): void
    {
        Storage::fake();
        $now = $this->contractor()->workerRecords()->create(['name' => 'Riadi Siahaan', 'passport_no' => 'E2087904', 'nationality' => 'Indonesia', 'gender' => 'male', 'passport_expires_at' => '2033-01-11'])->fresh();
        $before = $this->riadi($this->contractor(), $this->contractor());
        $before->update(['status' => 'inactive', 'substatus' => 'Com/Deported', 'came_back_as_id' => $now->id]);
        $other = $this->contractor()->workerRecords()->create(['name' => 'Budi Santoso', 'passport_no' => 'C1234567', 'nationality' => 'Indonesia']);
        $staff = User::factory()->create();
        $edit = fn (Worker $worker) => Livewire::actingAs($staff)->withQueryParams(['section' => 'passport'])->test(EditWorker::class, ['worker' => $worker->fresh()]);
        $upload = fn (Worker $worker, string $passportNo) => Livewire::actingAs($staff)->test(UploadWorkerDocuments::class, ['worker' => $worker->fresh()])
            ->set('incoming', [UploadedFile::fake()->create('passport.pdf', 200, 'application/pdf')])->set('uploads.0.type', 'passport')->set('uploads.0.file_no', $passportNo)->call('submit');

        foreach ([$before, $now] as $worker) {
            $edit($worker)->set('form.passport_issue_place', 'Medan')->call('submit')->assertHasNoErrors();
            $this->assertSame('Medan', $worker->fresh()->passport_issue_place);
        }
        $upload($now, 'E2087904')->assertHasNoErrors();

        // On a new passport since: a copy of the one before, still on the old record, is theirs and changes nothing
        Worker::replacing('Edit Worker', fn () => $now->fresh()->update(['passport_no' => 'E7777777']));
        $upload($now, 'e 2087904')->assertHasNoErrors();
        $upload($before, 'E7777777')->assertHasNoErrors();
        $this->assertSame(['E7777777', 'E2087904'], [$now->fresh()->passport_no, $before->fresh()->passport_no]);
        $edit($before)->set('form.passport_no', 'E7777777')->call('submit')->assertHasNoErrors();

        // So does a copy of a passport or permit the old record had before that
        $before->pastPassports()->create(['passport_no' => 'E1000001', 'replaced_on' => '2020-01-01', 'replaced_by' => 'Aida']);
        $before->pastPermits()->create(['permit_no' => 'EP900516228180525F01', 'replaced_on' => '2020-01-01', 'replaced_by' => 'Aida']);
        $upload($now, 'E1000001')->assertHasNoErrors();
        Livewire::test(UploadWorkerDocuments::class, ['worker' => $now->fresh()])->set('incoming', [UploadedFile::fake()->create('plks.pdf', 200, 'application/pdf')])
            ->set('uploads.0.type', 'permit')->set('uploads.0.file_no', 'EP900516228180525F01')->call('submit')->assertHasNoErrors();
        $this->assertSame(['E7777777', null], [$now->fresh()->passport_no, $now->fresh()->permit_no]);

        // Another worker's passport no. is still refused
        $edit($now)->set('form.passport_no', $other->passport_no)->call('submit')->assertHasErrors(['form.passport_no' => 'unique']);
        $this->assertSame('Another worker has this passport no.', $upload($now, 'C1234567')->errors()->first('uploads.0.file_no'));
    }

    public function test_phones_are_kept_international_and_one_that_cannot_be_told_is_refused(): void
    {
        $worker = $this->riadi($this->contractor(), $this->contractor());
        // From before, written the local way: the phone, and the next of kin's (Riadi is Indonesian)
        $worker->update(['phone' => '011-15378574', 'next_of_kin_phone' => '0812 3456 7890']);
        $edit = fn () => Livewire::actingAs(User::factory()->create())->test(EditWorker::class, ['worker' => $worker->fresh()]);

        // Kept the local way, the phone is no change, nor once flux:phone gives it international; saved with its
        // section, it is kept international
        $edit()->set('form.phone', '+601115378574')->call('review')->assertSet('done', true);
        $this->assertSame('Nothing changed.', session('toast'));
        $edit()->set('form.place_of_birth', 'Medan')->call('submit')->assertHasNoErrors();
        $this->assertSame(['+601115378574', 'Medan'], [$worker->fresh()->phone, $worker->fresh()->place_of_birth]);

        // The next of kin's is from the worker's home country, unless shaped like a Malaysian mobile
        $edit()->set('form.next_of_kin_name', 'Siti Siahaan')->call('submit')->assertHasNoErrors();
        $this->assertSame('+6281234567890', $worker->fresh()->next_of_kin_phone);
        $edit()->set('form.next_of_kin_phone', '012-345 6789')->call('submit')->assertHasNoErrors();
        $this->assertSame('+60123456789', $worker->fresh()->next_of_kin_phone);

        // Of a nationality not on the list (from legacy), it can't be told until its country is picked
        $worker->update(['nationality' => 'Kazakhstan', 'next_of_kin_phone' => '0701 234 5678']);
        $page = $edit()->set('form.next_of_kin_name', 'Aigerim')->call('submit')
            ->assertHasErrors(['form.next_of_kin_phone' => 'regex'])->assertSee(PhoneNumber::MESSAGE_WITH_COUNTRY);
        $page->set('form.next_of_kin_phone', '+77012345678')->call('submit')->assertHasNoErrors();
        $this->assertSame('+77012345678', $worker->fresh()->next_of_kin_phone);

        // Two numbers in one: refused
        $edit()->set('form.phone', '012-345 6789 / 03-1234 5678')->call('submit')
            ->assertHasErrors(['form.phone' => 'regex'])->assertSee(PhoneNumber::MESSAGE);
        $this->assertSame('+601115378574', $worker->fresh()->phone);
    }

    public function test_save_changes_lists_every_change_to_confirm_and_undo_puts_one_back(): void
    {
        $worker = $this->riadi($this->contractor(), $this->contractor());

        // The phone and salary meant, the place of birth changed by accident: all three listed, nothing saved yet.
        $page = Livewire::actingAs(User::factory()->create())->test(EditWorker::class, ['worker' => $worker])
            ->set('form.phone', '012-3456789')->set('form.place_of_birth', 'Medan')->set('form.salary', '1800')
            ->call('review')
            ->assertHasNoErrors()
            ->assertDispatched('modal-show', name: 'confirm-changes')
            ->assertSet('done', false)
            ->assertSeeInOrder(['Save these changes?', 'Personal details', 'Place of birth', 'Siborna', 'Medan', 'Phone', '+601115378574', '+60123456789', 'Current employment', 'Salary (RM)', '1,500.00', '1,800.00']);
        $this->assertSame('+601115378574', $worker->fresh()->phone);

        // Undo puts the accident back; the list stays open for the rest.
        $page->call('undo', 'place_of_birth')
            ->assertSet('form.place_of_birth', 'Siborna')
            ->assertNotDispatched('modal-close')
            ->assertDontSee('Medan');

        $page->call('submit')->assertRedirect(route('labour.workers.show', ['worker' => $worker, 'tab' => 'biodata']))->assertSet('done', true);
        $this->assertSame('2 sections updated: Personal details, Current employment.', session('toast'));
        $worker->refresh();
        $this->assertSame(['+60123456789', 'Siborna', '1800.00'], [$worker->phone, $worker->place_of_birth, $worker->salary]);
    }

    public function test_the_list_to_confirm_shows_values_as_read_and_what_follows_from_a_change(): void
    {
        $worker = $this->riadi($this->contractor(), $this->contractor());

        // A new passport moves the one now (as corrected) to Old passport no.: listed, with why, and no Undo of its own.
        // A new permit with no no. of its own keeps the one now. The permit no. typed again in small letters is saved
        // the same, so it isn't a change.
        $newPermit = $worker->permit_expires_at->copy()->addYear();
        $page = Livewire::actingAs(User::factory()->create())->test(EditWorker::class, ['worker' => $worker])
            ->set('form.passport_issue_place', 'Medan')
            ->call('addRow', 'new_passport')->set('form.new_passport.0.passport_no', 'e3100200')->set('form.new_passport.0.expires_at', '2036-03-01')
            ->call('addRow', 'new_permit')->set('form.new_permit.0.expires_at', $newPermit->toDateString())
            ->set('form.permit_no', 'ep900516228180525f09')
            ->set('form.jtk_submitted', true)->set('form.jtk_reference_no', 'JTK/60K/2023/01234')
            ->call('review')
            ->assertSee('Undo the change to Passport and permit: New passport')
            ->assertDontSee('Undo the change to Passport and permit: Old passport no.');

        $this->assertSame([
            'passport' => ['title' => 'Passport and permit', 'changes' => [
                'passport_issue_place' => ['label' => 'Place of issue', 'before' => 'Pematang Siantar', 'after' => 'Medan', 'follows' => null],
                'new_passport' => ['label' => 'New passport', 'before' => 'E2087904 · Medan · 11 Jan 2033', 'after' => 'E3100200 · 01 Mar 2036', 'follows' => null],
                'old_passport_no' => ['label' => 'Old passport no.', 'before' => null, 'after' => 'E2087904', 'follows' => 'The previous passport no.'],
                'new_permit' => ['label' => 'New permit', 'before' => 'EP900516228180525F09 · '.$worker->permit_expires_at->format('d M Y'),
                    'after' => 'EP900516228180525F09 · '.$newPermit->format('d M Y'), 'follows' => null],
            ]],
            'employment' => ['title' => 'Current employment', 'changes' => [
                'jtk_submitted' => ['label' => 'Submitted to JTK', 'before' => 'No', 'after' => 'Yes', 'follows' => null],
                'jtk_reference_no' => ['label' => 'JTK reference no.', 'before' => null, 'after' => 'JTK/60K/2023/01234', 'follows' => null],
            ]],
        ], $page->instance()->changeList);
    }

    public function test_each_trade_has_its_own_skill_certificate_and_each_change_is_logged_on_the_worker(): void
    {
        $worker = $this->riadi($this->contractor(), $this->contractor());
        $gw = $worker->trades()->sole();
        $staff = User::factory()->create();
        $edit = fn () => Livewire::actingAs($staff)->test(EditWorker::class, ['worker' => $worker->fresh()]);

        // A second trade, accredited; the same trade twice is refused, and a row added and left blank doesn't count
        $page = $edit()->assertSet('form.work_trades.0.code', 'GW')->call('addRow', 'work_trades')->call('addRow', 'work_trades')->call('addRow', 'work_trades')
            ->set('form.work_trades.1.code', 'TL')->set('form.work_trades.1.accredited_at', '2026-06-01')->set('form.work_trades.1.certificate_no', 'skk/tl/2026/00012')
            ->set('form.work_trades.2.code', 'GW')
            ->call('review')->assertHasErrors(['form.work_trades.2.code' => 'distinct'])->assertCount('form.work_trades', 3);
        $tlKey = $page->get('form.work_trades.1.key');
        $page->call('removeRow', 'work_trades', $page->get('form.work_trades.2.key'))->call('review')->assertHasNoErrors();
        $this->assertSame(["work_trades.{$tlKey}" => ['label' => 'Trade added', 'before' => null, 'after' => 'TL – Tiler · 01 Jun 2026 · SKK/TL/2026/00012', 'follows' => null]],
            $page->instance()->changeList['skill']['changes']);
        $page->call('submit')->assertHasNoErrors();

        $worker->refresh();
        $this->assertSame([
            ['code' => 'GW', 'accredited_at' => null, 'certificate_no' => null],
            ['code' => 'TL', 'accredited_at' => '2026-06-01', 'certificate_no' => 'SKK/TL/2026/00012'],
        ], $worker->savedTrades());
        $this->assertSame([true, '1 of 2 trades accredited'], [$worker->compliance()['skk']['ok'], $worker->compliance()['skk']['note']]);
        Livewire::actingAs($staff)->withQueryParams(['tab' => 'skill'])->test(WorkerDetails::class, ['worker' => $worker])
            ->assertSeeInOrder(['Trade and skill', 'GW – General Worker', 'Not accredited', 'TL – Tiler', 'Accredited', '01 Jun 2026', 'SKK/TL/2026/00012', 'CIDB Green Card']);

        // Logged on the worker as one change, not as trade records
        $log = ActivityLog::where('action', 'updated')->latest('id')->first();
        $this->assertSame([$worker->getMorphClass(), $worker->id, 'labour', ['work_trades' => ['GW', 'GW, TL (SKK/TL/2026/00012, 01 Jun 2026)']]],
            [$log->subject_type, $log->subject_id, $log->module, $log->fields]);
        $this->assertSame(0, ActivityLog::where('subject_type', (new WorkerTrade)->getMorphClass())->count());

        // A trade's certificate changed and another trade removed, each listed on its own; Undo brings the trade back
        $tl = $worker->trades()->where('code', 'TL')->sole();
        $page = $edit()->call('removeRow', 'work_trades', "t{$tl->id}")
            ->set('form.work_trades.0.accredited_at', '2025-03-01')->set('form.work_trades.0.certificate_no', 'SKK/GW/2025/00007')->call('review');
        $this->assertSame([
            "work_trades.t{$gw->id}.accredited_at" => ['label' => 'GW · Date accredited', 'before' => null, 'after' => '01 Mar 2025', 'follows' => null],
            "work_trades.t{$gw->id}.certificate_no" => ['label' => 'GW · Certificate no.', 'before' => null, 'after' => 'SKK/GW/2025/00007', 'follows' => null],
            "work_trades.t{$tl->id}" => ['label' => 'Trade removed', 'before' => 'TL – Tiler · 01 Jun 2026 · SKK/TL/2026/00012', 'after' => null, 'follows' => null],
        ], $page->instance()->changeList['skill']['changes']);
        $page->call('undo', "work_trades.t{$tl->id}")->assertSet('form.work_trades.1.code', 'TL')->call('submit')->assertHasNoErrors();
        $this->assertSame(['SKK/GW/2025/00007', 'SKK/TL/2026/00012'], $worker->fresh()->trades->pluck('certificate_no')->all());
        $this->assertSame([true, 'Accredited'], [$worker->fresh()->compliance()['skk']['ok'], $worker->fresh()->compliance()['skk']['note']]);
    }

    public function test_a_worker_has_any_number_of_bank_accounts_and_each_change_is_logged_on_the_worker(): void
    {
        $worker = $this->riadi($this->contractor(), $this->contractor());
        $staff = User::factory()->create();
        $edit = fn () => Livewire::actingAs($staff)->test(EditWorker::class, ['worker' => $worker->fresh()]);

        // Two accounts; the same account no. twice is refused
        $page = $edit()->call('addRow', 'bank_accounts')->call('addRow', 'bank_accounts')
            ->set('form.bank_accounts.0.bank_name', 'Maybank')->set('form.bank_accounts.0.account_no', '114012345678')
            ->set('form.bank_accounts.1.bank_name', 'CIMB Bank')->set('form.bank_accounts.1.account_no', '114012345678')
            ->call('review')->assertHasErrors(['form.bank_accounts.1.account_no' => 'distinct'])
            ->set('form.bank_accounts.1.account_no', ' 7001234567 ')->call('review')->assertHasNoErrors();
        [$maybankKey, $cimbKey] = [$page->get('form.bank_accounts.0.key'), $page->get('form.bank_accounts.1.key')];
        $this->assertSame([
            "bank_accounts.{$maybankKey}" => ['label' => 'Account added', 'before' => null, 'after' => 'Maybank · 114012345678', 'follows' => null],
            "bank_accounts.{$cimbKey}" => ['label' => 'Account added', 'before' => null, 'after' => 'CIMB Bank · 7001234567', 'follows' => null],
        ], $page->instance()->changeList['bank']['changes']);
        $page->call('submit')->assertHasNoErrors();

        $worker->refresh();
        $this->assertSame([['bank_name' => 'CIMB Bank', 'account_no' => '7001234567', 'holder_name' => null], ['bank_name' => 'Maybank', 'account_no' => '114012345678', 'holder_name' => null]], $worker->savedBankAccounts());
        $this->assertSame([true, 'CIMB Bank, Maybank'], [$worker->compliance()['bank']['ok'], $worker->compliance()['bank']['note']]);
        Livewire::actingAs($staff)->test(WorkerDetails::class, ['worker' => $worker])
            ->assertSeeInOrder(['Bank and contributions', 'Bank accounts', 'CIMB Bank', '7001234567', 'Maybank', '114012345678', 'Bank draft']);

        // Logged on the worker as one change, not as account records
        $this->assertSame(['bank_accounts' => [null, 'CIMB Bank 7001234567, Maybank 114012345678']], ActivityLog::where('action', 'updated')->latest('id')->first()->fields);
        $this->assertSame(0, ActivityLog::where('subject_type', (new WorkerBankAccount)->getMorphClass())->count());

        // An account no. corrected and another account removed, each listed on its own
        [$cimb, $maybank] = $worker->bankAccounts->all();
        $page = $edit()->call('removeRow', 'bank_accounts', "a{$cimb->id}")->set('form.bank_accounts.0.account_no', '114012345679')->call('review');
        $this->assertSame([
            "bank_accounts.a{$cimb->id}" => ['label' => 'Account removed', 'before' => 'CIMB Bank · 7001234567', 'after' => null, 'follows' => null],
            "bank_accounts.a{$maybank->id}.account_no" => ['label' => 'Maybank · Account no.', 'before' => '114012345678', 'after' => '114012345679', 'follows' => null],
        ], $page->instance()->changeList['bank']['changes']);
        $page->call('submit')->assertHasNoErrors();
        $this->assertSame([['bank_name' => 'Maybank', 'account_no' => '114012345679', 'holder_name' => null]], $worker->fresh()->savedBankAccounts());
        $this->assertSame(['bank_accounts' => ['CIMB Bank 7001234567, Maybank 114012345678', 'Maybank 114012345679']], ActivityLog::where('action', 'updated')->latest('id')->first()->fields);

        // Whose name the account is in, added to the account on record: still one account
        $account = $worker->fresh()->bankAccounts->sole();
        $page = $edit()->set('form.bank_accounts.0.holder_name', ' Riadi Santoso ')->call('review');
        $this->assertSame([
            "bank_accounts.a{$account->id}.holder_name" => ['label' => 'Maybank · Account holder', 'before' => null, 'after' => 'Riadi Santoso', 'follows' => null],
        ], $page->instance()->changeList['bank']['changes']);
        $page->call('submit')->assertHasNoErrors();
        $this->assertSame([$account->id, 'Riadi Santoso'], [$worker->fresh()->bankAccounts->sole()->id, $worker->fresh()->bankAccounts->sole()->holder_name]);
        $this->assertSame(['bank_accounts' => ['Maybank 114012345679', 'Maybank 114012345679 (Riadi Santoso)']], ActivityLog::where('action', 'updated')->latest('id')->first()->fields);
        Livewire::actingAs($staff)->test(WorkerDetails::class, ['worker' => $worker->fresh()])->assertSeeInOrder(['Bank accounts', '114012345679', 'Riadi Santoso', 'Bank draft']);
    }

    public function test_a_workers_email_is_optional_and_must_be_one(): void
    {
        $worker = $this->riadi($this->contractor(), $this->contractor());
        $staff = User::factory()->create();
        $edit = fn () => Livewire::actingAs($staff)->test(EditWorker::class, ['worker' => $worker->fresh()]);

        $edit()->set('form.email', 'riadi at example')->call('submit')->assertHasErrors(['form.email' => 'email']);
        $edit()->set('form.email', 'riadi@example.com')->call('submit')->assertHasNoErrors();
        $this->assertSame('riadi@example.com', $worker->fresh()->email);
        Livewire::actingAs($staff)->test(WorkerDetails::class, ['worker' => $worker->fresh()])->assertSeeInOrder(['Phone', 'Email', 'riadi@example.com', 'Current address']);

        $edit()->set('form.email', '')->call('submit')->assertHasNoErrors();
        $this->assertNull($worker->fresh()->email);
    }

    public function test_the_list_to_confirm_opens_only_for_changes_that_pass_and_closes_once_nothing_is_left(): void
    {
        $worker = $this->riadi($this->contractor(), $this->contractor());
        $edit = fn () => Livewire::actingAs(User::factory()->create())->test(EditWorker::class, ['worker' => $worker]);

        // A change that fails its check shows on the form, with no list.
        $edit()->set('form.postcode', '850')->call('review')->assertHasErrors('form.postcode')->assertNotDispatched('modal-show');

        // Nothing changed: back to the details page.
        $edit()->call('review')->assertRedirect(route('labour.workers.show', $worker))->assertSet('done', true);
        $this->assertSame('Nothing changed.', session('toast'));

        // Undoing the only change closes the list.
        $edit()->set('form.phone', '012-3456789')->call('review')->call('undo', 'phone')
            ->assertSet('form.phone', '+601115378574')->assertDispatched('modal-close', name: 'confirm-changes');

        // An Undo that leaves a pair half filled: saving fails its check, and the list closes to show it.
        $gw = $worker->trades()->sole();
        $edit()->set('form.work_trades.0.certificate_no', 'SKK/GW/2026/00012')->set('form.work_trades.0.accredited_at', '2026-06-01')->call('review')
            ->call('undo', "work_trades.t{$gw->id}.accredited_at")->assertNotDispatched('modal-close')
            ->call('submit')->assertHasErrors('form.work_trades.0.accredited_at')->assertDispatched('modal-close', name: 'confirm-changes');
        $this->assertNull($gw->fresh()->certificate_no);
    }

    public function test_the_photo_is_the_latest_photo_document_and_earlier_ones_are_kept(): void
    {
        Storage::fake();
        $worker = $this->riadi($this->contractor(), $this->contractor());
        $staff = User::factory()->create();

        // With no photo there is nothing to enlarge; once there is one, clicking it shows it larger
        $page = Livewire::actingAs($staff)->test(WorkerDetails::class, ['worker' => $worker])
            ->assertSee('Add photo')->assertDontSeeHtml('View photo of Riadi Siahaan')
            ->set('photo', UploadedFile::fake()->image('2024.jpg'))
            ->set('photo', UploadedFile::fake()->image('2025.jpg'))
            ->assertSee('Change photo')
            ->assertSeeHtml(['aria-label="View photo of Riadi Siahaan"', 'alt="Photo of Riadi Siahaan"']);

        $photos = $worker->documents()->where('type', 'photo')->reorder('sequence')->get();
        $this->assertSame(['E2087904-PHOTO-1.jpg', 'E2087904-PHOTO-2.jpg'], $photos->pluck('file_name')->all());
        $this->assertSame($photos[1]->id, $worker->fresh()->photo->id);
        $page->assertSee(route('labour.workers.photo', ['worker' => $worker, 'v' => $photos[1]->id]), false);

        // Opening it larger is in the Activity Logs; the photo shown on the page is not
        $page->call('viewPhoto');
        $this->actingAs($staff)->get(route('labour.workers.photo', $worker))->assertOk();
        $this->assertSame([[$staff->id, 'Photo: E2087904-PHOTO-2.jpg']],
            ActivityLog::where('action', 'viewed')->get()->map(fn (ActivityLog $entry) => [$entry->user_id, $entry->description])->all());
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT]))->get(route('labour.workers.photo', $worker))->assertForbidden(); // no Labour
        auth()->logout();
        $this->get(route('labour.workers.photo', $worker))->assertRedirect(route('login'));
    }

    public function test_worker_lists_link_to_the_details_page(): void
    {
        $c = $this->contractor();
        $worker = $c->workerRecords()->create(['name' => 'Budi Santoso', 'passport_no' => 'A1', 'nationality' => 'Indonesia', 'entered_at' => today()->subYear()]);
        $url = route('labour.workers.show', $worker);

        $this->actingAs(User::factory()->create());
        $this->get(route('labour.workers'))->assertSee($url, false);
        $this->get(route('contractors.show', [$c, 'tab' => 'workers']))->assertSee($url, false);
    }
}
