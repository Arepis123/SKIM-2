<?php

namespace Tests\Feature;

use App\Livewire\Labour\WorkerDetails;
use App\Livewire\Notifications\Index as Notifications;
use App\Livewire\Vdr\Batches\AddWorkers;
use App\Livewire\Vdr\Batches\Create as BatchCreate;
use App\Livewire\Vdr\Batches\FullPage as BatchFullPage;
use App\Livewire\Vdr\Batches\RecordStage;
use App\Livewire\Vdr\Batches\Show as BatchShow;
use App\Livewire\Vdr\Dashboard as VdrDashboard;
use App\Livewire\Vdr\Quotas\Form as QuotaForm;
use App\Livewire\Vdr\Quotas\Index as QuotaIndex;
use App\Livewire\Vdr\Workorders\Create as WorkorderCreate;
use App\Livewire\Vdr\Workorders\Index;
use App\Livewire\Vdr\Workorders\Show as WorkorderShow;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\Recruiter;
use App\Models\Tag;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrBiodata;
use App\Models\VdrDocument;
use App\Models\VdrLog;
use App\Models\VdrQuota;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use App\Models\WorkerContract;
use App\Notifications\ApprovalRequested;
use App\Support\MenuAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class VdrTest extends TestCase
{
    use RefreshDatabase;

    private function contractor(string $name, array $attributes = []): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create(array_merge([
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => $name, 'ssm_no' => "S{$n}",
            'cidb_grade' => 'G4', 'cidb_expires_at' => today()->addYear(), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'Encik Izzat', 'phone' => '0123456789', 'email' => 'office@example.com', 'workers' => 0, 'status' => 'active',
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01',
        ], $attributes));
    }

    private function staff(): User
    {
        return User::factory()->create(['name' => 'Nurul Nadia', 'role' => User::ROLE_STAFF]);
    }

    /** A staff member holding a position in the VDR approval chain (User::POSITIONS). */
    private function holding(string $position, string $name): User
    {
        return User::factory()->create(['name' => $name, 'role' => User::ROLE_STAFF, 'position' => $position]);
    }

    /** A workorder submitted $daysAgo days ago with a quota of $approved workers, valid until $expiresAt (default: in 6 months). */
    private function workorder(Contractor $contractor, int $approved = 5, ?string $expiresAt = null, int $daysAgo = 30, string $workerType = 'normal'): VdrWorkorder
    {
        $workorder = VdrWorkorder::create([
            'contractor_id' => $contractor->id, 'worker_type' => $workerType, 'workorder_no' => VdrWorkorder::nextWorkorderNo(today()->subDays($daysAgo)),
            'submitted_at' => today()->subDays($daysAgo),
        ]);
        $workorder->quota()->create([
            'approval_no' => 'KDN.IM.S.600-2/2/3 Jld.2(15)', 'approved_count' => $approved,
            'approved_at' => today()->subMonths(2), 'expires_at' => $expiresAt ?? today()->addMonths(6)->toDateString(),
        ]);

        return $workorder;
    }

    private function biodata(string $name, string $type = 'clab', ?Contractor $contractor = null, string $country = 'Indonesia', string $recruiter = 'PT Cahaya Karya Nusantara'): VdrBiodata
    {
        static $n = 0;
        $n++;

        return VdrBiodata::create([
            'reference_no' => sprintf('BIO-26-%05d', $n), 'type' => $type, 'contractor_id' => $contractor?->id, 'name' => $name,
            'passport_no' => sprintf('C%07d', $n), 'nationality' => $country, 'recruiter_id' => Recruiter::named($recruiter, $country)->id, 'received_at' => today()->subWeek(),
        ]);
    }

    /** A valid CLAB quota for any contractor and country, unless $attributes say otherwise. */
    private function clabQuota(int $approved, array $attributes = []): VdrQuota
    {
        static $n = 0;
        $n++;

        return VdrQuota::create(array_merge([
            'kind' => 'clab', 'type' => 'clab', 'approval_no' => "KDN/2100{$n}/QB26{$n}0000", 'approved_count' => $approved,
            'approved_at' => today()->subMonth(), 'expires_at' => today()->addMonths(11),
        ], $attributes));
    }

    /** A batch of $workers (biodata) under $workorder. */
    private function batch(VdrWorkorder $workorder, array $workers, string $status = 'draft', array $attributes = []): VdrBatch
    {
        $batch = $workorder->batches()->create(array_merge([
            'batch_no' => VdrBatch::nextBatchNo(), 'status' => $status, 'country' => 'Indonesia', 'branch' => 'KL', 'submitted_at' => today()->subDays(10),
            'attending_officer' => 'Nurul Nadia', 'sender_name' => 'Encik Izzat', 'sender_phone' => '0123456789',
        ], $attributes));
        $batch->addWorkers($workers);

        return $batch;
    }

    public function test_vdr_lists_workorders_with_how_much_of_each_quota_is_used_for_staff_only(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 5);
        $this->batch($workorder, [$this->biodata('Agus Alwi'), $this->biodata('Muhammad Zaeni')], 'submitted');

        $this->actingAs($this->staff())->get(route('vdr.workorders.index'))->assertOk()
            ->assertSeeInOrder(['VDR', 'All VDRs', 'All VDRs', 'New workorder'])
            ->assertSeeInOrder([$workorder->workorder_no, 'Mmiit Resources', '2 / 5', '3', 'Submitted to FWCMS']);
        $this->get(route('home', ['group' => 'vdr']))->assertOk()
            ->assertSeeInOrder(['Dashboard', 'All VDRs', 'Quota'])
            ->assertSee('href="'.route('vdr.workorders.index').'"', false);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT]));
        $this->get(route('vdr.workorders.index'))->assertForbidden();
        $this->get(route('vdr.workorders.show', $workorder))->assertForbidden();
    }

    public function test_a_batch_opens_on_its_own_in_a_new_tab_without_the_sidebar_for_staff_only(): void
    {
        $batch = $this->batch($this->workorder($this->contractor('Mmiit Resources')), [$this->biodata('Agus Alwi')]);
        $url = route('vdr.batches.full-page', $batch);

        $workorderPage = $this->actingAs($this->staff())->get(route('vdr.workorders.show', $batch->workorder))->assertOk();
        $this->assertMatchesRegularExpression('/<a href="'.preg_quote($url, '/').'"[^>]*target="_blank"/', $workorderPage->getContent());
        $this->get(route('vdr.batches.show', $batch))->assertOk()->assertSee('All VDRs');

        // The same page and actions, with no sidebar or breadcrumbs, and a Close button
        $addUrl = route('vdr.batches.add-workers', ['batch' => $batch, 'full-page' => 1]);
        $this->get($url)->assertOk()->assertSee(['Batch '.$batch->batch_no, 'Agus Alwi', 'Close', $addUrl])->assertDontSee('All VDRs');
        Livewire::test(BatchFullPage::class, ['batch' => $batch])->assertHasNoErrors();

        // Its forms open as pages without the sidebar too, and go back to it
        $this->get($addUrl)->assertOk()->assertSee(['Add workers', 'Batch '.$batch->batch_no])->assertDontSee('All VDRs');
        Livewire::withQueryParams(['full-page' => 1])->test(AddWorkers::class, ['batch' => $batch])
            ->set('biodataIds', [(string) $this->biodata('Budi Santoso')->id])->call('submit')
            ->assertHasNoErrors()->assertRedirect($url);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT]))->get($url)->assertForbidden();
    }

    public function test_every_worker_applied_for_uses_a_place_for_good_including_no_shows_and_replacements(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 5);
        $first = $this->batch($workorder, [$this->biodata('Agus Alwi'), $this->biodata('Muhammad Zaeni')], 'arrived');
        $first->workers()->first()->update(['is_ptm' => true]);
        $replacement = $this->batch($workorder, [$this->biodata('Budi Santoso'), $this->biodata('Dedi Riyadi'), $this->biodata('Joko Susilo')], 'submitted', [
            'is_replacement' => true, 'replacement_at' => today(), 'replacement_reason' => 'Replacing 1 worker who did not turn up.',
        ]);

        $this->actingAs($this->staff());

        // The workorder: 5 approved, all used, nothing more can be registered
        $this->get(route('vdr.workorders.show', $workorder))->assertOk()
            ->assertSeeInOrder(['Workers approved', '5', 'Applied for', '5', 'In 2 batches · 1 did not turn up', 'Places left', '0'])
            ->assertSee('The quota is used up: all 5 approved workers have been applied for.')
            ->assertDontSee('href="'.route('vdr.batches.create', $workorder).'"', false)
            ->assertSeeInOrder([(string) $first->batch_no, '1 PTM', '3', (string) $replacement->batch_no, 'Replacement', '0']);

        // Each batch shows the quota as it stood at that batch
        $this->get(route('vdr.batches.show', $first))->assertOk()
            ->assertSeeInOrder(['Quota approved', '5', 'Used before this batch', '0', 'In this batch', '2', 'Left after this batch', '3']);
        $this->get(route('vdr.batches.show', $replacement))->assertOk()
            ->assertSeeInOrder(['Quota approved', '5', 'Used before this batch', '2', 'In this batch', '3', 'Left after this batch', '0']);

        $this->get(route('vdr.batches.create', $workorder))->assertSee('The quota is used up');
    }

    public function test_staff_register_a_draft_batch_from_the_biodata_with_the_next_batch_number(): void
    {
        $contractor = $this->contractor('Mmiit Resources');
        $workorder = $this->workorder($contractor);
        $this->batch($this->workorder($this->contractor('Tiang Utama Bhd.')), [$this->biodata('Hari Thapa', country: 'Nepal')], 'completed', ['batch_no' => 600]);
        $own = $this->biodata('Agus Alwi', 'own', $contractor);
        $clab = $this->biodata('Muhammad Zaeni');

        Livewire::actingAs($this->staff())->test(BatchCreate::class, ['workorder' => $workorder])
            ->assertSet('senderName', 'Encik Izzat')
            ->set('country', 'Indonesia')
            ->set('receiptNo', 'OR109143-KL')
            ->set('biodataIds', [(string) $own->id, (string) $clab->id])
            ->call('submit')
            ->assertHasNoErrors()
            ->assertRedirect(route('vdr.batches.show', VdrBatch::where('batch_no', 601)->first()));

        $batch = VdrBatch::where('batch_no', 601)->sole();
        $this->assertSame('draft', $batch->status);
        $this->assertSame($workorder->id, $batch->vdr_workorder_id);
        // Whoever registers it attends to it; it has no person in charge until someone processes it
        $this->assertSame(['Nurul Nadia', null], [$batch->attending_officer, $batch->person_in_charge]);
        $this->assertSame([['Agus Alwi', 'own', $own->passport_no], ['Muhammad Zaeni', 'clab', $clab->passport_no]],
            $batch->workers->map(fn ($w) => [$w->name, $w->biodata_type, $w->passport_no])->all());
        $this->assertSame(3, $workorder->quotaLeft());
    }

    public function test_the_batch_sender_phone_is_kept_in_international_form_and_an_incomplete_number_is_refused(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'));

        // The contractor's phone is on record the Malaysian way (0123456789)
        $page = Livewire::actingAs($this->staff())->test(BatchCreate::class, ['workorder' => $workorder])
            ->assertSet('senderPhone', '+60123456789')
            ->set('country', 'Indonesia')
            ->set('biodataIds', [(string) $this->biodata('Agus Alwi')->id])
            ->set('senderPhone', '12345')
            ->call('submit')
            ->assertHasErrors(['senderPhone' => 'regex'])
            ->assertSee('Enter one full phone number, e.g. 012-345 6789.');
        $this->assertSame(0, VdrBatch::count());

        $page->set('senderPhone', '019-876 5432')->call('submit')->assertHasNoErrors();
        $this->assertSame('+60198765432', VdrBatch::sole()->sender_phone);
    }

    public function test_a_batch_cannot_take_more_workers_than_the_quota_has_places_left(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 3);
        $this->batch($workorder, [$this->biodata('Agus Alwi')], 'submitted');
        $picked = collect(['Budi Santoso', 'Dedi Riyadi', 'Joko Susilo'])->map(fn ($name) => (string) $this->biodata($name)->id)->all();

        Livewire::actingAs($this->staff())->test(BatchCreate::class, ['workorder' => $workorder])
            ->set('country', 'Indonesia')
            ->set('biodataIds', $picked)
            ->call('submit')
            ->assertHasErrors(['biodataIds'])
            ->assertSee('Only 2 places left in the quota, and 3 workers selected.');

        $this->assertSame(1, VdrBatch::count());
    }

    public function test_no_batch_can_be_registered_once_the_quota_has_expired(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), expiresAt: today()->subDay()->toDateString());
        $candidate = $this->biodata('Agus Alwi');

        Livewire::actingAs($this->staff())->test(BatchCreate::class, ['workorder' => $workorder])
            ->set('country', 'Indonesia')
            ->set('biodataIds', [(string) $candidate->id])
            ->call('submit')
            ->assertHasErrors(['biodataIds'])
            ->assertSee('The quota approval expired on '.today()->subDay()->format('d M Y').'.');

        $this->assertSame(0, VdrBatch::count());
    }

    public function test_only_the_contractors_own_and_clabs_candidates_from_the_country_not_yet_applied_for_can_be_picked(): void
    {
        $contractor = $this->contractor('Mmiit Resources');
        $other = $this->contractor('Tiang Utama Bhd.');
        $workorder = $this->workorder($contractor);
        $own = $this->biodata('Agus Alwi', 'own', $contractor);
        $clab = $this->biodata('Budi Santoso', recruiter: 'PT Mitra Tenaga Sejahtera');
        $othersOwn = $this->biodata('Dedi Riyadi', 'own', $other);
        $nepali = $this->biodata('Hari Thapa', country: 'Nepal');
        $taken = $this->biodata('Joko Susilo');
        $this->batch($this->workorder($other), [$taken]);

        $page = Livewire::actingAs($this->staff())->test(BatchCreate::class, ['workorder' => $workorder])
            ->set('country', 'Indonesia')
            ->assertSee(['Agus Alwi', 'Budi Santoso'])
            ->assertDontSee(['Dedi Riyadi', 'Hari Thapa', 'Joko Susilo']);

        // Candidates can be found by their recruiter's name
        $page->set('biodataSearch', 'Mitra Tenaga')->assertSee(['Budi Santoso', 'PT Mitra Tenaga Sejahtera'])->assertDontSee('Agus Alwi')
            ->set('biodataSearch', '');

        foreach ([$othersOwn, $nepali, $taken] as $candidate) {
            $page->set('biodataIds', [(string) $candidate->id])->call('submit')->assertHasErrors(['biodataIds.0' => 'in']);
        }
        $this->assertSame(1, VdrBatch::count());

        // Another country: the choice starts again
        $page->set('biodataIds', [(string) $own->id, (string) $clab->id])->set('country', 'Nepal')
            ->assertSet('biodataIds', [])->assertSee('Hari Thapa')->assertDontSee('Agus Alwi');
    }

    public function test_a_country_with_many_candidates_lists_fifty_at_a_time(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'));
        foreach (range(1, 51) as $i) {
            $this->biodata(sprintf('Candidate %02d', $i));
        }

        $page = Livewire::actingAs($this->staff())->test(BatchCreate::class, ['workorder' => $workorder])
            ->set('country', 'Indonesia')
            ->assertSee(['Candidate 01', 'Candidate 50', 'Showing 50 of 51 candidates.'])->assertDontSee('Candidate 51')
            ->call('showMoreCandidates')
            ->assertSee('Candidate 51')->assertDontSee('Showing 50 of 51');

        // A new search starts from the top again
        $page->set('biodataSearch', 'Candidate')->assertSet('candidatesShown', 50)->assertDontSee('Candidate 51');
    }

    public function test_a_replacement_batch_needs_its_date_and_reason(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'));
        $candidate = $this->biodata('Agus Alwi');

        Livewire::actingAs($this->staff())->test(BatchCreate::class, ['workorder' => $workorder])
            ->set('country', 'Indonesia')
            ->set('biodataIds', [(string) $candidate->id])
            ->set('isReplacement', true)
            ->assertSet('replacementAt', today()->toDateString())
            ->set('replacementAt', '')
            ->call('submit')
            ->assertHasErrors(['replacementAt' => 'required', 'replacementReason' => 'required'])
            ->set('replacementAt', today()->toDateString())
            ->set('replacementReason', 'Replacing 1 worker who did not turn up in batch 569.')
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertTrue(VdrBatch::sole()->is_replacement);
    }

    public function test_workers_can_be_added_to_and_taken_out_of_a_draft_only(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 3);
        $draft = $this->batch($workorder, [$agus = $this->biodata('Agus Alwi'), $this->biodata('Budi Santoso')]);
        $more = [(string) $this->biodata('Dedi Riyadi')->id, (string) $this->biodata('Joko Susilo')->id];
        $staff = $this->staff();

        // Adding: within the one place left
        $this->actingAs($staff)->get(route('vdr.batches.show', $draft))->assertSee(route('vdr.batches.add-workers', $draft));
        Livewire::actingAs($staff)->test(AddWorkers::class, ['batch' => $draft])
            ->set('biodataIds', $more)->call('submit')->assertHasErrors(['biodataIds'])
            ->set('biodataIds', [$more[0]])->call('submit')->assertHasNoErrors()
            ->assertRedirect(route('vdr.batches.show', $draft));
        $this->assertSame(0, $workorder->quotaLeft());
        $this->assertSame('Added 1 worker: Dedi Riyadi.', $draft->logs()->latest('id')->value('remarks'));

        // Taking out: the place goes back, and the biodata can be picked again
        $page = Livewire::actingAs($staff)->test(BatchShow::class, ['batch' => $draft]);
        $page->call('confirmRemove', $draft->workers()->where('vdr_biodata_id', $agus->id)->value('id'))->call('removeWorker');
        $this->assertSame(1, $workorder->quotaLeft());
        $this->assertSame(['Budi Santoso', 'Dedi Riyadi'], $draft->workers()->pluck('name')->all());
        $this->assertTrue(VdrBiodata::availableFor($workorder, 'Indonesia')->whereKey($agus->id)->exists());

        // Once the batch has left draft, its workers stay
        $draft->update(['status' => 'in_approval']);
        Livewire::actingAs($staff)->test(BatchShow::class, ['batch' => $draft])
            ->assertDontSee('Add workers')
            ->call('confirmRemove', $draft->workers()->value('id'))->assertStatus(400);
        Livewire::actingAs($staff)->test(AddWorkers::class, ['batch' => $draft])->assertRedirect(route('vdr.batches.show', $draft));
        $this->assertSame(2, $draft->workers()->count());
    }

    public function test_new_workorder_records_the_quota_approval_under_the_next_running_number(): void
    {
        $contractor = $this->contractor('Mmiit Resources');
        $this->workorder($this->contractor('Tiang Utama Bhd.'));

        $page = Livewire::actingAs($this->staff())->test(WorkorderCreate::class)
            ->set('contractorId', (string) $contractor->id)
            ->set('approvalNo', 'KDN.IM.S.600-2/2/3 Jld.2(15)')
            ->set('approvedCount', '5')
            ->set('approvedAt', today()->subYear()->subDay()->toDateString())
            ->assertSet('expiresAt', today()->subDay()->toDateString())
            ->call('submit')
            ->assertHasErrors(['expiresAt' => 'after_or_equal']);

        $page->set('workerType', 'normal')->set('approvedAt', today()->subMonth()->toDateString())->call('submit')->assertHasNoErrors();

        $workorder = VdrWorkorder::where('contractor_id', $contractor->id)->sole();
        $this->assertSame('100102/'.today()->format('m/y'), $workorder->workorder_no);
        $this->assertSame([5, today()->subMonth()->addYear()->toDateString()], [$workorder->quota->approved_count, $workorder->quota->expires_at->toDateString()]);
        // Its Act 446 approval starts out the same, for staff to correct on the Quota page
        $this->assertSame([5, 'KDN.IM.S.600-2/2/3 Jld.2(15)'], [$workorder->act446Quota->approved_count, $workorder->act446Quota->approval_no]);
        $page->assertRedirect(route('vdr.workorders.show', $workorder));
    }

    public function test_a_workorder_is_for_normal_or_outsource_workers_never_both(): void
    {
        $contractor = $this->contractor('Mmiit Resources');
        $normal = $this->workorder($contractor);
        $this->workorder($this->contractor('Tiang Utama Bhd.'), workerType: 'outsource');

        // The type must be chosen; the open workorder of the same type is pointed out, not one of the other type
        $page = Livewire::actingAs($this->staff())->test(WorkorderCreate::class)
            ->set('contractorId', (string) $contractor->id)
            ->set('approvalNo', 'KDN.IM.S.600-2/2/9 Jld.4(2)')->set('approvedCount', '10')->set('approvedAt', today()->subMonth()->toDateString())
            ->call('submit')->assertHasErrors(['workerType' => 'required'])
            ->set('workerType', 'both')->call('submit')->assertHasErrors(['workerType' => 'in'])
            ->set('workerType', 'normal')->assertSee("already has normal workorder {$normal->workorder_no}")
            ->set('workerType', 'outsource')->assertDontSee("workorder {$normal->workorder_no}")
            ->call('submit')->assertHasNoErrors();
        $outsource = VdrWorkorder::where('contractor_id', $contractor->id)->where('worker_type', 'outsource')->sole();
        $this->assertSame('Workorder created for outsource workers, with a quota of 10 workers.', $outsource->logs()->sole()->remarks);

        // The list's tabs keep them apart, and each row is labelled
        $list = Livewire::test(Index::class)->assertSee([$normal->workorder_no, $outsource->workorder_no, 'Tiang Utama Bhd.']);
        $this->assertEquals(['all' => 3, 'normal' => 1, 'outsource' => 2], $list->instance()->typeCounts);
        $list->set('workerType', 'normal')->assertSee($normal->workorder_no)->assertDontSee([$outsource->workorder_no, 'Tiang Utama Bhd.']);
        $list->set('workerType', 'outsource')->assertSee([$outsource->workorder_no, 'Tiang Utama Bhd.'])->assertDontSee($normal->workorder_no);
        $list->set('workerType', 'other')->assertSet('workerType', 'all');

        // Every batch under it is labelled with its type
        $batch = $this->batch($outsource, [$this->biodata('Agus Alwi')]);
        Livewire::test(WorkorderShow::class, ['workorder' => $outsource])->assertSee('Outsource workers');
        Livewire::test(BatchShow::class, ['batch' => $batch])->assertSee('Outsource workers');
    }

    public function test_outsource_workers_go_to_the_contractor_on_clabs_contract_and_are_due_back_when_it_ends(): void
    {
        $staff = $this->staff();
        $contractor = $this->contractor('Mmiit Resources');
        $batch = $this->batch($this->workorder($contractor, workerType: 'outsource'), [$this->biodata('Agus Alwi'), $this->biodata('Budi Santoso'), $this->biodata('Dedi Riyadi')], 'arrived', [
            'arrived_at' => today()->subDays(3),
        ]);
        $batch->workers()->where('name', 'Dedi Riyadi')->update(['is_ptm' => true]);

        // The contract comes before the handover
        Livewire::actingAs($staff)->test(BatchShow::class, ['batch' => $batch])->set('actionDate', today()->toDateString())->call('handOver')->assertStatus(400);
        $page = Livewire::test(BatchShow::class, ['batch' => $batch])
            ->assertSee('Next: Generate contract')
            ->call('startProgress')->assertSet('contractMonths', '12')
            ->set('actionDate', today()->subDays(4)->toDateString())->call('generateContract')->assertHasErrors(['actionDate' => 'after_or_equal'])
            ->set('actionDate', today()->addDays(91)->toDateString())->call('generateContract')->assertHasErrors(['actionDate' => 'before_or_equal'])
            ->set('actionDate', today()->addDays(2)->toDateString())->set('contractMonths', '13')->call('generateContract')->assertHasErrors(['contractMonths' => 'max'])
            ->set('contractMonths', '12')->call('generateContract')->assertHasNoErrors();
        $batch->refresh();
        $this->assertSame([today()->addDays(2)->toDateString(), today()->addDays(2)->addYear()->subDay()->toDateString()],
            [$batch->contract_starts_at->toDateString(), $batch->contract_ends_at->toDateString()]);
        $this->get(route('vdr.batches.letter', [$batch, 'contract']))->assertOk()
            ->assertSee(['Contract for the placement of outsourced workers', 'Mmiit Resources', 'Agus Alwi', 'Budi Santoso', 'The dates are planned'])->assertDontSee('Dedi Riyadi');

        // The handover date starts the year; the workers join Labour as outsource workers on the contract
        $page->assertSee('Next: Hand over')->call('startProgress')->call('handOver')->assertHasNoErrors();
        $end = today()->addYear()->subDay();
        $batch->refresh();
        $this->assertSame([today()->toDateString(), $end->toDateString()], [$batch->contract_starts_at->toDateString(), $batch->contract_ends_at->toDateString()]);
        $labour = Worker::where('contractor_id', $contractor->id)->orderBy('name')->get();
        $this->assertSame([['outsource', $end->toDateString()], ['outsource', $end->toDateString()]], $labour->map(fn ($worker) => [$worker->type, $worker->contract_expires_at->toDateString()])->all());
        $this->assertStringContainsString("On contract for 1 year, due back with CLAB by {$end->format('d M Y')}.", $batch->logs()->latest('id')->first()->remarks);
        // Each worker has their own contract row, as e-Salary reads it
        $this->assertSame(
            $labour->map(fn ($worker) => [$worker->id, $contractor->id, 12, today()->toDateString(), $end->toDateString()])->all(),
            WorkerContract::where('vdr_batch_id', $batch->id)->orderBy('worker_id')->get()
                ->map(fn ($contract) => [$contract->worker_id, $contract->contractor_id, $contract->period_months, $contract->starts_at->toDateString(), $contract->ends_at->toDateString()])->all());

        // Within 60 days of the end: due back to CLAB, on the batch, All VDRs, Home and the worker's page
        $this->travel(11)->months();
        $this->assertSame([$batch->id], VdrBatch::dueBackToClab()->pluck('id')->all());
        Livewire::test(BatchShow::class, ['batch' => $batch])->assertSee('Workers due back to CLAB by '.$end->format('d M Y'));
        Livewire::test(Index::class)->assertSee('1 outsource batch due back to CLAB');
        Livewire::withQueryParams(['due_back' => 1])->test(Index::class)->assertSee(['Due back to CLAB', 'Mmiit Resources']);
        $this->assertContains('1 VDR batch due back to CLAB', array_column(MenuAlerts::summary($staff), 'label'));
        Livewire::test(WorkerDetails::class, ['worker' => $labour[0]])->set('tab', 'employment')
            ->assertSee(['Due back to CLAB', $end->format('d M Y'), 'Outsource contracts', 'VDR batch '.$batch->batch_no, 'Current']);

        // Once none of its workers is still with the contractor, nothing is due back
        Worker::whereKey($labour->modelKeys())->update(['status' => 'inactive']);
        $this->assertSame(0, VdrBatch::dueBackToClab()->count());
    }

    public function test_the_list_filters_workorders_by_where_their_quota_stands_and_batch_stage(): void
    {
        $open = $this->workorder($this->contractor('Alam Bina Sdn. Bhd.'), approved: 5);
        $this->batch($open, [$this->biodata('Agus Alwi')], 'draft');
        $expiring = $this->workorder($this->contractor('Bayu Timur Bhd.'), expiresAt: today()->addDays(20)->toDateString());
        $usedUp = $this->workorder($this->contractor('Cahaya Kota Bhd.'), approved: 1);
        $this->batch($usedUp, [$this->biodata('Budi Santoso')], 'completed');
        $expired = $this->workorder($this->contractor('Dinamik Works Bhd.'), expiresAt: today()->subDays(3)->toDateString());

        $page = Livewire::actingAs($this->staff())->test(Index::class);
        $names = ['Alam Bina Sdn. Bhd.', 'Bayu Timur Bhd.', 'Cahaya Kota Bhd.', 'Dinamik Works Bhd.'];
        $expect = fn (array $shown) => $page->assertSee($shown)->assertDontSee(array_values(array_diff($names, $shown)));

        $page->set('quota', 'open');
        $expect(['Alam Bina Sdn. Bhd.', 'Bayu Timur Bhd.']);
        $page->set('quota', 'expiring');
        $expect(['Bayu Timur Bhd.']);
        $page->set('quota', 'used_up');
        $expect(['Cahaya Kota Bhd.']);
        $page->set('quota', 'expired');
        $expect(['Dinamik Works Bhd.']);
        $page->set('quota', '')->set('stage', 'draft');
        $expect(['Alam Bina Sdn. Bhd.']);
        $page->set('stage', '')->set('search', $usedUp->workorder_no);
        $expect(['Cahaya Kota Bhd.']);

        // The quota is in the Filters popover, counted on its button and shown under the bar, as the dashboard opens it
        $fromDashboard = Livewire::actingAs($this->staff())->withQueryParams(['quota' => 'expiring'])->test(Index::class)
            ->assertSee('Quota: Expiring within')->assertSee('Bayu Timur Bhd.')->assertDontSee('Alam Bina Sdn. Bhd.');
        $this->assertSame(1, $fromDashboard->instance()->advancedFilterCount());
        $fromDashboard->set('quota', '')->assertDontSee('Quota: Expiring within')->assertSee('Alam Bina Sdn. Bhd.');
    }

    public function test_a_draft_with_workers_and_a_valid_quota_is_sent_to_operation_for_the_first_step(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'));
        $sender = $this->holding('operation', 'Aida Kamaruddin');
        $operation = $this->holding('operation', 'Hasnah Ali');
        $assistant = $this->holding('operation_assistant', 'Faizal Rahim');

        $empty = $this->batch($workorder, []);
        Livewire::actingAs($sender)->test(BatchShow::class, ['batch' => $empty])->call('startSend')->assertStatus(400);
        $expired = $this->batch($this->workorder($this->contractor('Tiang Utama Bhd.'), expiresAt: today()->subDay()->toDateString()), [$this->biodata('Agus Alwi')]);
        Livewire::actingAs($sender)->test(BatchShow::class, ['batch' => $expired])->call('sendForApproval')->assertStatus(400);

        $batch = $this->batch($workorder, [$this->biodata('Budi Santoso')]);
        Livewire::actingAs($sender)->test(BatchShow::class, ['batch' => $batch])->call('startSend')->call('sendForApproval');

        $batch->refresh();
        $this->assertSame(['in_approval', 'received', 1], [$batch->status, $batch->approval_step, $batch->approval_round]);
        $this->assertSame("Batch {$batch->batch_no} is waiting for you: Received by Operation", $operation->notifications()->sole()->data['title']);
        $this->assertSame(0, $sender->notifications()->count() + $assistant->notifications()->count());
        $this->assertSame(['Sent for approval.', 'Aida Kamaruddin'], [$batch->logs()->value('remarks'), $batch->logs()->value('attend_by')]);
    }

    public function test_each_step_is_done_in_order_by_its_position_and_the_ceo_approves_through_management(): void
    {
        $batch = $this->batch($this->workorder($this->contractor('Mmiit Resources')), [$this->biodata('Budi Santoso')], 'in_approval', ['approval_step' => 'received', 'approval_round' => 1]);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $assistant = $this->holding('operation_assistant', 'Faizal Rahim');
        $this->holding('hou_operation', 'Lim Siew Peng');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $admin = User::factory()->create(['name' => 'Redzuan', 'role' => User::ROLE_SUPER_ADMIN]);
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $page = fn (User $user) => Livewire::actingAs($user)->test(BatchShow::class, ['batch' => $batch]);

        // Not their step yet
        $page($assistant)->call('startStep')->assertForbidden();
        $page($assistant)->call('completeStep')->assertForbidden();

        $page($operation)->call('startStep')->set('stepComment', 'Documents complete.')->call('completeStep')->assertHasNoErrors();
        $this->assertSame(['processed', null], [$batch->fresh()->approval_step, $batch->fresh()->person_in_charge]);
        $this->assertSame(1, $assistant->unreadNotifications()->count());

        // Whoever marks it processed is its person in charge
        $page($assistant)->call('completeStep');
        $this->assertSame(['hou_verified', 'Faizal Rahim'], [$batch->fresh()->approval_step, $batch->fresh()->person_in_charge]);
        $this->assertSame(0, $assistant->unreadNotifications()->count());
        $page($admin)->call('completeStep'); // Super Admin can do any staff step
        $page($finance)->call('completeStep');

        // The CEO's step is Management's, in Notifications: not on the batch page
        $this->assertSame('ceo_approved', $batch->fresh()->approval_step);
        $page($finance)->call('completeStep')->assertForbidden();
        $page($admin)->call('completeStep')->assertForbidden();
        $request = $batch->fresh()->approvalRequest;
        $this->assertSame(['pending', $finance->id], [$request->status, $request->requested_by]);
        $this->assertSame(1, $ceo->notifications()->where('type', ApprovalRequested::class)->count());

        Livewire::actingAs($ceo)->test(Notifications::class)
            ->call('showRequest', $request->id)->assertSee('Mmiit Resources')->assertSee('Verified by Finance')
            ->call('approve')->assertHasNoErrors();

        $batch->refresh();
        $this->assertSame(['approved', null], [$batch->status, $batch->approval_step]);
        $this->assertSame(
            ['received' => 'Aida Kamaruddin', 'processed' => 'Faizal Rahim', 'hou_verified' => 'Redzuan', 'finance_verified' => 'Chong Mei Ling', 'ceo_approved' => 'Datuk Hamid'],
            $batch->roundSteps()->map->by_name->all(),
        );
        $this->assertSame('Documents complete.', $batch->roundSteps()['received']->comment);
        $this->assertSame("Batch {$batch->batch_no} approved by the CEO", $operation->unreadNotifications()->sole()->data['title']);
    }

    public function test_a_step_returns_the_batch_to_operation_with_a_reason_and_sending_it_again_starts_from_the_first_step(): void
    {
        $batch = $this->batch($this->workorder($this->contractor('Mmiit Resources')), [$this->biodata('Budi Santoso')], 'in_approval', ['approval_step' => 'hou_verified', 'approval_round' => 1]);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $hou = $this->holding('hou_operation', 'Lim Siew Peng');

        Livewire::actingAs($hou)->test(BatchShow::class, ['batch' => $batch])
            ->call('startReturn')->call('returnToOperation')->assertHasErrors('returnReason')
            ->set('returnReason', "The sender's IC copy is missing.")->call('returnToOperation')->assertHasNoErrors();

        $batch->refresh();
        $this->assertSame(['draft', null], [$batch->status, $batch->approval_step]);
        $this->assertTrue($batch->canChangeWorkers());
        $this->assertSame("Returned by Lim Siew Peng at “Verified by HOU Operation”: The sender's IC copy is missing.", $operation->notifications()->sole()->data['text']);

        Livewire::actingAs($operation)->test(BatchShow::class, ['batch' => $batch])
            ->assertSee("The sender's IC copy is missing.")
            ->call('sendForApproval');

        $batch->refresh();
        $this->assertSame(['in_approval', 'received', 2], [$batch->status, $batch->approval_step, $batch->approval_round]);
        $this->assertTrue($batch->roundSteps()->isEmpty());
    }

    public function test_the_ceo_step_cannot_be_approved_on_an_expired_quota_and_a_rejection_returns_the_batch_to_operation(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'));
        $batch = $this->batch($workorder, [$this->biodata('Budi Santoso')], 'in_approval', ['approval_step' => 'ceo_approved', 'approval_round' => 1]);
        $request = ApprovalRequest::submit($batch, $this->holding('finance', 'Chong Mei Ling'));
        $workorder->quota->update(['expires_at' => today()->subDay()]);

        $page = Livewire::actingAs(User::factory()->ceo()->create(['name' => 'Datuk Hamid']))->test(Notifications::class)
            ->call('showRequest', $request->id)->call('approve')->assertHasErrors('decisionNote');
        $this->assertSame('in_approval', $batch->fresh()->status);

        $page->set('decisionNote', 'The quota has expired. Apply for an extension first.')->call('reject')->assertHasNoErrors();

        $batch->refresh();
        $this->assertSame(['draft', null, 'rejected'], [$batch->status, $batch->approval_step, $request->fresh()->status]);
        $return = $batch->lastReturn();
        $this->assertSame(['ceo_approved', 'Datuk Hamid', 'The quota has expired. Apply for an extension first.'], [$return->step, $return->by_name, $return->comment]);
    }

    public function test_staff_add_notes_to_the_tracking_log_and_mark_them_done_with_the_action_taken(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'));
        $batch = $this->batch($workorder, [$this->biodata('Budi Santoso')], 'handed_over');
        $staff = $this->staff();

        // Not to follow up unless switched on: a plain remark, nothing to mark done
        $page = Livewire::actingAs($staff)->test(BatchShow::class, ['batch' => $batch])
            ->call('startLog')->call('addLog')->assertHasErrors('logRemarks')
            ->set('logRemarks', 'Called the contractor.')->call('addLog')->assertHasNoErrors();
        $remark = $batch->logs()->sole();
        $this->assertSame(['remark', false], [$remark->kind, $remark->isOpen()]);
        Livewire::actingAs($staff)->test(BatchShow::class, ['batch' => $batch])->call('startComplete', $remark->id)->assertStatus(400);

        $page->call('startLog')->assertSet('logFollowUp', false)
            ->set('logRemarks', '2 worker cards not handed over yet.')->set('logFollowUp', true)->call('addLog')->assertHasNoErrors();
        $note = $batch->logs()->where('remarks', '2 worker cards not handed over yet.')->sole();
        $this->assertTrue($note->isOpen());

        // The workorder keeps its own log: a batch's notes are not on it, nor can they be marked done from it
        Livewire::actingAs($staff)->test(WorkorderShow::class, ['workorder' => $workorder])
            ->assertDontSee('2 worker cards not handed over yet.')
            ->call('startComplete', $note->id)->assertNotFound();

        $page->call('startComplete', $note->id)->set('logAction', "Handed over to the contractor's PIC.")
            ->set('logCompletedAt', today()->subDay()->toDateString())->call('completeLog')->assertHasErrors(['logCompletedAt' => 'after_or_equal'])
            ->set('logCompletedAt', today()->addDay()->toDateString())->call('completeLog')->assertHasErrors(['logCompletedAt' => 'before_or_equal'])
            ->set('logCompletedAt', today()->toDateString())->call('completeLog')->assertHasNoErrors();

        $note->refresh();
        $this->assertSame(["Handed over to the contractor's PIC.", 'Nurul Nadia', today()->toDateString()], [$note->action, $note->action_by, $note->completed_at->toDateString()]);
        $page->call('startComplete', $note->id)->assertStatus(400);
    }

    public function test_staff_are_shown_the_batches_waiting_for_their_step(): void
    {
        $step = fn (string $contractor, string $name, string $step) => $this->batch($this->workorder($this->contractor($contractor)), [$this->biodata($name)], 'in_approval', ['approval_step' => $step, 'approval_round' => 1]);
        $step('Alam Bina Sdn. Bhd.', 'Agus Alwi', 'received');
        $step('Bayu Timur Bhd.', 'Budi Santoso', 'hou_verified');
        $step('Cahaya Kota Bhd.', 'Dedi Riyadi', 'ceo_approved');
        $operation = $this->holding('operation', 'Aida Kamaruddin');

        $this->assertSame('1 VDR batch waiting for you', MenuAlerts::summary($operation)[0]['label']);
        $list = Livewire::actingAs($operation)->test(Index::class)
            ->assertSee('1 batch waiting for you')
            ->call('showWaiting')
            ->assertSee('Alam Bina Sdn. Bhd.')->assertDontSee('Bayu Timur Bhd.')->assertDontSee('Cahaya Kota Bhd.');

        // Waiting for you and Due back to CLAB are in the Filters popover, counted on its button
        $this->assertSame(1, $list->instance()->advancedFilterCount());
        $this->assertSame(2, $list->set('dueBack', true)->instance()->advancedFilterCount());

        // Super Admin can do any staff step, but not the CEO's
        $this->assertSame(2, VdrBatch::waitingFor(User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]))->count());
    }

    public function test_a_workorder_has_the_places_both_its_quota_and_its_act_446_approval_allow(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 10);
        $workorder->act446Quota()->create(['approval_no' => 'JTKSM/446/26/01234', 'approved_count' => 6, 'approved_at' => today()->subMonth(), 'expires_at' => today()->addMonths(6)]);
        $this->batch($workorder, [$this->biodata('Agus Alwi'), $this->biodata('Budi Santoso'), $this->biodata('Dedi Riyadi'), $this->biodata('Joko Susilo')], 'submitted');
        $picked = collect(['Eko Wijaya', 'Fajar Hidayat', 'Hendra Saputra'])->map(fn ($name) => (string) $this->biodata($name)->id)->all();

        $this->actingAs($this->staff())->get(route('vdr.workorders.show', $workorder))->assertOk()
            ->assertSee("Act 446 allows 6 of the quota's 10", false)
            ->assertSeeInOrder(['Places left', '2']);

        Livewire::test(BatchCreate::class, ['workorder' => $workorder])
            ->set('country', 'Indonesia')
            ->set('biodataIds', $picked)
            ->call('submit')
            ->assertHasErrors(['biodataIds'])
            ->assertSee('Only 2 places left in the quota, and 3 workers selected.');
    }

    public function test_an_approved_batch_goes_to_fwcms_under_a_clab_quota_with_room_for_all_its_workers(): void
    {
        $contractor = $this->contractor('Mmiit Resources');
        $batch = $this->batch($this->workorder($contractor), [$this->biodata('Agus Alwi'), $this->biodata('Budi Santoso')], 'approved');
        $general = $this->clabQuota(5);
        $ownCase = $this->clabQuota(2, ['type' => 'case_to_case', 'contractor_id' => $contractor->id]);
        $this->clabQuota(50, ['country' => 'Nepal']);
        $otherCase = $this->clabQuota(50, ['type' => 'case_to_case', 'contractor_id' => $this->contractor('Tiang Utama Bhd.')->id]);
        $this->clabQuota(1);
        $this->clabQuota(50, ['approved_at' => today()->subYear()->subMonth(), 'expires_at' => today()->subMonth()]);
        [$first, $second] = $batch->workers->modelKeys();

        $staff = $this->staff();
        $this->actingAs($staff)->get(route('vdr.batches.show', $batch))->assertSee(route('vdr.batches.record', [$batch, 'fwcms']));
        $page = Livewire::actingAs($staff)->test(RecordStage::class, ['batch' => $batch, 'stage' => 'fwcms']);
        $this->assertEqualsCanonicalizing([$general->id, $ownCase->id], $page->instance()->clabQuotas->modelKeys());

        $page->set('clabQuotaId', (string) $otherCase->id)
            ->set('entries', [$first => 'BPA/FWCMS/RDAW0000000001', $second => 'bpa/fwcms/rdaw0000000001'])
            ->call('submit')
            ->assertHasErrors(['clabQuotaId' => 'in', 'entries.'.$first => 'distinct']);
        $page->set('clabQuotaId', (string) $general->id)->set('entries', [$first => 'BPA/FWCMS/RDAW0000000001'])
            ->call('submit')
            ->assertHasErrors(['entries' => 'required_array_keys']);

        $page->set('entries', [$first => 'BPA/FWCMS/RDAW0000000001', $second => 'BPA/FWCMS/RDAW0000000002'])
            ->call('submit')
            ->assertHasNoErrors()
            ->assertRedirect(route('vdr.batches.show', $batch));

        $batch->refresh();
        $this->assertSame(['submitted', $general->id, today()->toDateString()], [$batch->status, $batch->clab_quota_id, $batch->fwcms_submitted_at->toDateString()]);
        $this->assertSame(['BPA/FWCMS/RDAW0000000001', $general->approval_no], [$batch->workers[0]->fwcms_ref, $batch->workers[0]->quota_approval_no]);
        $this->assertSame([2, 3], [$general->used(), $general->balance()]);
        Livewire::test(BatchShow::class, ['batch' => $batch])->assertSee('Submitted to FWCMS under CLAB quota '.$general->approval_no.'.');

        // Once submitted, the stage's page goes back to the batch; a stage it does not have is not found
        Livewire::test(RecordStage::class, ['batch' => $batch, 'stage' => 'fwcms'])->assertRedirect(route('vdr.batches.show', $batch));
        $this->get(route('vdr.batches.record', [$batch, 'arrival']))->assertNotFound();
    }

    public function test_the_workers_who_arrive_are_handed_over_into_labour_and_their_plks_completes_the_batch(): void
    {
        $contractor = $this->contractor('Mmiit Resources');
        // The recruitment system supplies the candidate's details with the biodata
        $agusBiodata = $this->biodata('Agus Alwi');
        $agusBiodata->update([
            'gender' => 'M', 'date_of_birth' => '1990-05-01', 'place_of_birth' => 'Medan', 'passport_issue_place' => 'Pematang Siantar',
            'passport_expires_at' => '2033-06-13', 'home_address' => 'Jl. Melati No. 7, RT.04/RW.017, Medan', 'next_of_kin_name' => 'Sri Alwi',
            'next_of_kin_relationship' => 'Wife', 'trade' => 'GW', 'salary' => 1700,
        ]);
        $batch = $this->batch($this->workorder($contractor), [$agusBiodata, $this->biodata('Budi Santoso'), $this->biodata('Dedi Riyadi')], 'submitted', [
            'clab_quota_id' => $this->clabQuota(10)->id, 'fwcms_submitted_at' => today()->subDays(20),
        ]);
        [$agus, $budi, $dedi] = $batch->workers->modelKeys();
        $batch->workers()->update([
            'quota_approval_no' => 'KDN/21001/QB2610000', 'fwcms_ref' => 'BPA/FWCMS/RDAW1000000001',
            'cv_fee_paid_at' => today()->subDays(12), 'cv_expires_at' => today()->addMonths(3),
        ]);
        $staff = $this->staff();

        // The Calling Visa, with each worker's CV receipt
        Livewire::actingAs($staff)->test(RecordStage::class, ['batch' => $batch, 'stage' => 'calling-visa'])
            ->set('entries', [$agus => '26CV0000001', $budi => '26CV0000002', $dedi => '26CV0000003'])
            ->set('actionDate', today()->subDays(10)->toDateString())
            ->call('submit')->assertHasNoErrors();
        $page = Livewire::actingAs($staff)->test(BatchShow::class, ['batch' => $batch->fresh()]);
        $this->assertSame(['visa_approved', '26CV0000002'], [$batch->fresh()->status, $batch->workers()->find($budi)->cv_receipt_no]);

        // On the arrival date Dedi did not turn up (PTM)
        $page->call('startProgress')->set('ptmIds', [$dedi])->set('actionDate', today()->subDays(3)->toDateString())->call('recordArrival')->assertHasNoErrors();
        $this->assertSame(['arrived', false], [$batch->fresh()->status, $batch->fresh()->isDone()]);
        $this->assertTrue($batch->workers()->find($dedi)->is_ptm);
        $this->assertSame(today()->subDays(3)->toDateString(), $batch->workers()->find($agus)->entry_date->toDateString());

        // Handed over: the two who came are the contractor's workers in Labour from today
        $page->call('startProgress')->call('handOver')->assertHasNoErrors();
        $labour = Worker::where('contractor_id', $contractor->id)->orderBy('name')->get();
        $this->assertSame(['Agus Alwi', 'Budi Santoso'], $labour->pluck('name')->all());
        $this->assertSame(['active', 'Hired', today()->subDays(3)->toDateString()], [$labour[0]->status, $labour[0]->substatus, $labour[0]->entered_at->toDateString()]);
        $this->assertSame(today()->toDateString(), $labour[0]->employments()->sole()->started_at->toDateString());
        $this->assertSame(2, $contractor->fresh()->workers);
        $this->assertNull($batch->workers()->find($dedi)->worker_id);

        // Each brings their biodata and VDR application into Labour, as on the legacy "Add Labour in Batch" form
        $worker = $labour[0];
        $this->assertSame(
            ['male', '1990-05-01', 'Medan', 'Pematang Siantar', '2033-06-13', 'Jl. Melati No. 7, RT.04/RW.017, Medan', 'Sri Alwi', 'Wife', 'GW', '1700.00', 'PT Cahaya Karya Nusantara'],
            [$worker->gender, $worker->date_of_birth->toDateString(), $worker->place_of_birth, $worker->passport_issue_place, $worker->passport_expires_at->toDateString(), $worker->home_address,
                $worker->next_of_kin_name, $worker->next_of_kin_relationship, $worker->work_trade, $worker->salary, $worker->recruiter?->name]);
        $this->assertSame(
            ['clab', 'Indonesia', 'KDN/21001/QB2610000', 'BPA/FWCMS/RDAW1000000001', '26CV0000001', today()->addMonths(3)->toDateString(), today()->subDays(12)->toDateString()],
            [$worker->biodata_type, $worker->source_country, $worker->quota_approval_no, $worker->fwcms_ref, $worker->cv_receipt_no, $worker->cv_expires_at->toDateString(), $worker->cv_fee_paid_at->toDateString()]);
        Livewire::test(WorkerDetails::class, ['worker' => $worker])
            ->assertSeeInOrder(['VDR application', $batch->workorder->workorder_no, (string) $batch->batch_no, 'CLAB', 'Indonesia', 'KDN/21001/QB2610000', 'BPA/FWCMS/RDAW1000000001', '26CV0000001'])
            ->assertSee(route('vdr.batches.show', $batch));

        // The PLKS for each of them completes the batch
        Livewire::actingAs($staff)->test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'plks'])
            ->assertSet('permitExpiry', [$agus => today()->addYear()->subDay()->toDateString(), $budi => today()->addYear()->subDay()->toDateString()])
            ->set('entries', [$agus => 'EP000001', $budi => 'EP000002'])
            ->set("permitExpiry.{$agus}", today()->addYear()->addDay()->toDateString())
            ->call('submit')->assertHasErrors("permitExpiry.{$agus}")->assertSee('A work permit lasts a year: at most '.today()->addYear()->format('d M Y').'.')
            ->set("permitExpiry.{$agus}", today()->addYear()->subDay()->toDateString())
            ->call('submit')->assertHasNoErrors();
        $this->assertSame(['completed', today()->toDateString()], [$batch->fresh()->status, $batch->fresh()->completed_at->toDateString()]);
        $this->assertSame(['Nurul Nadia', 'PLKS issued for 2 workers. Batch completed.'], [$batch->fresh()->done_by, $batch->fresh()->done_note]);
        $this->assertSame(['EP000001', today()->addYear()->subDay()->toDateString()], [$labour[0]->fresh()->permit_no, $labour[0]->fresh()->permit_expires_at->toDateString()]);

        Livewire::actingAs($staff)->test(BatchShow::class, ['batch' => $batch->fresh()])->assertSeeInOrder(['PLKS issued for 2 workers. Batch completed.', 'Handed over to the contractor: 2 workers added to Labour.', 'Workers arrived: 2 of 3, 1 did not turn up (PTM).', 'Calling Visa approved.']);
    }

    public function test_a_batch_none_of_whose_workers_turned_up_is_closed_and_their_places_stay_used(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 5);
        $batch = $this->batch($workorder, [$this->biodata('Agus Alwi'), $this->biodata('Budi Santoso')], 'visa_approved', ['visa_approved_at' => today()->subWeek()]);

        Livewire::actingAs($this->staff())->test(BatchShow::class, ['batch' => $batch])
            ->call('startProgress')->set('ptmIds', $batch->workers->modelKeys())->call('recordArrival')->assertHasNoErrors();

        $batch->refresh();
        $this->assertSame(['closed', 'None of the workers turned up (PTM).'], [$batch->status, $batch->close_reason]);
        $this->assertSame(['Nurul Nadia', 'Workers arrived: 0 of 2, 2 did not turn up (PTM).'], [$batch->done_by, $batch->done_note]);
        $this->assertSame(2, $workorder->quotaUsed());
        $this->assertSame(0, Worker::count());
    }

    public function test_fwcms_rejection_and_closing_need_a_reason_and_a_batch_cannot_be_closed_once_its_workers_arrived(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 10);
        $submitted = $this->batch($workorder, [$this->biodata('Agus Alwi')], 'submitted', ['fwcms_submitted_at' => today()->subWeek()]);
        $withVisa = $this->batch($workorder, [$this->biodata('Budi Santoso')], 'visa_approved', ['visa_approved_at' => today()->subWeek()]);
        $arrived = $this->batch($workorder, [$this->biodata('Dedi Riyadi')], 'arrived', ['arrived_at' => today()->subWeek()]);
        $this->actingAs($this->staff());

        Livewire::test(BatchShow::class, ['batch' => $submitted])->call('startReject')->call('rejectByFwcms')->assertHasErrors(['actionReason' => 'required'])
            ->set('actionReason', 'Biodata does not match the passport.')->call('rejectByFwcms')->assertHasNoErrors();
        $this->assertSame(['rejected', 'Biodata does not match the passport.'], [$submitted->fresh()->status, $submitted->fresh()->reject_reason]);
        $this->assertSame('Rejected by FWCMS: Biodata does not match the passport.', $submitted->fresh()->done_note);

        Livewire::test(BatchShow::class, ['batch' => $withVisa])->call('startClose')->call('closeBatch')->assertHasErrors(['actionReason' => 'required'])
            ->set('actionReason', 'The contractor withdrew the application.')->call('closeBatch')->assertHasNoErrors();
        $this->assertSame(['closed', 'The contractor withdrew the application.'], [$withVisa->fresh()->status, $withVisa->fresh()->close_reason]);
        $this->assertSame('Batch closed: The contractor withdrew the application.', $withVisa->fresh()->done_note);
        $this->assertSame(3, $workorder->quotaUsed());

        Livewire::test(BatchShow::class, ['batch' => $arrived])->assertDontSee('Close batch')->call('startClose')->assertStatus(400);
        $this->assertSame('arrived', $arrived->fresh()->status);
    }

    public function test_each_letter_can_be_printed_once_the_batch_has_got_that_far(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'));
        $batch = $this->batch($workorder, [$this->biodata('Agus Alwi'), $this->biodata('Budi Santoso')], 'approved');
        $this->actingAs($this->staff());

        $this->get(route('vdr.batches.letter', [$batch, 'lampiran-a']))->assertOk()->assertSeeInOrder(['Lampiran A', 'Mmiit Resources', 'Agus Alwi', 'PT Cahaya Karya Nusantara', 'Budi Santoso']);
        $this->get(route('vdr.batches.letter', [$batch, 'insurance']))->assertNotFound();
        $this->get(route('vdr.batches.letter', [$batch, 'handover']))->assertNotFound();
        $this->get(route('vdr.batches.letter', [$batch, 'unknown']))->assertNotFound();

        $csv = $this->get(route('vdr.batches.lampiran-a-excel', $batch))->assertOk()->assertDownload("lampiran-a-batch-{$batch->batch_no}.csv")->streamedContent();
        $this->assertStringContainsString('"Agus Alwi",'.$batch->workers[0]->passport_no.',Indonesia,M,,,"PT Cahaya Karya Nusantara",CLAB,', $csv);

        // Handed over: the workers who came are handed over; the one who did not turn up is named as not handed over
        $batch->update(['status' => 'handed_over', 'visa_approved_at' => today()->subMonth(), 'arrived_at' => today()->subWeeks(2), 'handed_over_at' => today()->subWeek()]);
        $batch->workers[0]->update(['worker_id' => $workorder->contractor->workerRecords()->create(['name' => 'Agus Alwi', 'passport_no' => $batch->workers[0]->passport_no, 'nationality' => 'Indonesia'])->id]);
        $batch->workers[1]->update(['is_ptm' => true]);
        $this->get(route('vdr.batches.letter', [$batch, 'insurance']))->assertOk();
        $this->get(route('vdr.batches.letter', [$batch, 'handover']))->assertOk()->assertSeeInOrder(['Mmiit Resources', 'hands over the worker', 'Agus Alwi', 'Budi Santoso did not turn up on the arrival date (PTM) and is not handed over.']);
    }

    public function test_a_replacement_batch_for_the_workers_who_did_not_turn_up_starts_filled_in(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 10);
        $batch = $this->batch($workorder, [$this->biodata('Agus Alwi'), $this->biodata('Budi Santoso')], 'arrived', ['country' => 'Nepal', 'arrived_at' => today()->subDay()]);
        $batch->workers()->first()->update(['is_ptm' => true]);
        $replacing = route('vdr.batches.create', ['workorder' => $workorder, 'replacing' => $batch->id]);

        $this->actingAs($this->staff())->get(route('vdr.batches.show', $batch))->assertOk()
            ->assertSee('1 worker did not turn up (PTM)')
            ->assertSee('href="'.e($replacing).'"', false);

        Livewire::withQueryParams(['replacing' => $batch->id])->test(BatchCreate::class, ['workorder' => $workorder])
            ->assertSet('isReplacement', true)
            ->assertSet('country', 'Nepal')
            ->assertSet('replacementReason', "Replacing 1 worker who did not turn up in batch {$batch->batch_no}.");
    }

    public function test_the_quota_page_shows_each_kind_with_the_places_used_and_left_for_staff_only(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 5);
        $workorder->act446Quota()->create(['approval_no' => 'JTKSM/446/26/01234', 'approved_count' => 4, 'approved_at' => today()->subMonth(), 'expires_at' => today()->addMonths(6)]);
        $clab = $this->clabQuota(10, ['remarks' => 'General quota.']);
        $this->batch($workorder, [$this->biodata('Agus Alwi'), $this->biodata('Budi Santoso')], 'submitted', ['clab_quota_id' => $clab->id]);
        $this->actingAs($this->staff());

        $this->get(route('vdr.quotas.index'))->assertOk()
            ->assertSeeInOrder(['Quota', 'CLAB', '1', 'Client', '1', '446', '1'])
            ->assertSeeInOrder([$clab->approval_no, 'General quota.', 'CLAB', 'Any contractor', '2 / 10', '8'])
            ->assertDontSee('JTKSM/446/26/01234');
        $this->get(route('vdr.quotas.index', ['kind' => 'client']))->assertOk()
            ->assertSeeInOrder(['KDN.IM.S.600-2/2/3 Jld.2(15)', $workorder->workorder_no, 'Mmiit Resources', 'CLAB', 'G4', '2 / 5', '3']);
        $this->get(route('vdr.quotas.index', ['kind' => 'act446']))->assertOk()
            ->assertSeeInOrder(['JTKSM/446/26/01234', $workorder->workorder_no, '2 / 4', '2']);
        $this->get(route('vdr.quotas.index', ['state' => 'used_up']))->assertOk()->assertSee('No quotas found');

        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT]))->get(route('vdr.quotas.index'))->assertForbidden();
    }

    public function test_the_quota_page_adds_up_the_places_left_in_valid_quotas_of_each_kind(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 5);
        $workorder->act446Quota()->create(['approval_no' => 'JTKSM/446/26/01234', 'approved_count' => 4, 'approved_at' => today()->subMonth(), 'expires_at' => today()->addMonths(6)]);
        $clab = $this->clabQuota(10);
        $this->clabQuota(3);
        $this->clabQuota(7, ['expires_at' => today()->subDay()]);
        $this->batch($workorder, [$this->biodata('Agus Alwi'), $this->biodata('Budi Santoso')], 'submitted', ['clab_quota_id' => $clab->id]);

        $stats = Livewire::actingAs($this->staff())->test(QuotaIndex::class)->instance()->stats;

        $this->assertSame(['clab' => 11, 'clabQuotas' => 2, 'client' => 3, 'clientQuotas' => 1, 'act446' => 2, 'act446Quotas' => 1, 'expiring' => 0], $stats);
    }

    public function test_staff_add_clab_quotas_and_correct_any_quota_but_never_below_the_places_used(): void
    {
        $contractor = $this->contractor('Mmiit Resources');
        $workorder = $this->workorder($contractor, approved: 5);
        $this->batch($workorder, [$this->biodata('Agus Alwi'), $this->biodata('Budi Santoso')], 'submitted');
        $existing = $this->clabQuota(100, ['approval_no' => 'KDN/21001/QB26000001']);

        $staff = $this->staff();
        $this->actingAs($staff)->get(route('vdr.quotas.index'))->assertSee([route('vdr.quotas.create'), route('vdr.quotas.edit', $existing)]);
        $page = Livewire::actingAs($staff)->test(QuotaForm::class)
            ->set('approvalNo', 'KDN/21001/QB26000001')
            ->set('approvedCount', '40')
            ->set('type', 'case_to_case')
            ->set('approvedAt', today()->subWeek()->toDateString())
            ->assertSet('expiresAt', today()->subWeek()->addYear()->subDay()->toDateString())
            ->set('expiresAt', today()->subMonth()->toDateString())
            ->call('submit')
            ->assertHasErrors(['approvalNo' => 'unique', 'contractorId' => 'required', 'expiresAt' => 'after']);

        $page->set('approvalNo', 'KDN/21002/QB26000002')->set('contractorId', (string) $contractor->id)->set('expiresAt', today()->addYear()->toDateString())
            ->call('submit')->assertHasNoErrors()->assertRedirect(route('vdr.quotas.index'));
        $quota = VdrQuota::where('approval_no', 'KDN/21002/QB26000002')->sole();
        $this->assertSame(['clab', 'case_to_case', $contractor->id, 40], [$quota->kind, $quota->type, $quota->contractor_id, $quota->approved_count]);

        // The workorder's quota: 2 workers use it, so it can't approve fewer
        $editPage = Livewire::actingAs($staff)->test(QuotaForm::class, ['quota' => $workorder->quota])
            ->assertSet('approvalNo', 'KDN.IM.S.600-2/2/3 Jld.2(15)')
            ->assertDontSee('Workers from')
            ->set('approvedCount', '1')->call('submit')
            ->assertHasErrors(['approvedCount' => 'min'])
            ->assertSee('2 workers already use this quota, so it cannot approve fewer.');
        $editPage->set('approvedCount', '8')->call('submit')->assertHasNoErrors()->assertRedirect(route('vdr.quotas.index', ['kind' => 'client']));
        $this->assertSame(8, $workorder->quota->fresh()->approved_count);
        $this->assertSame('client', $workorder->quota->fresh()->kind);
        $this->assertStringStartsWith('Quota approval changed: KDN.IM.S.600-2/2/3 Jld.2(15), 8 workers', $workorder->logs()->latest('id')->first()->remarks);
    }

    public function test_the_vdr_dashboard_shows_the_workers_who_arrived_the_batches_at_each_stage_and_the_quotas(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 10, expiresAt: today()->addDays(20)->toDateString());
        $arrived = $this->batch($workorder, [$this->biodata('Agus Alwi'), $this->biodata('Budi Santoso'), $this->biodata('Dedi Riyadi')], 'arrived', ['arrived_at' => today()]);
        $arrived->workers()->first()->update(['is_ptm' => true]);
        $this->batch($workorder, [$this->biodata('Joko Susilo')], 'in_approval', ['approval_step' => 'received']);
        $clab = $this->clabQuota(50);

        $page = Livewire::actingAs($this->staff())->test(VdrDashboard::class)
            ->assertSeeInOrder(['VDR dashboard', 'Quota places left', '6', 'Quotas expiring', '1'])
            ->assertSeeInOrder(['Batches in progress', 'In approval', '1', 'Arrived, to hand over', '1'])
            ->assertSeeInOrder(['CLAB quotas', $clab->approval_no, '50 of 50 left · Any contractor'])
            ->assertSeeInOrder(['Client quotas expiring', 'Mmiit Resources', $workorder->workorder_no.' · 6 places left']);
        $this->assertSame(['arrived' => 2, 'ptm' => 1], array_slice(last($page->instance()->monthlyArrivals), 1));

        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT]))->get(route('vdr.dashboard'))->assertForbidden();
    }

    public function test_a_workorder_and_each_of_its_batches_keep_their_own_documents(): void
    {
        Storage::fake();
        $pdf = fn (string $name) => UploadedFile::fake()->create($name, 200, 'application/pdf');
        $workorder = $this->workorder($this->contractor('Mmiit Resources'));
        $batch = $this->batch($workorder, [$this->biodata('Agus Alwi')], 'visa_approved');
        $this->actingAs($this->staff());

        Livewire::test(WorkorderShow::class, ['workorder' => $workorder])
            ->set('incoming', [$pdf('Surat_Kelulusan_KDN.pdf'), $pdf('Penyata_KWSP.pdf')])
            ->set('fileNotes.0', 'Quota approval letter')
            ->call('uploadDocuments')->assertHasNoErrors();
        $batchPage = Livewire::test(BatchShow::class, ['batch' => $batch])
            ->set('incoming', [$pdf('Evisa-Note-BATCH_1.pdf')])
            ->call('uploadDocuments')->assertHasNoErrors();

        $letter = VdrDocument::where('file_name', 'Surat_Kelulusan_KDN.pdf')->sole();
        $note = VdrDocument::where('file_name', 'Evisa-Note-BATCH_1.pdf')->sole();
        $this->assertSame([$workorder->id, null, 'Quota approval letter', 'Nurul Nadia'], [$letter->vdr_workorder_id, $letter->vdr_batch_id, $letter->description, $letter->uploaded_by]);
        $this->assertSame([$workorder->id, $batch->id], [$note->vdr_workorder_id, $note->vdr_batch_id]);
        Storage::assertExists([$letter->path, $note->path]);
        $this->assertSame('2 documents uploaded: Surat_Kelulusan_KDN.pdf, Penyata_KWSP.pdf.', $workorder->logs()->first()->remarks);

        // Each page lists only its own
        $this->get(route('vdr.workorders.show', $workorder))->assertSee('Surat_Kelulusan_KDN.pdf')->assertDontSee('Evisa-Note-BATCH_1.pdf');
        $this->get(route('vdr.batches.show', ['batch' => $batch, 'tab' => 'documents']))->assertSee('Evisa-Note-BATCH_1.pdf')->assertDontSee('Surat_Kelulusan_KDN.pdf');

        // Downloaded under the name it was uploaded with; the workorder's documents are not the batch's to give out or delete
        $batchPage->call('downloadDocument', $note->id)->assertFileDownloaded('Evisa-Note-BATCH_1.pdf');
        Livewire::test(BatchShow::class, ['batch' => $batch])->call('downloadDocument', $letter->id)->assertStatus(404);
        Livewire::test(BatchShow::class, ['batch' => $batch])->call('confirmDeleteDocument', $letter->id)->assertStatus(404);

        $batchPage->call('confirmDeleteDocument', $note->id)->call('deleteDocument');
        $this->assertModelMissing($note);
        Storage::assertMissing($note->path);
        $this->assertSame('Document deleted: Evisa-Note-BATCH_1.pdf.', $batch->logs()->first()->remarks);
    }

    public function test_only_documents_and_scans_can_be_uploaded_up_to_ten_at_a_time(): void
    {
        Storage::fake();
        $page = Livewire::actingAs($this->staff())->test(WorkorderShow::class, ['workorder' => $this->workorder($this->contractor('Mmiit Resources'))]);

        $page->call('uploadDocuments')->assertHasErrors(['files' => 'required']);
        // A file turned away doesn't hold up the next ones
        $page->set('incoming', [UploadedFile::fake()->create('setup.exe', 10)])->assertHasErrors(['incoming.0' => 'mimes'])->assertSet('files', []);

        $page->set('incoming', collect(range(1, 11))->map(fn ($n) => UploadedFile::fake()->create("scan-{$n}.pdf", 50, 'application/pdf'))->all())
            ->assertHasErrors(['incoming'])
            ->assertSee('Up to 10 files at a time.');
        $this->assertCount(10, $page->get('files'));
    }

    public function test_staff_tick_off_each_required_document_with_the_date_it_was_received(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'));
        $page = Livewire::actingAs($this->staff())->test(WorkorderShow::class, ['workorder' => $workorder])
            ->assertSee('0 of 3 received');

        $page->set('received.mohr_approval', today()->addDay()->toDateString())->assertHasErrors(['received.mohr_approval' => 'before_or_equal']);
        $this->assertNull($workorder->fresh()->documents_received);

        $page->set('received.mohr_approval', today()->subDays(2)->toDateString())->assertHasNoErrors()
            ->assertSee('1 of 3 received')
            ->assertSee('Received · ticked off by Nurul Nadia');
        $this->assertSame(['on' => today()->subDays(2)->toDateString(), 'by' => 'Nurul Nadia'], $workorder->fresh()->documentReceived('mohr_approval'));
        $this->assertSame('Required document received on '.today()->subDays(2)->format('d M Y').': Surat Kelulusan Asal dari Kementerian Sumber Manusia.', $workorder->logs()->first()->remarks);

        // Clearing the date undoes it
        $page->set('received.mohr_approval', '');
        $this->assertNull($workorder->fresh()->documents_received);
        $this->assertStringStartsWith('Required document no longer marked received', $workorder->logs()->first()->remarks);
    }

    public function test_a_batch_done_when_it_ends_takes_no_more_documents_or_notes_until_a_super_admin_undoes_it(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'));
        $batch = $this->batch($workorder, [$this->biodata('Agus Alwi')], 'draft');
        $staff = $this->staff();
        $batch->close($staff, 'The contractor withdrew.', today());

        $page = Livewire::actingAs($staff)->test(BatchShow::class, ['batch' => $batch->fresh()])
            ->assertSee('Done: ticked by Nurul Nadia')->assertSee('Remark: Batch closed: The contractor withdrew.')
            ->assertDontSeeHtml('wire:click="startLog"')->assertDontSee('Undo done');
        $page->set('logRemarks', 'One more note.')->call('addLog')->assertForbidden();
        Livewire::actingAs($staff)->test(BatchShow::class, ['batch' => $batch->fresh()])->call('confirmDeleteDocument', 1)->assertForbidden();
        $this->assertSame(['Batch closed: The contractor withdrew.'], $batch->logs()->pluck('remarks')->all());
        $this->actingAs($staff)->get(route('vdr.workorders.show', $workorder))->assertSeeInOrder([$batch->batch_no, 'Closed', 'Done']);

        // Undone by a Super Admin: notes can be added, then staff mark it as done again.
        Livewire::actingAs(User::factory()->create(['name' => 'Redzuan', 'role' => User::ROLE_SUPER_ADMIN]))->test(BatchShow::class, ['batch' => $batch->fresh()])
            ->call('startUndoDone')->set('undoDoneReason', 'The FCL copies were not uploaded.')->call('undoDone')->assertHasNoErrors()
            ->assertSee('Next: mark it as done again');
        Livewire::actingAs($staff)->test(BatchShow::class, ['batch' => $batch->fresh()])
            ->set('logRemarks', 'FCL copies found.')->call('addLog')->assertHasNoErrors()
            ->call('startMarkDone')->set('doneRemark', 'FCL copies uploaded.')->call('markDone')->assertHasNoErrors()
            ->assertSee('Done: ticked by Nurul Nadia')->assertSee('Remark: FCL copies uploaded.');
        $this->assertSame(['Marked as done: locked for audit. Remark: FCL copies uploaded.', 'FCL copies found.', 'Done undone by a Super Admin: unlocked. Reason: The FCL copies were not uploaded.'],
            $batch->logs()->limit(3)->pluck('remarks')->all());
    }

    public function test_batches_that_ended_before_ticking_was_automatic_are_ticked_from_the_tracking_log_event_that_ended_them(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 5);
        $closed = $this->batch($workorder, [$this->biodata('Agus Alwi')], 'closed', ['closed_at' => today()->subWeek(), 'close_reason' => 'The contractor withdrew.']);
        VdrLog::create(['vdr_workorder_id' => $workorder->id, 'vdr_batch_id' => $closed->id, 'kind' => 'event', 'logged_at' => now()->subWeek(), 'attend_by' => 'Nurul Nadia', 'remarks' => 'Batch closed: The contractor withdrew.']);
        VdrLog::create(['vdr_workorder_id' => $workorder->id, 'vdr_batch_id' => $closed->id, 'kind' => 'note', 'logged_at' => now()->subDay(), 'attend_by' => 'Redzuan', 'remarks' => 'Letter filed.']);
        $open = $this->batch($workorder, [$this->biodata('Budi Santoso')], 'submitted');

        $this->assertSame(1, VdrBatch::closeOffEnded());

        $closed->refresh();
        $this->assertSame(['Nurul Nadia', 'Batch closed: The contractor withdrew.', today()->subWeek()->toDateString()], [$closed->done_by, $closed->done_note, $closed->done_at->toDateString()]);
        $this->assertFalse($open->fresh()->isDone());
    }

    public function test_each_user_tags_workorders_for_themselves_and_filters_the_list_by_their_tags(): void
    {
        $tagged = $this->workorder($this->contractor('Mega Bina Sdn. Bhd.'));
        $other = $this->workorder($this->contractor('Puncak Jaya Sdn. Bhd.'));
        $staff = $this->staff();
        $viewOnly = User::factory()->create(['name' => 'Aida Kamaruddin', 'role' => User::ROLE_STAFF, 'view_only_modules' => ['vdr']]);

        // On the workorder's page, with VDR view only too: tagging changes nothing on the workorder
        Livewire::actingAs($viewOnly)->test(WorkorderShow::class, ['workorder' => $tagged])
            ->set('tags', ['blue', 'red'])->assertHasNoErrors()->assertSet('tags', ['red', 'blue'])->assertSee('Your tags: Red, Blue');
        $this->assertSame(['red', 'blue'], Tag::colorsOf($viewOnly, 'vdr_workorder', $tagged->id));
        Livewire::actingAs($viewOnly)->test(Index::class)->assertSet("rowTags.{$tagged->id}", ['red', 'blue'])->assertSet("rowTags.{$other->id}", []);

        // From a row's Tag menu in the list, which filters by the user's own colours: not another user's, nor a renewal's
        Tag::create(['user_id' => $staff->id, 'type' => 'renewal', 'record_id' => $tagged->id, 'color' => 'red']);
        Livewire::actingAs($staff)->test(Index::class)
            ->set("rowTags.{$other->id}", ['red'])->assertHasNoErrors()->assertSee('Your tags: Red')
            ->set('tag', 'red')->assertSee($other->workorder_no)->assertDontSee($tagged->workorder_no)
            ->assertSee('Remove Red from this one')->call('clearFilters')->assertSet('tag', '')
            ->set('tag', 'red')->call('removeTag')->assertSet('tag', '');
        $this->assertSame([[], ['red', 'blue']], [Tag::colorsOf($staff, 'vdr_workorder', $other->id), Tag::colorsOf($viewOnly, 'vdr_workorder', $tagged->id)]);
    }
}
