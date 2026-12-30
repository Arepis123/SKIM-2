<?php

namespace Tests\Feature;

use App\Jobs\ExportList;
use App\Livewire\ActivityLogs\Index as ActivityLogs;
use App\Livewire\Configuration\StatusLists as StatusListsPage;
use App\Livewire\Labour\WorkerDetails;
use App\Livewire\Notifications\Index as Notifications;
use App\Livewire\Vdr\Batches\Create as BatchCreate;
use App\Livewire\Vdr\Batches\FullPage as BatchFullPage;
use App\Livewire\Vdr\Batches\RecordStage;
use App\Livewire\Vdr\Batches\Show as BatchShow;
use App\Livewire\Vdr\Batches\UploadWorkers;
use App\Livewire\Vdr\Batches\WorkerForm;
use App\Livewire\Vdr\Dashboard as VdrDashboard;
use App\Livewire\Vdr\Quotas\Form as QuotaForm;
use App\Livewire\Vdr\Quotas\Index as QuotaIndex;
use App\Livewire\Vdr\Workorders\Create as WorkorderCreate;
use App\Livewire\Vdr\Workorders\Index;
use App\Livewire\Vdr\Workorders\Show as WorkorderShow;
use App\Models\ActivityLog;
use App\Models\ApprovalFlow;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Contractor;
use App\Models\Recruiter;
use App\Models\Tag;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use App\Models\VdrDocument;
use App\Models\VdrLog;
use App\Models\VdrQuota;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use App\Models\WorkerContract;
use App\Notifications\ApprovalDecided;
use App\Notifications\ApprovalRequested;
use App\Support\Lists\VdrList;
use App\Support\MenuAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /** A staff member who ticks Received (Operation) or Processed (Operation Assistant), or approves a batch's step (HOU Operation, Finance). */
    private function holding(string $position, string $name): User
    {
        $user = User::factory()->create(['name' => $name, 'role' => User::ROLE_STAFF]);

        return match ($position) {
            'operation' => $this->onStatusList($user, 'vdr.received'),
            'operation_assistant' => $this->onStatusList($user, 'vdr.processed'),
            'hou_operation' => $this->nameApprover('vdr_batch', $user, 'hou_verified'),
            'finance' => $this->nameApprover('vdr_batch', $user, 'finance_verified'),
        };
    }

    /** $batch received by $operation and processed by $assistant: the request it is sent with. */
    private function processed(VdrBatch $batch, User $operation, User $assistant): ApprovalRequest
    {
        $this->assertNull($batch->markReceived($operation));
        $this->assertNull($batch->markProcessed($assistant));

        return $batch->fresh()->approvalRequest;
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

    /**
     * A worker's biodata to apply for them with (VdrBiodata::LABELS), on a passport of their own.
     *
     * @return array<string, mixed>
     */
    private function biodata(string $name, string $type = 'clab', string $country = 'Indonesia', string $recruiter = 'PT Cahaya Karya Nusantara'): array
    {
        static $n = 0;
        $n++;

        return [
            'name' => $name, 'passport_no' => sprintf('C%07d', $n), 'nationality' => $country, 'biodata_type' => $type, 'recruiter_id' => Recruiter::named($recruiter, $country)->id,
            'passport_issue_place' => 'Surabaya', 'passport_expires_at' => today()->addYears(4)->toDateString(), 'gender' => 'M', 'date_of_birth' => today()->subYears(30)->toDateString(),
            'place_of_birth' => 'Surabaya', 'trade' => 'GW', 'salary' => '1700',
        ];
    }

    /** The Add Worker page of $batch, with $worker (biodata()) keyed in. */
    private function keyIn(VdrBatch $batch, array $worker, ?User $by = null): Testable
    {
        $page = Livewire::actingAs($by ?? $this->staff())->test(WorkerForm::class, ['batch' => $batch]);
        foreach (array_diff_key($worker, ['nationality' => true]) as $column => $value) {
            $page->set("form.{$column}", (string) $value);
        }

        return $page;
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

    /** A batch of $workers (biodata) under $workorder. From FWCMS on, they stand where it does, on its dates. */
    private function batch(VdrWorkorder $workorder, array $workers, string $status = 'draft', array $attributes = []): VdrBatch
    {
        $batch = $workorder->batches()->create(array_merge([
            'batch_no' => VdrBatch::nextBatchNo(), 'status' => $status, 'country' => 'Indonesia', 'branch' => 'KL', 'submitted_at' => today()->subDays(10),
            'attending_officer' => 'Nurul Nadia', 'sender_name' => 'Encik Izzat', 'sender_phone' => '0123456789',
        ], $attributes));
        $batch->workers()->createMany(array_map(fn (array $worker): array => [...$worker, 'biodata_type' => $worker['biodata_type'].($workorder->isOutsource() ? '_outsource' : '')], $workers));
        $reached = $status === 'completed' ? 3 : (int) array_search($status, VdrBatchWorker::STAGES, true);
        $batch->workers()->update([
            'cv_printed_at' => $reached >= 1 ? $batch->visa_approved_at ?? today()->subWeek() : null,
            'entry_date' => $reached >= 2 ? $batch->arrived_at ?? today() : null,
            'handed_over_at' => $reached >= 3 ? $batch->handed_over_at ?? today() : null,
        ]);

        return $batch;
    }

    public function test_vdr_list_gear_menu_picks_columns_and_exports_the_tab(): void
    {
        Queue::fake();
        Storage::fake();
        $mmiit = $this->contractor('Mmiit Resources');
        $normal = $this->workorder($mmiit, approved: 5, daysAgo: 20);
        $batch = $this->batch($normal, [$this->biodata('Agus Alwi'), $this->biodata('Muhammad Zaeni')], 'submitted');
        $this->workorder($this->contractor('Bina Jaya'), approved: 3, daysAgo: 10, workerType: 'outsource');
        $staff = $this->staff();
        $headings = fn () => preg_split('/\s*\n\s*/', trim(strip_tags(Str::after(Str::between(
            $this->actingAs($staff)->get(route('vdr.workorders.index'))->getContent(), '<thead', '</thead>'), '>'))));

        Livewire::actingAs($staff)->test(Index::class)
            ->call('startArrange')->set('picked', [...VdrList::DEFAULT_COLUMNS, 'clab_id', 'batches_count'])->call('saveColumns');
        $this->assertSame(['Workorder no.', 'Contractor', 'Quota used', 'Left', 'Quota expiry', 'Latest batch', 'Submitted', 'CLAB ID', 'Batches', 'Export', 'Edit columns'], $headings());

        // The Normal tab, with a batch at Submitted to FWCMS: the bell says which
        Livewire::actingAs($staff)->test(Index::class)->set('workerType', 'normal')->set('stage', 'submitted')
            ->assertSee('Batch: Submitted to FWCMS')->call('export');
        Queue::pushed(ExportList::class)->sole()->handle();

        $notice = $staff->notifications()->sole();
        $this->assertSame('1 workorder (Normal tab, Batch: Submitted to FWCMS). The file is kept for 7 days.', $notice->data['text']);
        $csv = $this->get($notice->data['url'])->assertOk()->streamedContent();
        $this->assertSame([
            ['Workorder no.', 'Contractor', 'Quota used', 'Left', 'Quota expiry', 'Latest batch', 'Submitted', 'CLAB ID', 'Batches'],
            [$normal->workorder_no, 'Mmiit Resources', '2 / 5', '3', today()->addMonths(6)->toDateString(), "{$batch->batch_no} · Submitted to FWCMS", today()->subDays(20)->toDateString(), $mmiit->clab_id, '1'],
        ], array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\n", trim(Str::after($csv, "\xEF\xBB\xBF")))));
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
        $addUrl = route('vdr.batches.add-worker', ['batch' => $batch, 'full-page' => 1]);
        $this->get($url)->assertOk()->assertSee(['Batch '.$batch->batch_no, 'Agus Alwi', 'Close', $addUrl])->assertDontSee('All VDRs');
        Livewire::test(BatchFullPage::class, ['batch' => $batch])->assertHasNoErrors();

        // Its forms open as pages without the sidebar too, and go back to it
        $this->get($addUrl)->assertOk()->assertSee(['Add Worker', 'Batch '.$batch->batch_no])->assertDontSee('All VDRs');
        $page = Livewire::withQueryParams(['full-page' => 1])->test(WorkerForm::class, ['batch' => $batch]);
        foreach (array_diff_key($this->biodata('Budi Santoso'), ['nationality' => true]) as $column => $value) {
            $page->set("form.{$column}", (string) $value);
        }
        $page->call('submit')->assertHasNoErrors()->assertRedirect($url);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT]))->get($url)->assertForbidden();
    }

    public function test_the_workers_tab_is_searched_sorted_and_exported_even_view_only_and_opens_in_a_page_of_its_own(): void
    {
        $batch = $this->batch($this->workorder($this->contractor('Mmiit Resources')), [
            $this->biodata('Bravo Santoso', recruiter: 'PT Maju Jaya'),
            $this->biodata('Charlie Wibowo', recruiter: 'PT Abadi Karya'),
            $this->biodata('Alpha Hidayat', recruiter: 'PT Maju Jaya'),
        ]);
        $passports = $batch->workers->pluck('passport_no', 'name');
        $batch->update(['status' => 'arrived']);
        $batch->workers->firstWhere('name', 'Alpha Hidayat')->update(['is_ptm' => true]);
        $batch->workers->firstWhere('name', 'Bravo Santoso')->update(['entry_date' => today()->subDay()]);
        $viewOnly = User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['vdr']]);
        $page = Livewire::actingAs($viewOnly)->test(BatchShow::class, ['batch' => $batch->fresh()])
            ->assertSee('Export')
            ->assertSee(route('vdr.batches.workers', $batch));
        $shown = fn () => $page->instance()->shownWorkers()->pluck('name')->all();

        $this->assertSame(['Alpha Hidayat', 'Bravo Santoso', 'Charlie Wibowo'], $shown());
        $page->call('sortWorkers', 'passport_no');
        $this->assertSame(['Bravo Santoso', 'Charlie Wibowo', 'Alpha Hidayat'], $shown());
        $page->call('sortWorkers', 'passport_no');
        $this->assertSame(['Alpha Hidayat', 'Charlie Wibowo', 'Bravo Santoso'], $shown());
        // PT Abadi Karya first, then PT Maju Jaya's workers by name.
        $page->call('sortWorkers', 'recruiter');
        $this->assertSame(['Charlie Wibowo', 'Alpha Hidayat', 'Bravo Santoso'], $shown());
        // Waiting for a visa, arrived, then PTM.
        $page->call('sortWorkers', 'standing')->assertSeeInOrder(['Waiting for visa', 'Arrived', 'PTM']);
        $this->assertSame(['Charlie Wibowo', 'Bravo Santoso', 'Alpha Hidayat'], $shown());

        // The search keeps the order chosen.
        $page->set('workerSearch', 'maju');
        $this->assertSame(['Bravo Santoso', 'Alpha Hidayat'], $shown());
        $page->set('workerSearch', $passports['Charlie Wibowo']);
        $this->assertSame(['Charlie Wibowo'], $shown());
        $page->set('workerSearch', 'nobody')->assertSee('No workers match');

        $page->set('workerSearch', 'maju')->call('sortWorkers', 'name')->call('sortWorkers', 'name')
            ->call('exportWorkers')
            ->assertFileDownloaded('vdr-batch-'.$batch->batch_no.'-workers-'.today()->format('Y-m-d').'.csv');
        ob_start();
        $page->instance()->exportWorkers()->sendContent();
        $lines = array_values(array_filter(explode("\n", ob_get_clean())));
        $this->assertStringStartsWith("\xEF\xBB\xBFNo.,Worker,\"Passport no.\",\"Biodata type\",Recruiter", $lines[0]);
        $this->assertCount(3, $lines);
        $this->assertStringStartsWith('1,"Bravo Santoso",'.$passports['Bravo Santoso'].',"CLAB BIO","PT Maju Jaya"', $lines[1]);
        $this->assertStringEndsWith(',PTM', $lines[2]);

        $batch->update(['status' => 'draft']);
        // The workers' own page has nothing to change; the whole batch on its own keeps the row actions and the menu.
        $this->actingAs($this->staff())->get(route('vdr.batches.workers', $batch))->assertOk()
            ->assertSee(['Alpha Hidayat', 'Bravo Santoso', 'Charlie Wibowo', 'Export'])
            ->assertDontSee('Open in new tab')
            ->assertDontSee('Actions for Alpha Hidayat');
        $this->get(route('vdr.batches.full-page', $batch))->assertOk()
            ->assertSee(['Actions for Alpha Hidayat', 'Take out of the batch', route('vdr.batches.workers', $batch)]);
        $this->actingAs($viewOnly)->get(route('vdr.batches.workers', $batch))->assertOk();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT]))->get(route('vdr.batches.workers', $batch))->assertForbidden();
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

    public function test_staff_register_a_draft_batch_with_the_next_batch_number_then_add_its_workers(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'));
        $this->batch($this->workorder($this->contractor('Tiang Utama Bhd.')), [$this->biodata('Hari Thapa', country: 'Nepal')], 'completed', ['batch_no' => 600]);
        $staff = $this->staff();

        Livewire::actingAs($staff)->test(BatchCreate::class, ['workorder' => $workorder])
            ->assertSee('5 of 5 places left in the quota')
            ->assertSet('senderName', 'Encik Izzat')
            ->set('country', 'Indonesia')
            ->set('receiptNo', 'OR109143-KL')
            ->call('submit')
            ->assertHasNoErrors()
            ->assertRedirect(route('vdr.batches.show', VdrBatch::where('batch_no', 601)->first()));

        $batch = VdrBatch::where('batch_no', 601)->sole();
        $this->assertSame(['draft', $workorder->id, 0, 'Add at least one worker first.'], [$batch->status, $batch->vdr_workorder_id, $batch->workers()->count(), $batch->tickProblem()]);
        // Whoever registers it attends to it; it has no person in charge until someone processes it
        $this->assertSame(['Nurul Nadia', null], [$batch->attending_officer, $batch->person_in_charge]);
        $this->actingAs($staff)->get(route('vdr.batches.show', $batch))->assertSee(['No workers in this batch', route('vdr.batches.add-worker', $batch), route('vdr.batches.upload-workers', $batch)]);

        $this->keyIn($batch, $this->biodata('Agus Alwi', 'own'), $staff)->call('submit')->assertHasNoErrors()->assertRedirect(route('vdr.batches.show', $batch));
        $this->assertSame([['Agus Alwi', 'own', 'Indonesia']], $batch->workers()->get()->map(fn ($w) => [$w->name, $w->biodata_type, $w->nationality])->all());
        $this->assertSame([4, null], [$workorder->quotaLeft(), $batch->fresh()->tickProblem()]);
        $this->assertSame(['Added 1 worker: Agus Alwi.', 'Batch registered as a draft.'], $batch->logs()->pluck('remarks')->all());
    }

    /** @return array<string, list<string>> those batches also came from before SKIM */
    public static function lessUsualCountries(): array
    {
        return ['Pakistan' => ['Pakistan'], 'Thailand' => ['Thailand'], 'Sri Lanka' => ['Sri Lanka']];
    }

    #[DataProvider('lessUsualCountries')]
    public function test_a_batch_and_a_clab_quota_can_be_for_each_country_clab_brings_workers_from(string $country): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'));
        $staff = $this->staff();
        Livewire::actingAs($staff)->test(BatchCreate::class, ['workorder' => $workorder])->set('country', $country)->call('submit')->assertHasNoErrors();
        $batch = $workorder->batches()->sole();
        $this->keyIn($batch, $this->biodata('Imran Khan', country: $country), $staff)->assertSee("The batch is for workers from {$country}.")->call('submit')->assertHasNoErrors();
        $this->assertSame([$country, $country], [$batch->country, $batch->workers()->sole()->nationality]);

        Livewire::actingAs($staff)->test(QuotaForm::class)->set('approvalNo', 'KDN/21001/QB26000009')->set('approvedCount', '40')->set('country', $country)
            ->set('approvedAt', today()->subWeek()->toDateString())->set('expiresAt', today()->addYear()->toDateString())->call('submit')->assertHasNoErrors();
        $this->assertSame($country, VdrQuota::where('approval_no', 'KDN/21001/QB26000009')->sole()->country);
    }

    public function test_the_batch_sender_phone_is_kept_in_international_form_and_an_incomplete_number_is_refused(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'));

        // The contractor's phone is on record the Malaysian way (0123456789)
        $page = Livewire::actingAs($this->staff())->test(BatchCreate::class, ['workorder' => $workorder])
            ->assertSet('senderPhone', '+60123456789')
            ->set('country', 'Indonesia')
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
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 2);
        $draft = $this->batch($workorder, [$this->biodata('Agus Alwi')]);
        $staff = $this->staff();

        // Two staff with the form open for the one place left: whoever saves last is told
        [$first, $second] = [$this->keyIn($draft, $this->biodata('Budi Santoso'), $staff)->assertSee('1 of 2 places left in the quota'), $this->keyIn($draft, $this->biodata('Dedi Riyadi'), $staff)];
        $first->call('submit')->assertHasNoErrors();
        $second->call('submit')->assertHasErrors('form')->assertSee('The quota is used up: all 2 approved workers have been applied for.');
        $this->assertSame(['Agus Alwi', 'Budi Santoso'], $draft->workers()->pluck('name')->all());

        Livewire::actingAs($staff)->test(BatchCreate::class, ['workorder' => $workorder])->set('country', 'Indonesia')->call('submit')->assertHasErrors('form');
        $this->assertSame(1, VdrBatch::count());
    }

    public function test_no_batch_can_be_registered_once_the_quota_has_expired(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), expiresAt: today()->subDay()->toDateString());

        Livewire::actingAs($this->staff())->test(BatchCreate::class, ['workorder' => $workorder])
            ->set('country', 'Indonesia')
            ->call('submit')
            ->assertHasErrors('form')
            ->assertSee('The quota approval expired on '.today()->subDay()->format('d M Y').'.');

        $this->assertSame(0, VdrBatch::count());
    }

    public function test_a_replacement_batch_needs_its_date_and_reason(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'));

        Livewire::actingAs($this->staff())->test(BatchCreate::class, ['workorder' => $workorder])
            ->set('country', 'Indonesia')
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
        $staff = $this->staff();

        // Adding: the last place taken, it goes back to the batch rather than on to another worker
        $this->actingAs($staff)->get(route('vdr.batches.show', $draft))->assertSee(route('vdr.batches.add-worker', $draft));
        $this->keyIn($draft, $this->biodata('Dedi Riyadi'), $staff)->call('saveAndAddAnother')->assertHasNoErrors()->assertRedirect(route('vdr.batches.show', $draft));
        $this->assertSame(0, $workorder->quotaLeft());
        $this->assertSame('Added 1 worker: Dedi Riyadi.', $draft->logs()->latest('id')->value('remarks'));

        // Taking out: the place goes back, and they can be applied for again
        $page = Livewire::actingAs($staff)->test(BatchShow::class, ['batch' => $draft]);
        $page->call('confirmRemove', $draft->workers()->where('name', 'Agus Alwi')->value('id'))->call('removeWorker');
        $this->assertSame(1, $workorder->quotaLeft());
        $this->assertSame(['Budi Santoso', 'Dedi Riyadi'], $draft->workers()->pluck('name')->all());
        $this->assertNull(VdrBatchWorker::passportProblem($agus['passport_no']));

        // Once the batch has left draft, its workers stay
        $draft->update(['status' => 'in_approval']);
        Livewire::actingAs($staff)->test(BatchShow::class, ['batch' => $draft])
            ->assertDontSee(['Add worker', 'Upload workers', 'Edit details'])
            ->call('confirmRemove', $draft->workers()->value('id'))->assertStatus(400);
        foreach ([WorkerForm::class, UploadWorkers::class] as $form) {
            Livewire::actingAs($staff)->test($form, ['batch' => $draft])->assertRedirect(route('vdr.batches.show', $draft));
        }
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

        // The list's tabs keep them apart
        $list = Livewire::test(Index::class)->assertSee([$normal->workorder_no, $outsource->workorder_no, 'Tiang Utama Bhd.']);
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
        $came = $batch->workers()->where('is_ptm', false)->pluck('id')->map(fn ($id) => (string) $id)->all();
        Livewire::actingAs($staff)->test(BatchShow::class, ['batch' => $batch])->set('progressIds', $came)->set('actionDate', today()->toDateString())->call('handOver')->assertHasErrors('progressIds.0');
        $page = Livewire::test(BatchShow::class, ['batch' => $batch])
            ->assertSee('Next: Generate contract')
            ->call('startProgress', 'contract')->assertSet('contractMonths', '12')->assertSet('progressIds', $came)
            ->set('actionDate', today()->subDays(4)->toDateString())->call('generateContract')->assertHasErrors(['actionDate' => 'after_or_equal'])
            ->set('actionDate', today()->addDays(91)->toDateString())->call('generateContract')->assertHasErrors(['actionDate' => 'before_or_equal'])
            ->set('actionDate', today()->addDays(2)->toDateString())->set('contractMonths', '13')->call('generateContract')->assertHasErrors(['contractMonths' => 'max'])
            ->set('contractMonths', '12')->call('generateContract')->assertHasNoErrors();
        $worker = $batch->fresh()->workers[0];
        $this->assertSame([today()->addDays(2)->toDateString(), today()->addDays(2)->addYear()->subDay()->toDateString()],
            [$worker->contract_starts_at->toDateString(), $worker->contractEndsAt()->toDateString()]);
        $this->get(route('vdr.batches.letter', [$batch, 'contract']))->assertOk()
            ->assertSee(['Contract for the placement of outsourced workers', 'Mmiit Resources', 'Agus Alwi', 'Budi Santoso', 'The dates are planned'])->assertDontSee('Dedi Riyadi');

        // The handover date starts the year; the workers join Labour as outsource workers on the contract
        $page->assertSee('Next: Hand over')->call('startProgress', 'handover')->call('handOver')->assertHasNoErrors();
        $end = today()->addYear()->subDay();
        $worker->refresh();
        $this->assertSame([today()->toDateString(), $end->toDateString()], [$worker->contract_starts_at->toDateString(), $worker->contractEndsAt()->toDateString()]);
        $labour = Worker::where('contractor_id', $contractor->id)->orderBy('name')->get();
        $this->assertSame([['outsource', $end->toDateString()], ['outsource', $end->toDateString()]], $labour->map(fn ($worker) => [$worker->type, $worker->contract_expires_at->toDateString()])->all());
        $this->assertStringContainsString("On contract for 1 year, due back with CLAB by {$end->format('d M Y')}.", $batch->logs()->latest('id')->first()->remarks);
        // Each worker has their own contract row, as e-Salary reads it
        $this->assertSame(
            $labour->map(fn ($worker) => [$worker->id, $contractor->id, 12, today()->toDateString(), $end->toDateString()])->all(),
            WorkerContract::where('vdr_batch_id', $batch->id)->orderBy('worker_id')->get()
                ->map(fn ($contract) => [$contract->worker_id, $contract->contractor_id, $contract->period_months, $contract->starts_at->toDateString(), $contract->ends_at->toDateString()])->all());

        // Within 60 days of the end: due back to CLAB, on the batch, All VDRs' filter, Home and the worker's page
        $this->travel(11)->months();
        $this->assertSame([$batch->id], VdrBatch::dueBackToClab()->pluck('id')->all());
        Livewire::test(BatchShow::class, ['batch' => $batch])->assertSee('Workers due back to CLAB by '.$end->format('d M Y'));
        Livewire::withQueryParams(['due_back' => 1])->test(Index::class)->assertSee(['Due back to CLAB', 'Mmiit Resources']);
        $this->assertContains('1 VDR batch due back to CLAB', array_column(MenuAlerts::summary($staff), 'label'));
        Livewire::test(WorkerDetails::class, ['worker' => $labour[0]])->set('tab', 'employment')
            ->assertSee(['Due back to CLAB', $end->format('d M Y'), 'Outsource contracts', 'VDR batch '.$batch->batch_no, 'Current']);

        // A renewal's contract takes one of them past it: the batch waits for the other alone
        WorkerContract::startFor([$labour[0]], $contractor->id, $end->copy()->addDay(), 12, [], 'Nurul Nadia');
        Livewire::test(BatchShow::class, ['batch' => $batch->fresh()])->assertSee('1 outsourced worker still with Mmiit Resources on the contract.');

        // He runs away: nobody to wait for, until he is found and Hired again
        $dueBack = fn (): array => [VdrBatch::dueBackToClab()->count(), $labour[1]->fresh()->dueBackAt()?->toDateString()];
        $labour[1]->fresh()->changeSubstatus('Runaway', 'Left the site.', 'Nurul Nadia');
        $this->assertSame([0, null], $dueBack());
        $labour[1]->fresh()->changeSubstatus('Hired', 'Back at work.', 'Nurul Nadia');
        $this->assertSame([1, $end->toDateString()], $dueBack());

        // Once none of its workers is still with the contractor, nothing is due back
        Worker::whereKey($labour->modelKeys())->update(['status' => 'inactive']);
        $this->assertSame(0, VdrBatch::dueBackToClab()->count());

        // Nor of one moved away and back since: the contract, ended early or run out, was of an earlier stay
        Worker::whereKey($labour->modelKeys())->update(['status' => 'active']);
        $this->assertSame([1, $end->toDateString()], $dueBack());
        $labour[1]->employments()->sole()->update(['ended_at' => today()->subWeek()]);
        $labour[1]->employments()->create(['contractor_id' => $contractor->id, 'started_at' => today()]);
        $this->assertSame([0, null], $dueBack());
        $labour[1]->contracts()->sole()->update(['ended_at' => null]);
        $this->assertSame([0, null], $dueBack());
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

    public function test_the_list_finds_a_workorder_by_a_worker_or_batch_in_it(): void
    {
        $workorder = $this->workorder($this->contractor('Alam Bina Sdn. Bhd.'));
        $batch = $this->batch($workorder, [$this->biodata('Agus Alwi')], 'handed_over', ['receipt_no' => 'RCP778']);
        $workorder->update(['ack_no' => 'ACK5501']);
        $agus = $batch->workers()->sole();
        $labour = Worker::create(['name' => 'Agus Alwi', 'passport_no' => 'E9000001', 'nationality' => 'Indonesia', 'contractor_id' => $workorder->contractor_id, 'status' => 'active', 'substatus' => 'Hired']);
        $agus->update(['fwcms_ref' => 'BPA/FWCMS/77', 'worker_id' => $labour->id]);
        $this->batch($this->workorder($this->contractor('Bayu Timur Bhd.')), [$this->biodata('Budi Santoso')]);

        $page = Livewire::actingAs($this->staff())->test(Index::class);
        foreach ([strtolower($agus->passport_no), 'E 9000001', 'agus al', 'BPA/FWCMS/77', (string) $batch->batch_no, 'rcp778', 'ACK5501'] as $search) {
            $page->set('search', $search)->assertSee('Alam Bina Sdn. Bhd.')->assertDontSee('Bayu Timur Bhd.');
        }
        $page->set('search', $batch->batch_no.'x')->assertDontSee('Alam Bina Sdn. Bhd.');
    }

    public function test_a_worker_is_found_among_a_workorders_batches_by_passport_no_even_view_only(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 20);
        [$first, $second] = [$this->batch($workorder, [$this->biodata('Agus Alwi')]), $this->batch($workorder, [$this->biodata('Budi Santoso'), $this->biodata('Citra Dewi')], 'handed_over')];
        $elsewhere = $this->batch($this->workorder($this->contractor('Alam Bina Sdn. Bhd.')), [$this->biodata('Dedi Wijaya')])->workers()->sole();
        $budi = $second->workers()->firstWhere('name', 'Budi Santoso');
        $labour = Worker::create(['name' => 'Budi Santoso', 'passport_no' => 'E9000001', 'nationality' => 'Indonesia', 'contractor_id' => $workorder->contractor_id, 'status' => 'active', 'substatus' => 'Hired']);
        $budi->update(['worker_id' => $labour->id]);

        $page = Livewire::actingAs(User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['vdr']]))
            ->test(WorkorderShow::class, ['workorder' => $workorder])->assertDontSee('Worker here');
        $found = fn () => $page->instance()->found['workers']->pluck('name')->all();

        // The passport no. they were applied for with, then the one they have now in Labour, or a name
        foreach ([strtolower($budi->passport_no), 'e 9000001', 'budi'] as $search) {
            $page->set('workerSearch', $search)->assertSeeInOrder(['Budi Santoso', $budi->passport_no.', now E9000001', (string) $second->batch_no, 'Handed over', 'Worker here']);
            $this->assertSame(['Budi Santoso'], $found());
        }
        $page->set('workerSearch', 'agus')->assertSeeInOrder(['Agus Alwi', (string) $first->batch_no, 'Draft', 'Worker here']);
        $page->set('workerSearch', 'C00');
        $this->assertCount(3, $found());

        // Of this workorder only, and not for a letter or two
        $page->set('workerSearch', $elsewhere->passport_no)->assertSee('No worker in these batches')->assertDontSee('Worker here');
        $page->set('workerSearch', 'bu')->assertDontSee('Worker here')->assertDontSee('No worker in these batches');
    }

    public function test_a_draft_is_received_then_processed_which_sends_it_to_its_approvers_in_the_processors_name(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'));
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $assistant = $this->holding('operation_assistant', 'Faizal Rahim');
        $hou = $this->holding('hou_operation', 'Lim Siew Peng');
        $this->holding('finance', 'Chong Mei Ling');
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $page = fn (User $user, VdrBatch $batch) => Livewire::actingAs($user)->test(BatchShow::class, ['batch' => $batch->fresh()]);

        // Not without workers, nor once the quota has expired
        $empty = $this->batch($workorder, []);
        $page($operation, $empty)->assertSee('Add at least one worker first.')->call('startTick')->assertStatus(400);
        $expired = $this->batch($this->workorder($this->contractor('Tiang Utama Bhd.'), expiresAt: today()->subDay()->toDateString()), [$this->biodata('Agus Alwi')]);
        $page($operation, $expired)->call('markReceived')->assertHasNoErrors();
        $this->assertSame(['draft', 'draft'], [$empty->fresh()->status, $expired->fresh()->status]);

        // Received: on record by whom and when, its workers no longer change, and whoever ticks Processed is told
        $batch = $this->batch($workorder, [$this->biodata('Budi Santoso')]);
        $page($assistant, $batch)->assertSee('Aida Kamaruddin can mark it as received')->assertDontSee('Mark as received')->call('markReceived')->assertForbidden();
        $openElsewhere = $page($operation, $batch);
        $page($operation, $batch)->assertSee('Mark as received')->call('startTick')->call('markReceived');
        $batch->refresh();
        $this->assertSame(['received', 'Received', 'Aida Kamaruddin', $operation->id, false, null], [$batch->status, $batch->stageLabel(), $batch->received_by, $batch->received_by_id, $batch->canChangeWorkers(), $batch->person_in_charge]);
        $this->assertTrue($batch->received_at->isToday());
        $this->assertSame("Batch {$batch->batch_no} is waiting for you: Processed by Operation Assistant", $assistant->unreadNotifications()->sole()->data['title']);
        $this->assertSame([0, 0], [$operation->notifications()->count(), ApprovalRequest::count()]);

        // Received again from a page left open: nothing changes, and it says so
        $openElsewhere->call('markReceived')->assertDispatched('toast-show', fn (string $event, array $params) => str_contains($params['slots']['text'], 'is “Received” now.'));
        $this->assertSame(1, $batch->logs()->where('remarks', 'Received by Operation.')->count());

        // Processed: whoever ticks it is its person in charge, and asks for the approval
        $page($operation, $batch)->assertSee('Pending: Processed by Operation Assistant')->call('markProcessed')->assertForbidden();
        $page($assistant, $batch)->assertSee('Your step: Processed by Operation Assistant')->call('markProcessed');
        $batch->refresh();
        $request = $batch->approvalRequest;
        $this->assertSame(['in_approval', 'Pending HOU Operation', 'Faizal Rahim', 'Faizal Rahim'], [$batch->status, $batch->stageLabel(), $batch->processed_by, $batch->person_in_charge]);
        $this->assertSame(['pending', 1, $assistant->id, ['Verified by HOU Operation', 'Verified by Finance', 'Approved by CEO']],
            [$request->status, $request->round, $request->requested_by, $request->steps->pluck('name')->all()]);
        $this->assertSame([ApprovalRequested::class, 0, 0], [$hou->notifications()->sole()->type, $ceo->notifications()->count(), $assistant->unreadNotifications()->count()]);
        $this->assertSame([['Processed by Operation Assistant. Sent for approval.', 'Faizal Rahim'], ['Received by Operation.', 'Aida Kamaruddin']],
            $batch->logs()->get()->map(fn (VdrLog $log) => [$log->remarks, $log->attend_by])->all());
    }

    public function test_the_approvers_decide_in_order_in_their_notifications_and_the_last_approves_the_batch(): void
    {
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $assistant = $this->holding('operation_assistant', 'Faizal Rahim');
        $hou = $this->holding('hou_operation', 'Lim Siew Peng');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $batch = $this->batch($this->workorder($this->contractor('Mmiit Resources')), [$this->biodata('Budi Santoso')]);
        $request = $this->processed($batch, $operation, $assistant);
        $this->assertSame(0, ApprovalRequest::visibleTo($ceo)->count());

        Livewire::actingAs($hou)->test(Notifications::class)->set('tab', 'approvals')->call('showRequest', $request->id)
            ->assertSee('Mmiit Resources')->assertSeeInOrder(['Received', 'Aida Kamaruddin', 'Processed', 'Faizal Rahim'])
            ->set('decisionNote', 'Checked against the quota.')->call('approve')->assertHasNoErrors();
        $this->assertSame('Pending Finance', $batch->fresh()->stageLabel());
        $this->assertNull($request->fresh()->approve($finance));
        $this->assertNull($request->fresh()->approve($ceo));

        $batch->refresh();
        $this->assertSame(['approved', 'approved'], [$batch->status, $request->fresh()->status]);
        $this->assertSame(['Approved by CEO.', 'Verified by Finance.', 'Verified by HOU Operation. Checked against the quota.'], $batch->logs()->limit(3)->pluck('remarks')->all());
        // Whoever processed it hears from the request; the rest of Operation from the batch
        $this->assertSame(ApprovalDecided::class, $assistant->unreadNotifications()->sole()->type);
        $this->assertSame("Batch {$batch->batch_no} approved", $operation->unreadNotifications()->sole()->data['title']);

        Livewire::actingAs($operation)->withQueryParams(['tab' => 'approval'])->test(BatchShow::class, ['batch' => $batch])
            ->assertSeeInOrder(['Received by Operation', 'Aida Kamaruddin', 'Processed by Operation Assistant', 'Faizal Rahim',
                '1. Verified by HOU Operation', 'Lim Siew Peng', 'Checked against the quota.', '2. Verified by Finance', 'Chong Mei Ling', '3. Approved by CEO', 'Datuk Hamid']);
    }

    public function test_the_last_step_of_the_setup_approves_the_batch_whoever_holds_it(): void
    {
        [$operation, $assistant, $hou] = [$this->holding('operation', 'Aida Kamaruddin'), $this->holding('operation_assistant', 'Faizal Rahim'), $this->holding('hou_operation', 'Lim Siew Peng')];
        ApprovalFlow::ofType('vdr_batch')->steps()->where('legacy_key', '!=', 'hou_verified')->update(['retired_at' => now()]);
        $batch = $this->batch($this->workorder($this->contractor('Mmiit Resources')), [$this->biodata('Budi Santoso')]);

        $this->assertNull($this->processed($batch, $operation, $assistant)->approve($hou));

        $this->assertSame('approved', $batch->fresh()->status);
    }

    public function test_a_batchs_approval_entries_are_named_after_it_link_to_it_and_are_listed_with_it(): void
    {
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $assistant = $this->holding('operation_assistant', 'Faizal Rahim');
        $hou = $this->holding('hou_operation', 'Lim Siew Peng');
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN, 'modules' => null]);
        $batch = $this->batch($this->workorder($this->contractor('Mmiit Resources')), [$this->biodata('Budi Santoso')]);
        $other = $this->batch($this->workorder($this->contractor('Mega Bina Sdn. Bhd.')), [$this->biodata('Agus Alwi')]);

        foreach ([[$operation, fn () => $batch->markReceived($operation)], [$operation, fn () => $other->markReceived($operation)],
            [$assistant, fn () => $batch->markProcessed($assistant)],
            [$hou, fn () => $batch->fresh()->approvalRequest->returnForCorrection($hou, 'The IC copy is missing.')]] as [$user, $act]) {
            $this->actingAs($user);
            $act();
        }

        // Its request, steps and tracking log are named after the batch, in VDR, and link to it
        $no = $batch->batch_no;
        $parts = ActivityLog::where('parent_type', 'vdr_batch')->where('parent_id', $batch->id)->get();
        $this->assertEqualsCanonicalizing(["VDR batch {$no} · approval request", "VDR batch {$no} · Verified by HOU Operation", "VDR batch {$no} · tracking log"],
            $parts->pluck('subject_name')->unique()->values()->all());
        $this->assertSame(['vdr'], $parts->pluck('module')->unique()->all());
        $this->assertSame(array_fill(0, $parts->count(), route('vdr.batches.show', $batch)), array_values(ActivityLog::pagesFor($parts)));

        // Who ticked each is written as their name, once
        $ticks = ActivityLog::where('subject_type', 'vdr_batch')->where('subject_id', $batch->id)->where('action', 'updated')->oldest('id')->get();
        $this->assertSame([null, 'Aida Kamaruddin'], $ticks[0]->fields['received_by']);
        $this->assertSame([], array_intersect(['received_by_id', 'processed_by_id'], array_merge(...$ticks->map(fn (ActivityLog $log) => array_keys($log->fields))->all())));
        $returned = $parts->where('subject_name', "VDR batch {$no} · approval request")->where('action', 'updated')->last();
        $this->assertSame([['pending', 'returned'], [null, 'Lim Siew Peng']], [$returned->fields['status'], $returned->fields['decided_by_name']]);

        // All entries on the batch: its own and its parts', not the other batch's
        $ownAndParts = ActivityLog::where(fn ($q) => $q->where('subject_type', 'vdr_batch')->where('subject_id', $batch->id))
            ->orWhere(fn ($q) => $q->where('parent_type', 'vdr_batch')->where('parent_id', $batch->id))->count();
        $page = Livewire::actingAs($admin)->test(ActivityLogs::class)->call('view', $returned->id)
            ->assertSee(e(route('activity-logs', ['about' => "vdr_batch:{$batch->id}"])), false)->assertSee("All entries on VDR batch {$no}")
            ->set('about', "vdr_batch:{$batch->id}")->assertSee("All entries on VDR batch {$no}, and on its approval request")
            ->assertDontSee("VDR batch {$other->batch_no} ·");
        $this->assertSame($ownAndParts, $page->instance()->logs->total());
        $page->call('clearFilters')->assertSet('about', '');
    }

    public function test_a_batch_returned_for_correction_is_a_draft_with_neither_ticked_until_it_is_received_and_processed_again(): void
    {
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $assistant = $this->holding('operation_assistant', 'Faizal Rahim');
        [$hou, $finance] = [$this->holding('hou_operation', 'Lim Siew Peng'), $this->holding('finance', 'Chong Mei Ling')];
        $batch = $this->batch($this->workorder($this->contractor('Mmiit Resources')), [$this->biodata('Budi Santoso')]);
        $request = $this->processed($batch, $operation, $assistant);
        $request->approve($hou);

        Livewire::actingAs($finance)->test(Notifications::class)->set('tab', 'approvals')->call('showRequest', $request->id)
            ->call('returnForCorrection')->assertHasErrors('decisionNote')
            ->set('decisionNote', "The sender's IC copy is missing.")->call('returnForCorrection')->assertHasNoErrors();

        $batch->refresh();
        $this->assertSame(['draft', null, null, 'Faizal Rahim', true], [$batch->status, $batch->received_at, $batch->processed_by, $batch->person_in_charge, $batch->canChangeWorkers()]);
        $this->assertSame("Returned by Finance: The sender's IC copy is missing.", $batch->logs()->value('remarks'));
        $this->assertStringEndsWith('It is a draft again: put it right, then tick Received and Processed again.', $operation->notifications()->latest()->first()->data['text']);
        $this->assertSame(ApprovalDecided::class, $assistant->unreadNotifications()->sole()->type);
        Livewire::actingAs($operation)->test(BatchShow::class, ['batch' => $batch])
            ->assertSee('Returned for correction by Chong Mei Ling')->assertSee("The sender's IC copy is missing.")->assertSee('Mark as received')->assertSee('Add worker');

        // Both ticked again: a new round, from the first step
        $second = $this->processed($batch, $operation, $assistant);
        $this->assertSame([2, 'pending', 'Pending HOU Operation', 'returned'], [$second->round, $second->status, $batch->fresh()->stageLabel(), $request->fresh()->status]);
        $this->assertSame('Processed by Operation Assistant. Sent for approval again (round 2).', $batch->logs()->value('remarks'));
    }

    public function test_whoever_processed_a_batch_can_take_it_back_to_change_it_before_it_is_approved(): void
    {
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $assistant = $this->holding('operation_assistant', 'Faizal Rahim');
        $hou = $this->holding('hou_operation', 'Lim Siew Peng');
        $batch = $this->batch($this->workorder($this->contractor('Mmiit Resources')), [$this->biodata('Budi Santoso')]);
        $request = $this->processed($batch, $operation, $assistant);

        Livewire::actingAs($operation)->test(BatchShow::class, ['batch' => $batch->fresh()])->assertDontSee('Take back to draft')->call('takeBack')->assertForbidden();
        Livewire::actingAs($assistant)->test(BatchShow::class, ['batch' => $batch->fresh()])->assertSee('Take back to draft')->call('startTakeBack')->call('takeBack')->assertHasNoErrors();

        $batch->refresh();
        $this->assertSame(['draft', null, 'taken_back', 'Taken back to draft, to change it.'], [$batch->status, $batch->processed_at, $request->fresh()->status, $batch->logs()->value('remarks')]);
        $this->assertStringStartsWith('It was taken back by Faizal Rahim', (string) $request->fresh()->approve($hou));
    }

    public function test_a_received_batch_is_sent_back_to_draft_with_a_reason_by_those_who_tick_it(): void
    {
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $assistant = $this->holding('operation_assistant', 'Faizal Rahim');
        $batch = $this->batch($this->workorder($this->contractor('Mmiit Resources')), [$this->biodata('Budi Santoso')]);
        $batch->markReceived($operation);

        Livewire::actingAs($this->staff())->test(BatchShow::class, ['batch' => $batch])->assertDontSee('Send back to draft')
            ->set('sendBackReason', 'Not mine to send.')->call('sendBack')->assertForbidden();
        Livewire::actingAs($assistant)->test(BatchShow::class, ['batch' => $batch])->call('startSendBack')->call('sendBack')->assertHasErrors('sendBackReason')
            ->set('sendBackReason', 'Two passport copies are not clear.')->call('sendBack')->assertHasNoErrors()->assertSee('Sent back to draft by Faizal Rahim');

        $batch->refresh();
        $this->assertSame(['draft', null, 'Two passport copies are not clear.', 0], [$batch->status, $batch->received_at, $batch->sent_back_reason, ApprovalRequest::count()]);
        $this->assertSame("Batch {$batch->batch_no} sent back to draft", $operation->unreadNotifications()->sole()->data['title']);

        // Received again: what was wrong is put right
        $this->assertNull($batch->markReceived($operation));
        $this->assertSame(['received', null, 0], [$batch->fresh()->status, $batch->fresh()->sent_back_reason, $operation->unreadNotifications()->count()]);
    }

    public function test_a_batch_is_returned_never_rejected_on_its_own_or_among_several(): void
    {
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        [$operation, $assistant, $hou, $finance] = [$this->holding('operation', 'Aida Kamaruddin'), $this->holding('operation_assistant', 'Faizal Rahim'), $this->holding('hou_operation', 'Lim Siew Peng'), $this->holding('finance', 'Chong Mei Ling')];
        $batch = $this->batch($this->workorder($this->contractor('Mmiit Resources')), [$this->biodata('Budi Santoso')]);
        $request = $this->processed($batch, $operation, $assistant);
        $request->approve($hou);
        $request->fresh()->approve($finance);

        Livewire::actingAs($ceo)->test(Notifications::class)->call('showRequest', $request->id)
            ->assertDontSeeHtml('wire:click="reject"')->assertSee('Return')->set('decisionNote', 'No.')->call('reject')->assertForbidden();
        $page = Livewire::actingAs($ceo)->test(Notifications::class)->set('selected', [(string) $request->id])->call('startBulk', 'reject')
            ->assertSee('Can only be returned for correction, so it stays ticked')
            ->set('bulkNote', 'No.')->call('decideSelected');

        $this->assertSame(['pending', 'in_approval'], [$request->fresh()->status, $batch->fresh()->status]);
        $page->assertSet('selected', [(string) $request->id]);
    }

    public function test_nothing_is_ticked_or_approved_once_the_quota_has_expired_but_it_can_be_returned(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'));
        [$operation, $assistant, $hou] = [$this->holding('operation', 'Aida Kamaruddin'), $this->holding('operation_assistant', 'Faizal Rahim'), $this->holding('hou_operation', 'Lim Siew Peng')];
        $batch = $this->batch($workorder, [$this->biodata('Budi Santoso')]);
        $request = $this->processed($batch, $operation, $assistant);
        $received = $this->batch($workorder, [$this->biodata('Agus Alwi')]);
        $received->markReceived($operation);
        $workorder->quota->update(['expires_at' => today()->subDay()]);

        $this->assertStringStartsWith('The quota approval expired on', (string) $received->fresh()->markProcessed($assistant));
        Livewire::actingAs($hou)->test(Notifications::class)->set('tab', 'approvals')->call('showRequest', $request->id)->call('approve')->assertHasErrors('decisionNote');
        $this->assertSame(['received', 'in_approval'], [$received->fresh()->status, $batch->fresh()->status]);

        $this->assertNull($request->fresh()->returnForCorrection($hou, 'Apply for an extension first.'));
        $this->assertSame('draft', $batch->fresh()->status);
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

    public function test_staff_are_shown_the_batches_waiting_for_their_tick_and_approvers_those_waiting_for_their_decision(): void
    {
        [$operation, $assistant, $hou] = [$this->holding('operation', 'Aida Kamaruddin'), $this->holding('operation_assistant', 'Faizal Rahim'), $this->holding('hou_operation', 'Lim Siew Peng')];
        $batch = fn (string $contractor, array $workers) => $this->batch($this->workorder($this->contractor($contractor)), $workers);
        $draft = $batch('Alam Bina Sdn. Bhd.', [$this->biodata('Agus Alwi')]);
        $batch('Bayu Timur Bhd.', []); // nothing to receive yet
        $received = $batch('Cahaya Kota Bhd.', [$this->biodata('Dedi Riyadi')]);
        $received->markReceived($operation);
        $sent = $batch('Damai Jaya Bhd.', [$this->biodata('Eko Wijaya')]);
        $this->processed($sent, $operation, $assistant);

        $this->assertSame('1 VDR batch waiting for you', MenuAlerts::summary($operation)[0]['label']);
        $list = Livewire::actingAs($operation)->test(Index::class)
            ->assertSee('1 batch waiting for you')->assertSee("To be received: {$draft->batch_no}.")->assertDontSee('waiting for your decision')
            ->call('showWaiting')
            ->assertSee('Alam Bina Sdn. Bhd.')->assertDontSee('Bayu Timur Bhd.')->assertDontSee('Cahaya Kota Bhd.')->assertDontSee('Damai Jaya Bhd.');
        Livewire::actingAs($assistant)->test(Index::class)->assertSee("To be processed: {$received->batch_no}.");

        // An approver decides in Notifications: the list only points there
        $this->assertSame(['1 request to approve'], array_column(MenuAlerts::summary($hou), 'label'));
        Livewire::actingAs($hou)->test(Index::class)->assertDontSee('waiting for you<', false)
            ->assertSee('1 batch waiting for your decision')->assertSee("{$sent->batch_no}. You decide it in your notifications.")->assertSee('Pending HOU Operation');

        // Waiting for you and Due back to CLAB are in the Filters popover, counted on its button
        $this->actingAs($operation);
        $this->assertSame(1, $list->instance()->advancedFilterCount());
        $this->assertSame(2, $list->set('dueBack', true)->instance()->advancedFilterCount());

        // Super Admin can tick either
        $this->assertSame(2, VdrBatch::waitingFor(User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]))->count());
    }

    public function test_taking_someone_off_the_processed_list_takes_the_tick_away_and_only_the_lists_members_are_told_it_waits(): void
    {
        $assistant = $this->holding('operation_assistant', 'Faizal Rahim');
        $notOnTheList = User::factory()->create(['name' => 'Joko Susilo', 'role' => User::ROLE_STAFF]);
        $viewOnly = $this->onStatusList(User::factory()->create(['name' => 'Eko Wijaya', 'role' => User::ROLE_STAFF, 'view_only_modules' => ['vdr']]), 'vdr.processed');
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $admin = User::factory()->create(['name' => 'Redzuan', 'role' => User::ROLE_SUPER_ADMIN, 'modules' => null]);
        $batch = $this->batch($this->workorder($this->contractor('Mmiit Resources')), [$this->biodata('Agus Alwi')]);
        $batch->markReceived($operation);

        // Told it waits: the list's members who may change VDR, not others in the position
        $this->assertSame([1, 0, 0], [$assistant->unreadNotifications()->count(), $notOnTheList->unreadNotifications()->count(), $viewOnly->unreadNotifications()->count()]);
        $page = fn (User $user) => Livewire::actingAs($user)->test(BatchShow::class, ['batch' => $batch->fresh()]);
        $page($assistant)->assertSee('Your step: Processed by Operation Assistant')->assertSeeHtml('wire:click="startTick"');
        $page($notOnTheList)->assertSee('Pending: Processed by Operation Assistant')->assertSee('Faizal Rahim can mark it as processed.')->assertDontSeeHtml('wire:click="startTick"')
            ->call('markProcessed')->assertForbidden();
        $page($viewOnly)->call('markProcessed')->assertForbidden();

        // Off the list: no tick, and no one left on it who may change VDR (Eko only views it), so only a Super Admin can
        Livewire::actingAs($admin)->test(StatusListsPage::class)->call('remove', 'vdr.processed', $assistant->id);
        $page($assistant)->assertDontSee('Your step')->assertDontSeeHtml('wire:click="startTick"')
            ->assertSee('No one on the Processed by Operation Assistant list can mark it as processed.')->call('markProcessed')->assertForbidden();

        // Super Admins always can
        $page($admin)->call('markProcessed')->assertHasNoErrors();
        $this->assertSame(['in_approval', 'Redzuan'], [$batch->fresh()->status, $batch->fresh()->person_in_charge]);
    }

    public function test_the_switch_over_puts_each_earlier_batch_where_it_was_with_its_rounds(): void
    {
        $this->withOldApprovalColumns();
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 20);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $assistant = $this->holding('operation_assistant', 'Faizal Rahim');
        [$hou, $finance] = [$this->holding('hou_operation', 'Lim Siew Peng'), $this->holding('finance', 'Chong Mei Ling')];
        $hou->forceFill(['position' => 'hou_operation'])->save();
        $finance->forceFill(['position' => 'finance'])->save();
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        ApprovalFlow::ofType('vdr_batch')->steps()->update(['approver_id' => null]);

        // As they were before: five steps on the batch, by round, with a request from 22 Dec 2026 on
        $people = ['received' => $operation, 'processed' => $assistant, 'hou_verified' => $hou, 'finance_verified' => $finance, 'ceo_approved' => $ceo];
        $at = fn (int $hours) => now()->startOfDay()->subDays(5)->addHours($hours)->toDateTimeString();
        $past = [1, 'returned', 'hou_verified'];
        $before = [
            'at Received' => ['in_approval', 'received', [[1, null, 'received']], [['in_progress', 1]]],
            'at Processed' => ['in_approval', 'processed', [[1, null, 'processed']], [['in_progress', 1]]],
            'at HOU Operation' => ['in_approval', 'hou_verified', [[1, null, 'hou_verified']], [['in_progress', 1]]],
            'at Finance, returned once' => ['in_approval', 'finance_verified', [$past, [2, null, 'finance_verified']], [['in_progress', 2]]],
            'at the CEO' => ['in_approval', 'ceo_approved', [[1, null, 'ceo_approved']], [['pending', 1]]],
            'rejected by the CEO' => ['draft', null, [[1, 'returned', 'ceo_approved']], [['rejected', 1]]],
            'returned at Received' => ['draft', null, [[1, 'returned', 'received']], [['returned', 1]]],
            'approved' => ['submitted', null, [[1, 'done', 'ceo_approved']], [['approved', 1]]],
            'approved with no request' => ['approved', null, [[1, 'done', 'ceo_approved']], []],
            'never sent' => ['draft', null, [], []],
        ];
        $batches = collect($before)->map(function (array $was, string $which) use ($workorder, $people, $at, $operation, $ceo): VdrBatch {
            [$status, $step, $rounds, $requests] = $was;
            $batch = $this->batch($workorder, [$this->biodata("Worker {$which}")], $status, ['approval_step' => $step, 'approval_round' => count($rounds), 'sent_by_id' => $rounds ? $operation->id : null]);
            foreach ($rounds as [$round, $outcome, $last]) {
                foreach (array_keys($people) as $i => $key) {
                    if ($key === $last && $outcome === null) {
                        break;
                    }
                    DB::table('vdr_approval_steps')->insert(['vdr_batch_id' => $batch->id, 'round' => $round, 'step' => $key, 'outcome' => $key === $last ? $outcome : 'done', 'user_id' => $people[$key]->id, 'by_name' => $people[$key]->name,
                        'comment' => $key === $last && $outcome === 'returned' ? 'Not complete.' : null, 'acted_at' => $at($round * 10 + $i)]);
                    if ($key === $last) {
                        break;
                    }
                }
            }
            foreach ($requests as [$requestStatus, $round]) {
                $decided = in_array($requestStatus, ['approved', 'rejected', 'returned'], true);
                DB::table('approval_requests')->insert(['subject_type' => 'vdr_batch', 'subject_id' => $batch->id, 'round' => $round, 'requested_by' => $operation->id, 'requested_by_name' => $operation->name,
                    'requested_at' => $at($round * 10), 'reached_ceo_at' => in_array($requestStatus, ['pending', 'approved', 'rejected'], true) ? $at($round * 10 + 3) : null, 'status' => $requestStatus,
                    'decided_by' => $decided ? $ceo->id : null, 'decided_by_name' => $decided ? $ceo->name : null, 'decided_at' => $decided ? $at($round * 10 + 4) : null]);
            }

            return $batch;
        });
        $migration = include database_path('migrations/2026_12_24_133139_switch_vdr_batches_to_approval_rounds.php');
        $standing = fn (): array => $batches->map(function (VdrBatch $batch): array {
            $batch = $batch->fresh();

            return [$batch->stageLabel(), $batch->received_by, $batch->processed_by, $batch->approvalRequests->map(fn (ApprovalRequest $request) => $request->status.': '
                .$request->steps->map(fn (ApprovalRequestStep $step) => $request->standingOf($step)[0])->implode(', '))->all()];
        })->all();

        $migration->up();
        $migration->up(); // again: nothing more

        $this->assertSame([
            'at Received' => ['Draft', null, null, ['taken_back: Not reached, Not reached, Not reached']],
            'at Processed' => ['Received', 'Aida Kamaruddin', null, ['taken_back: Not reached, Not reached, Not reached']],
            'at HOU Operation' => ['Pending HOU Operation', 'Aida Kamaruddin', 'Faizal Rahim', ['pending: Waiting, Not reached, Not reached']],
            'at Finance, returned once' => ['Pending Finance', 'Aida Kamaruddin', 'Faizal Rahim', ['returned: Returned, Not reached, Not reached', 'pending: Approved, Waiting, Not reached']],
            'at the CEO' => ['Pending CEO', 'Aida Kamaruddin', 'Faizal Rahim', ['pending: Approved, Approved, Waiting']],
            'rejected by the CEO' => ['Draft', null, null, ['returned: Approved, Approved, Returned']],
            'returned at Received' => ['Draft', null, null, ['returned: Not reached, Not reached, Not reached']],
            'approved' => ['Submitted to FWCMS', 'Aida Kamaruddin', 'Faizal Rahim', ['approved: Approved, Approved, Approved']],
            'approved with no request' => ['Approved', 'Aida Kamaruddin', 'Faizal Rahim', ['approved: Approved, Approved, Approved']],
            'never sent' => ['Draft', null, null, []],
        ], $standing());

        // Its steps are approved by whoever did them; those with something waiting are told, and Operation what to tick
        $this->assertSame([$hou->id, $finance->id, $ceo->id], ApprovalFlow::ofType('vdr_batch')->steps->pluck('approver_id')->all());
        $this->assertSame([1, 1], [$hou->unreadNotifications()->where('type', ApprovalRequested::class)->count(), $finance->unreadNotifications()->where('type', ApprovalRequested::class)->count()]);
        $alert = $operation->unreadNotifications()->sole()->data['text'];
        $this->assertStringContainsString("To be received (drafts again): {$batches['at Received']->batch_no}. To be processed: {$batches['at Processed']->batch_no}.", $alert);

        // And back: each waits where it did, with its history as it was
        $rows = fn () => DB::table('vdr_approval_steps')->count();
        $kept = $rows();
        $migration->down();
        $this->assertSame([
            'at Received' => ['in_approval', 'received'], 'at Processed' => ['in_approval', 'processed'], 'at HOU Operation' => ['in_approval', 'hou_verified'],
            'at Finance, returned once' => ['in_approval', 'finance_verified'], 'at the CEO' => ['in_approval', 'ceo_approved'], 'rejected by the CEO' => ['draft', null],
            'returned at Received' => ['draft', null], 'approved' => ['submitted', null], 'approved with no request' => ['approved', null], 'never sent' => ['draft', null],
        ], $batches->map(fn (VdrBatch $batch) => [$batch->fresh()->status, $batch->fresh()->approval_step])->all());
        $this->assertSame([$kept, 0, 4, 1, 1], [$rows(), ApprovalRequestStep::count(), ApprovalRequest::where('status', 'in_progress')->count(), ApprovalRequest::where('status', 'pending')->count(), ApprovalRequest::where('status', 'rejected')->count()]);

        // Forward once more, and what waits carries on from there
        $migration->up();
        $this->assertNull($batches['at HOU Operation']->fresh()->approvalRequest->approve($hou));
        $this->assertNull($batches['at Processed']->fresh()->markProcessed($assistant));
        $this->assertSame(['Pending Finance', 'Pending HOU Operation', 2], [$batches['at HOU Operation']->fresh()->stageLabel(), $batches['at Processed']->fresh()->stageLabel(), $batches['at Processed']->fresh()->approvalRequest->round]);
    }

    /** @return array{0: VdrBatch, 1: User, 2: User} $batch received by Aida, processed by Raju and rejected by HOU Operation, with who did the first two */
    private function rejected(VdrBatch $batch): array
    {
        ApprovalFlow::ofType('vdr_batch')->update(['can_reject' => true]);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $assistant = $this->holding('operation_assistant', 'Raju Pillai');
        $hou = $this->holding('hou_operation', 'Lim Siew Peng');
        $request = $this->processed($batch, $operation, $assistant);
        Livewire::actingAs($hou)->test(Notifications::class)->call('showRequest', $request->id)
            ->set('decisionNote', 'The project was cancelled')->call('reject')->assertHasNoErrors();

        return [$batch->fresh(), $operation, $assistant];
    }

    public function test_a_batch_rejected_in_approval_keeps_its_places_until_whoever_sent_it_closes_it_off_and_gives_them_back(): void
    {
        $contractor = $this->contractor('Mmiit Resources');
        $workorder = $this->workorder($contractor, approved: 5);
        $workers = [$this->biodata('Agus Alwi'), $this->biodata('Budi Santoso', 'own'), $this->biodata('Dedi Riyadi')];
        $batch = $this->batch($workorder, $workers);
        $later = $this->batch($workorder, [$this->biodata('Joko Susilo')]);
        [$batch, $operation, $assistant] = $this->rejected($batch);
        $figures = fn (): array => [
            $workorder->fresh()->quotaUsed(), $workorder->fresh()->loadCount('workers')->quotaLeft(), VdrWorkorder::openPlacesLeft(),
            $workorder->quota->fresh()->used(), VdrQuota::ofKind('client')->withUsed()->sole()->balance(), VdrQuota::openByKind()['client']['places'],
            $later->fresh()->quotaSnapshot()['before'], array_values($workorder->fresh()->quotaLeftAfterEachBatch()),
            count(array_filter($workers, fn (array $worker): bool => VdrBatchWorker::passportProblem($worker['passport_no']) === null)),
        ];

        // Rejected, it isn't over yet: its places are used and its workers held, and only whoever sent it closes it off
        $this->assertSame(['approval_rejected', 'Rejected: to close off', false, 0], [$batch->status, $batch->stageLabel(), $batch->canClose(), VdrBatch::closeOffEnded()]);
        $this->assertSame([4, 1, 1, 4, 1, 1, 3, [2, 1], 0], $figures());
        $this->assertSame([1, 0], [VdrBatch::waitingFor($assistant)->whereKey($batch->id)->count(), VdrBatch::waitingFor($operation)->whereKey($batch->id)->count()]);
        $this->assertContains('1 VDR batch waiting for you', array_column(MenuAlerts::summary($assistant), 'label'));
        Livewire::actingAs($assistant)->test(Index::class)->assertSee("Rejected, to close off: {$batch->batch_no}.");
        Livewire::actingAs($operation)->test(BatchShow::class, ['batch' => $batch])
            ->assertSee(['Rejected in approval by Lim Siew Peng', 'Reason: The project was cancelled.', 'Raju Pillai chooses what to undo'])->call('startCloseOff')->assertForbidden();

        Livewire::actingAs($assistant)->test(BatchShow::class, ['batch' => $batch])->call('startCloseOff')
            ->assertSet('undo', ['places'])->assertSee("3 places in workorder {$workorder->workorder_no} are free again, and its workers can be applied for in another batch.")
            ->call('closeOffRejection')->assertHasNoErrors()->assertSee(['Its quota places were given back.', '3 given back']);

        // Ended: the places are free in every count, and the batch still lists its workers
        $batch->refresh();
        $this->assertSame(['rejected_in_approval', 'Rejected in approval', true, 'Raju Pillai', 3], [$batch->status, $batch->stageLabel(), $batch->isDone(), $batch->places_released_by, $batch->workers()->count()]);
        $this->assertSame([1, 4, 4, 1, 4, 4, 0, [5, 4], 3], $figures());
        $this->assertTrue($batch->logs()->where('remarks', '3 quota places given back. Its workers can be applied for again.')->exists());
        $this->actingAs($operation)->get(route('vdr.workorders.show', $workorder))->assertSeeInOrder(['In 1 batch', (string) $batch->batch_no, 'Places given back', 'Rejected in approval'])->assertDontSee('In 2 batches');

        // Its workers go in another batch
        foreach ($workers as $worker) {
            $this->keyIn($later->fresh(), $worker, $operation)->call('submit')->assertHasNoErrors();
        }
        $this->assertSame([4, 1], [$later->workers()->count(), $workorder->fresh()->quotaLeft()]);
    }

    public function test_a_rejected_batch_keeps_its_places_when_not_given_back_and_others_close_it_off_once_its_requester_cant(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 5);
        [$batch, $operation, $assistant] = $this->rejected($this->batch($workorder, [$this->biodata('Agus Alwi'), $this->biodata('Budi Santoso')]));
        $viewer = User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['vdr']]);
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $can = fn (): array => array_map(fn (User $user) => $batch->fresh()->canCloseOff($user->fresh()), [$assistant, $operation, $viewer, $admin]);
        $this->assertSame([true, false, false, true], $can());

        // View only in VDR now, so they can't: whoever can change it does, and is reminded instead
        $assistant->update(['view_only_modules' => ['vdr']]);
        $this->assertSame([false, true, false, true], $can());
        $this->artisan('skim:alerts')->assertSuccessful();
        $reminders = fn (User $user) => $user->notifications()->where('data->key', "close-off:vdr_batch:{$batch->id}:".today()->toDateString())->count();
        $this->assertSame([0, 1, 0, 1], array_map($reminders, [$assistant, $operation, $viewer, $admin]));

        Livewire::actingAs($operation)->test(BatchShow::class, ['batch' => $batch])->call('startCloseOff')->set('undo', [])->call('closeOffRejection')
            ->assertSee('The workers in it still use their quota places.');
        $this->assertSame(['rejected_in_approval', null, 3], [$batch->fresh()->status, $batch->fresh()->places_released_at, $workorder->fresh()->quotaLeft()]);
        $this->assertSame("Closed off after its rejection in approval. Its workers keep their quota places, and can't be applied for in another batch.", $batch->fresh()->done_note);
        $this->assertSame("Agus Alwi has this passport no. already, in batch {$batch->batch_no}.", VdrBatchWorker::passportProblem($batch->workers()->firstWhere('name', 'Agus Alwi')->passport_no));
    }

    public function test_whoever_sent_a_rejected_batch_is_reminded_each_morning_until_it_is_closed_off(): void
    {
        [$batch, , $assistant] = $this->rejected($this->batch($this->workorder($this->contractor('Mmiit Resources')), [$this->biodata('Agus Alwi')]));
        $reminders = fn () => $assistant->notifications()->where('data->title', "Batch {$batch->batch_no} was rejected: to close off")->get();

        $this->artisan('skim:alerts')->assertSuccessful();
        $this->artisan('skim:alerts')->assertSuccessful();
        $this->assertSame([route('vdr.batches.show', $batch), 'Rejected by Lim Siew Peng on '.today()->format('d M Y').': The project was cancelled. Choose what to undo on its page, so it can be closed off.'],
            [$reminders()->sole()->data['url'], $reminders()->sole()->data['text']]);

        $this->travel(1)->days();
        $this->artisan('skim:alerts')->assertSuccessful();
        $this->assertCount(2, $reminders());

        $this->assertNull($batch->closeOffRejection($assistant, ['places']));
        $this->travel(1)->days();
        $this->artisan('skim:alerts')->assertSuccessful();
        $this->assertCount(2, $reminders());
    }

    public function test_a_workorder_has_the_places_both_its_quota_and_its_act_446_approval_allow(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 10);
        $workorder->act446Quota()->create(['approval_no' => 'JTKSM/446/26/01234', 'approved_count' => 6, 'approved_at' => today()->subMonth(), 'expires_at' => today()->addMonths(6)]);
        $this->batch($workorder, [$this->biodata('Agus Alwi'), $this->biodata('Budi Santoso'), $this->biodata('Dedi Riyadi'), $this->biodata('Joko Susilo')], 'submitted');

        $this->actingAs($this->staff())->get(route('vdr.workorders.show', $workorder))->assertOk()
            ->assertSee("Act 446 allows 6 of the quota's 10", false)
            ->assertSeeInOrder(['Places left', '2']);

        $draft = $this->batch($workorder, [$this->biodata('Eko Wijaya')]);
        $this->keyIn($draft, $this->biodata('Fajar Hidayat'))->assertSee('1 of 6 places left in the quota')->call('submit')->assertHasNoErrors();
        $this->keyIn($draft, $this->biodata('Hendra Saputra'))->call('submit')->assertHasErrors('form')->assertSee('The Act 446 approval is used up: all 6 workers it allows have been applied for.');
        $this->assertSame(6, $workorder->quotaUsed());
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
            ->set('entries', [$first => 'BPA/FWCMS/RDAW0000000001', $second => 'BPA/FWCMS/RDAW0000000001'])
            ->call('submit')
            ->assertHasErrors(['clabQuotaId' => 'in'])->assertHasNoErrors(["entries.{$first}", "entries.{$second}"]);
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

    public function test_the_workers_who_arrive_are_handed_over_into_labour_and_their_green_cards_complete_the_batch(): void
    {
        $contractor = $this->contractor('Mmiit Resources');
        $agusBiodata = [...$this->biodata('Agus Alwi'),
            'gender' => 'M', 'date_of_birth' => '1990-05-01', 'place_of_birth' => 'Medan', 'passport_issue_place' => 'Pematang Siantar',
            'passport_expires_at' => '2033-06-13', 'home_address' => 'Jl. Melati No. 7, RT.04/RW.017, Medan', 'next_of_kin_name' => 'Sri Alwi',
            'next_of_kin_relationship' => 'Wife', 'trade' => 'GW', 'salary' => 1700,
        ];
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

        // Two arrive, and Dedi does not turn up (PTM)
        $page->call('startProgress', 'arrival')->assertSet('progressIds', [])->call('recordArrival')->assertHasErrors('progressIds')->assertSee('Tick at least one worker.')
            ->set('progressIds', [(string) $agus, (string) $budi])->set('actionDate', today()->subDays(11)->toDateString())->call('recordArrival')->assertHasErrors('actionDate')
            ->set('actionDate', today()->subDays(3)->toDateString())->call('recordArrival')->assertHasNoErrors();
        $page->assertSee('1 still to arrive')->call('startPtm', $dedi)->assertSet('arrivalOutcome', 'ptm')->assertSet('progressIds', [(string) $dedi])->call('recordArrival')->assertHasNoErrors();
        $this->assertSame(['arrived', false], [$batch->fresh()->status, $batch->fresh()->isDone()]);
        $this->assertTrue($batch->workers()->find($dedi)->is_ptm);
        $this->assertSame(today()->subDays(3)->toDateString(), $batch->workers()->find($agus)->entry_date->toDateString());

        // Handed over: the two who came are the contractor's workers in Labour from today
        $page->call('startProgress', 'handover')->call('handOver')->assertHasNoErrors();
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
                $worker->next_of_kin_name, $worker->next_of_kin_relationship, implode(',', $worker->tradeCodes()), $worker->salary, $worker->recruiter?->name]);
        $this->assertSame(
            ['clab', 'Indonesia', 'KDN/21001/QB2610000', 'BPA/FWCMS/RDAW1000000001', '26CV0000001', today()->addMonths(3)->toDateString(), today()->subDays(12)->toDateString()],
            [$worker->biodata_type, $worker->source_country, $worker->quota_approval_no, $worker->fwcms_ref, $worker->cv_receipt_no, $worker->cv_expires_at->toDateString(), $worker->cv_fee_paid_at->toDateString()]);
        Livewire::test(WorkerDetails::class, ['worker' => $worker])
            ->assertSeeInOrder(['VDR application', $batch->workorder->workorder_no, (string) $batch->batch_no, 'CLAB', 'Indonesia', 'KDN/21001/QB2610000', 'BPA/FWCMS/RDAW1000000001', '26CV0000001'])
            ->assertSee(route('vdr.batches.show', $batch));

        // Submitted to JIM and paid for, then the PLKS of each, filled in with what Labour has already; their green cards complete the batch
        $page->call('startProgress', 'jim')->call('submitToJim')->assertHasNoErrors();
        $batch->workers()->whereNotNull('jim_submitted_at')->update(['plks_paid_at' => today()]);
        $labour[1]->update(['permit_no' => 'EP900516228180525F09', 'permit_expires_at' => today()->addMonths(11)]);
        $tooLate = Livewire::actingAs($staff)->test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'plks'])->assertSet("entries.{$budi}", 'EP900516228180525F09');
        Livewire::actingAs($staff)->test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'plks'])
            ->assertSee('Each permit no. must be different.')
            ->set('entries', [$agus => 'EP900516228180525F01', $budi => 'ep900516228180525f01'])->call('submit')->assertHasErrors(["entries.{$budi}" => 'distinct'])
            ->assertSet('permitExpiry', [$agus => today()->addYear()->subDay()->toDateString(), $budi => today()->addMonths(11)->toDateString()])
            ->set('entries', [$agus => 'EP900516228180525F01', $budi => 'EP900516228180525F02'])
            ->set("permitExpiry.{$agus}", today()->addYear()->addDay()->toDateString())
            ->call('submit')->assertHasErrors("permitExpiry.{$agus}")->assertSee('A work permit lasts a year: at most '.today()->addYear()->format('d M Y').'.')
            ->set("permitExpiry.{$agus}", today()->addYear()->subDay()->toDateString())
            ->call('submit')->assertHasNoErrors();
        $this->assertSame(['jim_received', null], [$batch->fresh()->status, $batch->fresh()->completed_at]);
        Livewire::actingAs($staff)->test(BatchShow::class, ['batch' => $batch->fresh()])->assertSee('Paid by the employer')->call('startProgress', 'green-card-payment')->assertSet('greenCardStep', 'employer')
            ->set('progressIds', [(string) $agus, (string) $budi])->call('recordGreenCards')->assertHasNoErrors()
            ->call('startProgress', 'green-card')->assertSet('greenCardStep', 'received')->set('progressIds', [(string) $agus, (string) $budi])->call('recordGreenCards')->assertHasNoErrors();
        $this->assertSame(['completed', today()->toDateString()], [$batch->fresh()->status, $batch->fresh()->completed_at->toDateString()]);
        $this->assertSame(['Nurul Nadia', 'Green cards received for 2 workers. Batch completed.'], [$batch->fresh()->done_by, $batch->fresh()->done_note]);
        $this->assertSame(['EP900516228180525F01', today()->addYear()->subDay()->toDateString()], [$labour[0]->fresh()->permit_no, $labour[0]->fresh()->permit_expires_at->toDateString()]);

        // The same form left open elsewhere, saved after it: nothing changes, and its user is told
        $tooLate->set('entries', [$agus => 'EP900516228180525F03', $budi => 'EP900516228180525F04'])->call('submit')->assertRedirect(route('vdr.batches.show', $batch));
        $this->assertStringStartsWith('Nothing saved: someone else has just changed the batch', session('toast'));
        $this->assertSame(['warning', 'EP900516228180525F01'], [session('toast_variant'), $labour[0]->fresh()->permit_no]);

        Livewire::actingAs($staff)->test(BatchShow::class, ['batch' => $batch->fresh()])->assertSeeInOrder(['Green cards received for 2 workers. Batch completed.', 'PLKS received from JIM for 2 workers.', 'Submitted to JIM on '.today()->format('d M Y').' for 2 workers.', 'Handed over to the contractor: 2 workers added to Labour.', 'Did not turn up (PTM): Dedi Riyadi.', '2 workers arrived on '.today()->subDays(3)->format('d M Y').': 2 of 3 so far, 1 still to arrive.', 'Calling Visa approved.']);
    }

    public function test_a_batch_none_of_whose_workers_turned_up_is_closed_and_their_places_stay_used(): void
    {
        $workorder = $this->workorder($this->contractor('Mmiit Resources'), approved: 5);
        $batch = $this->batch($workorder, [$this->biodata('Agus Alwi'), $this->biodata('Budi Santoso')], 'visa_approved', ['visa_approved_at' => today()->subWeek()]);

        Livewire::actingAs($this->staff())->test(BatchShow::class, ['batch' => $batch])
            ->call('startProgress', 'arrival')->set('arrivalOutcome', 'ptm')->set('progressIds', $batch->workers()->pluck('id')->map(fn ($id) => (string) $id)->all())
            ->assertSee('Nobody turned up')->call('recordArrival')->assertHasNoErrors();

        $batch->refresh();
        $this->assertSame(['closed', 'None of the workers turned up (PTM).'], [$batch->status, $batch->close_reason]);
        $this->assertSame(['Nurul Nadia', 'Did not turn up (PTM): Agus Alwi and Budi Santoso. None of the workers turned up: batch closed.'], [$batch->done_by, $batch->done_note]);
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
        $batch->workers[0]->update(['trade' => 'GW']);
        $this->actingAs($this->staff());

        $this->get(route('vdr.batches.letter', [$batch, 'lampiran-a']))->assertOk()->assertSeeInOrder(['Lampiran A', 'Mmiit Resources', 'Agus Alwi', 'General Worker', 'PT Cahaya Karya Nusantara', 'Budi Santoso']);
        $this->get(route('vdr.batches.letter', [$batch, 'insurance']))->assertNotFound();
        $this->get(route('vdr.batches.letter', [$batch, 'handover']))->assertNotFound();
        $this->get(route('vdr.batches.letter', [$batch, 'unknown']))->assertNotFound();
        $this->assertSame([[$batch->id, 'Letter: Lampiran A (to print)']], ActivityLog::where('action', 'viewed')->get()->map(fn (ActivityLog $entry) => [$entry->subject_id, $entry->description])->all());

        $csv = $this->get(route('vdr.batches.lampiran-a-excel', $batch))->assertOk()->assertDownload("lampiran-a-batch-{$batch->batch_no}.csv")->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBFNo.,Name", $csv);
        $this->assertStringContainsString('"Agus Alwi",'.$batch->workers[0]->passport_no.',Indonesia,M,'.today()->subYears(30)->format('d/m/Y').',"General Worker","PT Cahaya Karya Nusantara","CLAB BIO",', $csv);

        // Handed over: the workers who came are handed over; the one who did not turn up is named as not handed over
        $batch->update(['status' => 'handed_over', 'visa_approved_at' => today()->subMonth(), 'arrived_at' => today()->subWeeks(2), 'handed_over_at' => today()->subWeek()]);
        $batch->workers[0]->update(['cv_printed_at' => today()->subMonth(), 'entry_date' => today()->subWeeks(2), 'handed_over_at' => today()->subWeek(), 'worker_id' => $workorder->contractor->workerRecords()->create(['name' => 'Agus Alwi', 'passport_no' => $batch->workers[0]->passport_no, 'nationality' => 'Indonesia'])->id]);
        $batch->workers[1]->update(['is_ptm' => true]);
        $this->get(route('vdr.batches.letter', [$batch, 'insurance']))->assertOk();
        $this->get(route('vdr.batches.letter', [$batch, 'handover']))->assertOk()->assertSeeInOrder(['Mmiit Resources', 'hands over the worker', 'Agus Alwi', 'Budi Santoso did not turn up (PTM) and is not handed over.']);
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
        $arrived->workers()->first()->update(['is_ptm' => true, 'ptm_at' => today(), 'entry_date' => null]);
        $this->batch($workorder, [$this->biodata('Joko Susilo')], 'received', ['received_at' => now(), 'received_by' => 'Aida']);
        $clab = $this->clabQuota(50);

        $page = Livewire::actingAs($this->staff())->test(VdrDashboard::class)
            ->assertSeeInOrder(['VDR Dashboard', 'Quota places left', '6', 'Quotas expiring', '1'])
            ->assertSeeInOrder(['Batches in progress', 'Received', '1', 'Arrived', '1'])
            ->assertSeeInOrder(['CLAB quotas', $clab->approval_no, '50 of 50 left · Any contractor'])
            ->assertSeeInOrder(['Client quotas expiring', 'Mmiit Resources', $workorder->workorder_no.' · 6 places left']);
        $this->assertSame(['arrived' => 2, 'ptm' => 1], array_slice(last($page->instance()->monthlyArrivals), 1));

        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT]))->get(route('vdr.dashboard'))->assertForbidden();
    }

    public function test_the_vdr_dashboard_shows_the_client_quotas_already_expired_the_latest_first(): void
    {
        $this->workorder($this->contractor('Bayu Timur Bhd.'), expiresAt: today()->toDateString());
        $staff = $this->staff();
        $dashboard = fn () => Livewire::actingAs($staff)->test(VdrDashboard::class);
        $dashboard()->assertSeeInOrder(['Client quotas expiring', 'Bayu Timur Bhd.'])->assertDontSee('Client quotas already expired');

        $usedUp = $this->workorder($this->contractor('Cahaya Kota Bhd.'), approved: 1, expiresAt: today()->subDays(9)->toDateString());
        $this->batch($usedUp, [$this->biodata('Budi Santoso')], 'completed');
        $latest = $this->workorder($this->contractor('Dinamik Works Bhd.'), approved: 5, expiresAt: today()->subDay()->toDateString());
        $this->batch($latest, [$this->biodata('Agus Alwi')], 'completed');
        $dashboard()->assertSeeInOrder([
            'Client quotas already expired', 'Latest first.',
            'Dinamik Works Bhd.', $latest->workorder_no.' · 4 places not used', today()->subDay()->format('d M Y'),
            'Cahaya Kota Bhd.', $usedUp->workorder_no.' · all places used',
        ])->assertSee(route('vdr.workorders.index', ['quota' => 'expired', 'sortBy' => 'expires_at']));

        // Only the latest five are listed, the others counted
        foreach (range(1, 4) as $n) {
            $this->workorder($this->contractor("Lama {$n} Bhd."), expiresAt: today()->subMonths($n)->toDateString());
        }
        $dashboard()->assertSee('The latest 5 of 6.')->assertSee('Lama 3 Bhd.')->assertDontSee('Lama 4 Bhd.');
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
        $staff = $this->onStatusList($this->staff(), 'vdr.mark_done');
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
        Livewire::actingAs(User::factory()->create(['role' => User::ROLE_STAFF]))->test(BatchShow::class, ['batch' => $batch->fresh()])
            ->call('startMarkDone')->assertForbidden();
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
