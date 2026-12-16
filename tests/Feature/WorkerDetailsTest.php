<?php

namespace Tests\Feature;

use App\Livewire\Labour\EditWorker;
use App\Livewire\Labour\UploadWorkerDocuments;
use App\Livewire\Labour\WorkerDetails;
use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\Recruiter;
use App\Models\User;
use App\Models\Worker;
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
            'phone' => '011-15378574', 'address_line1' => 'No. 18', 'address_line2' => 'Jalan Abdullah, Pekan Jabi', 'address_line3' => 'Segamat',
            'postcode' => '85000', 'state' => 'Johor',
            'next_of_kin_name' => 'Saut Halomoan Siahaan', 'next_of_kin_relationship' => 'Father',
            'salary' => 1500, 'socso_no' => '202302658717', 'work_trade' => 'GW', 'green_card_no' => 'GC1234567890',
            'green_card_expires_at' => today()->addYear(), 'biometric_registered' => true,
            'entered_at' => '2023-02-28', 'permit_expires_at' => today()->addDays(30), 'passport_expires_at' => '2033-01-11',
            'contract_expires_at' => today()->subMonth(), 'person_in_charge' => 'Farhana Zainal',
        ])->fresh();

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
            ->assertSeeInOrder(['Labour', 'All labours', 'Labour details'])
            ->assertSeeInOrder(['Riadi Siahaan', 'E2087904', 'Active'])
            ->assertSeeInOrder(['Movement status', 'Hired', 'Work permit (PLKS)', 'Expiring', 'Passport', 'Valid', 'In Malaysia', '3 years'])
            ->assertSeeInOrder(['Overview', 'Biodata', 'Skill', 'Employment', 'Documents'])
            ->assertSeeInOrder(['Labour compliance', '2 of 5 not in place.', 'CIDB Green Card', 'Available', 'Skill certificate (SKK)', 'Not available'])
            ->assertSee('Local transfer');

        // Management too, once Super Admin tick Labour
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT]))->get(route('labour.workers.show', $worker))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT, 'modules' => ['labour']]))
            ->get(route('labour.workers.show', $worker))->assertOk()->assertSee('Apply for leave');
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
            ->assertSeeInOrder(['Personal details', 'Male', '29 Dec 2002', 'Siborna', 'Indonesia', '011-15378574', 'No. 18, Jalan Abdullah, Pekan Jabi, Segamat, 85000 Johor'])
            ->assertSeeInOrder(['Passport and permit', 'E2087904', 'Pematang Siantar', '11 Jan 2033', 'EP900516228180525F09'])
            ->assertSeeInOrder(['Next of kin', 'Saut Halomoan Siahaan', 'Father'])
            ->assertSeeInOrder(['Bank and contributions', 'SOCSO no.', '202302658717']);

        $page->set('tab', 'skill')
            ->assertSeeInOrder(['Trade and skill', 'General Worker', 'Not accredited'])
            ->assertSeeInOrder(['CIDB Green Card', 'GC1234567890', 'Valid', 'Registered']);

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
            ->assertSee('0 documents on file.')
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
        $page->call('$refresh')->assertSee('3 documents on file.');

        $permit = $worker->documents()->where('type', 'permit')->first();
        $this->assertSame(['E2087904-PLKS-1.pdf', 1, 'EP900516228180525F09', 'E2087904-PLKS_4.pdf', 'Aida'],
            [$permit->file_name, $permit->sequence, $permit->file_no, $permit->original_name, $permit->uploaded_by]);
        Storage::assertExists($permit->path);
        $this->assertSame('Visa', $worker->documents()->where('type', 'other')->value('description'));

        // A second permit is the next version and becomes current, and its no. becomes the worker's permit no.
        $other = $worker->contractor->workerRecords()->create(['name' => 'Other', 'passport_no' => 'B1', 'nationality' => 'Nepal', 'permit_no' => 'EP111111111111111A11']);
        $upload()->set('incoming', [$pdf('plks-2025.pdf')])
            ->set('uploads.0.file_no', 'EP111111111111111A11')->call('submit')->assertHasErrors('uploads.0.file_no')
            ->set('uploads.0.file_no', 'ep222222222222222b22')->call('submit')->assertHasNoErrors();
        $page->call('$refresh')->assertSee('E2087904-PLKS-2.pdf')->assertSee('E2087904-PLKS-1.pdf');
        $this->assertSame('EP222222222222222B22', $worker->fresh()->permit_no);
        $list = $page->instance()->documentList();
        $this->assertSame(['PLKS-2', 'PLKS-1'], $list->where('type', 'permit')->map->code()->values()->all());
        $this->assertSame([true, false], $list->where('type', 'permit')->pluck('is_current')->values()->all());

        // Filter by type, download and delete.
        $page->set('docType', 'permit')->assertSee('Download E2087904-PLKS-2.pdf')->assertDontSee('Download E2087904-DOC-1.pdf');
        $latest = $worker->documents()->where('type', 'permit')->where('sequence', 2)->first();
        $page->call('downloadDocument', $latest->id)->assertFileDownloaded('E2087904-PLKS-2.pdf');
        $page->call('confirmDelete', $latest->id)->assertSee('Delete E2087904-PLKS-2.pdf?')->call('deleteDocument');
        $this->assertModelMissing($latest);
        Storage::assertMissing($latest->path);
        $this->assertSame(3, $worker->documents()->count());

        // A new passport: its no. becomes the worker's, the previous one becomes the old passport no.,
        // and the file is named after the new passport.
        $upload()->set('incoming', [$pdf('passport-new.pdf')])
            ->assertSet('uploads.0.type', 'passport')->assertSet('uploads.0.file_no', 'E2087904')
            ->set('uploads.0.file_no', 'b1')->call('submit')->assertHasErrors('uploads.0.file_no')
            ->assertSee('Another worker has this passport no.')
            ->set('uploads.0.file_no', '')->call('submit')->assertHasErrors('uploads.0.file_no')
            ->set('uploads.0.file_no', 'c3194402')->call('submit')->assertHasNoErrors();
        $this->assertSame('1 document uploaded. Passport no. updated to C3194402; E2087904 is now the old passport no.', session('toast'));
        $page->set('docType', '')->assertSee('C3194402-PASS-1.pdf');
        $worker->refresh();
        $this->assertSame(['C3194402', 'E2087904'], [$worker->passport_no, $worker->old_passport_no]);

        // A rescan of an earlier passport or PLKS keeps the current numbers.
        $upload()->set('incoming', [$pdf('old-passport.pdf'), $pdf('plks-2023.pdf')])
            ->set('uploads.0.file_no', 'E2087904')->set('uploads.1.file_no', 'EP900516228180525F09')
            ->call('submit')->assertHasNoErrors();
        $worker->refresh();
        $this->assertSame(['C3194402', 'E2087904', 'EP222222222222222B22'], [$worker->passport_no, $worker->old_passport_no, $worker->permit_no]);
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

        // A card's Edit button opens the page at that card
        Livewire::actingAs($staff)->test(WorkerDetails::class, ['worker' => $worker])->set('tab', 'biodata')
            ->assertSee(route('labour.workers.edit', ['worker' => $worker, 'section' => 'passport']));
        $this->get(route('labour.workers.edit', ['worker' => $worker, 'section' => 'passport']))->assertOk()
            ->assertSeeInOrder(['Edit worker', 'Riadi Siahaan', 'Personal details', 'Passport and permit', 'Next of kin', 'Bank and contributions', 'Trade and skill', 'CIDB Green Card', 'Current employment']);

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
        $this->assertSame(['012-3456789', null, 'Jl. Kenanga No. 4, RT.02/RW.011, Siborna'], [$worker->phone, $worker->place_of_birth, $worker->home_address]);

        // A new passport no.: the previous one becomes the old passport no.
        $edit('passport')->set('form.passport_no', 'e3100200')->set('form.passport_expires_at', '2036-03-01')->call('submit')->assertHasNoErrors();
        $worker->refresh();
        $this->assertSame(['E3100200', 'E2087904', '2036-03-01'], [$worker->passport_no, $worker->old_passport_no, $worker->passport_expires_at->toDateString()]);

        // The permit no. must be EP + 18 letters or digits; it is saved in capitals.
        foreach (['KDN/16031/EKAXT1458256', '900516228180525F09', 'EP900516228180525F0'] as $bad) {
            $edit('passport')->set('form.permit_no', $bad)->call('submit')->assertHasErrors('form.permit_no')->assertSee('The permit no. must start with EP');
        }
        $edit('passport')->set('form.permit_no', 'ep900516228180525f10')->call('submit')->assertHasNoErrors();
        $this->assertSame('EP900516228180525F10', $worker->fresh()->permit_no);

        // Another worker's passport no. is refused.
        $worker->contractor->workerRecords()->create(['name' => 'Other', 'passport_no' => 'B7654321', 'nationality' => 'Nepal']);
        $edit('passport')->set('form.passport_no', 'B7654321')->call('submit')->assertHasErrors('form.passport_no');

        // Skill, Green Card and employment terms, changed together and saved at once.
        $recruiter = Recruiter::named('PT Bina Insan Mandiri', 'Indonesia');
        $edit()->assertSet('form.jtk_submitted', false)->assertSee('PT Bina Insan Mandiri · Indonesia')
            ->set('form.work_trade', 'TL')->set('form.scc_ref_no', 'SKK/TL/2026/00012')->set('form.biometric_registered', false)
            ->set('form.recruiter_id', (string) ($recruiter->id + 1))->set('form.jtk_submitted', true)
            ->call('submit')->assertHasErrors(['form.scc_accredited_at', 'form.recruiter_id', 'form.jtk_reference_no'])
            ->set('form.scc_accredited_at', '2026-06-01')->set('form.recruiter_id', (string) $recruiter->id)
            ->set('form.jtk_reference_no', 'jtk/60k/2023/01234')->set('form.salary', '1800')->set('form.type', 'outsource')
            ->call('submit')->assertHasNoErrors()->assertRedirect($tab('skill'));
        $this->assertSame('3 sections updated: Trade and skill, CIDB Green Card, Current employment.', session('toast'));

        $worker->refresh();
        $this->assertSame(['TL', 'SKK/TL/2026/00012', false, true, 'JTK/60K/2023/01234', '1800.00', 'outsource', $recruiter->id],
            [$worker->work_trade, $worker->scc_ref_no, $worker->biometric_registered, $worker->jtk_submitted, $worker->jtk_reference_no, $worker->salary, $worker->type, $worker->recruiter_id]);
        $page = Livewire::actingAs($staff)->test(WorkerDetails::class, ['worker' => $worker]);
        $page->set('tab', 'employment')->assertSee('PT Bina Insan Mandiri');
        $page->set('tab', 'skill')->assertSee('TL – Tiler', false)->assertSee('Accredited');

        // Only the sections changed are checked: a gap in another one (as in legacy records) does not block the save.
        $worker->update(['date_of_birth' => null]);
        $edit('bank')->set('form.bank_name', 'Maybank')->call('submit')->assertHasNoErrors()->assertRedirect($tab('biodata'));
        $this->assertSame('Maybank', $worker->fresh()->bank_name);
        $edit()->call('submit')->assertHasNoErrors()->assertRedirect(route('labour.workers.show', $worker));
        $this->assertSame('Nothing changed.', session('toast'));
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

        $this->actingAs($staff)->get(route('labour.workers.photo', $worker))->assertOk();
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
