<?php

namespace Tests\Feature;

use App\Jobs\ExportList;
use App\Livewire\Contractors\Show as ContractorShow;
use App\Livewire\Contractors\SpecialPasses\Create as SpecialPassCreate;
use App\Livewire\Labour\ChangeStatus;
use App\Livewire\Notifications\Index as Notifications;
use App\Livewire\Renewals\Create;
use App\Livewire\Renewals\Dashboard as RenewalDashboard;
use App\Livewire\Renewals\Index;
use App\Livewire\Renewals\NotifyEmail;
use App\Livewire\Renewals\RecordJimResult;
use App\Livewire\Renewals\Show;
use App\Models\ActivityLog;
use App\Models\ApprovalFlow;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\ListOption;
use App\Models\PaymentRequest;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalLog;
use App\Models\PermitRenewalWorker;
use App\Models\RunawayCheck;
use App\Models\SpecialPass;
use App\Models\SpecialPassApplication;
use App\Models\Tag;
use App\Models\User;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use App\Notifications\ApprovalDecided;
use App\Notifications\ApprovalRequested;
use App\Support\Lists\PermitRenewalList;
use App\Support\NotifyContractorEmail;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class PermitRenewalTest extends TestCase
{
    use RefreshDatabase;

    private function contractor(string $name, array $attributes = []): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create($attributes + [
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => $name, 'ssm_no' => "S{$n}",
            'cidb_grade' => 'G4', 'cidb_expires_at' => today()->addYear(), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'Encik Izzat', 'phone' => '0123456789', 'email' => 'office@example.com', 'workers' => 0, 'status' => 'active',
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01',
        ]);
    }

    private function staff(): User
    {
        return User::factory()->create(['name' => 'Nurul Nadia', 'role' => User::ROLE_STAFF]);
    }

    /** Staff who tick Processed on PLKS renewals (operation), or approve that step of them (finance, hou_operation). */
    private function holding(string $position, string $name): User
    {
        $user = User::factory()->create(['name' => $name, 'role' => User::ROLE_STAFF]);

        return $position === 'operation'
            ? $this->onStatusList($user, 'renewal.processed')
            : $this->nameApprover('permit_renewal', $user, ['finance' => 'finance_verified', 'hou_operation' => 'hou_verified'][$position]);
    }

    /** Marked as processed by $by, so sent for approval, with its first $steps steps approved. */
    private function processed(PermitRenewal $renewal, User $by, int $steps = 0): PermitRenewal
    {
        $this->assertNull($renewal->fresh()->markProcessed($by));
        for ($i = 0; $i < $steps; $i++) {
            $request = $renewal->fresh()->approvalRequest;
            $this->assertNull($request->approve($request->currentStep()->approver()));
        }

        return $renewal->refresh();
    }

    /** An active Normal worker of $contractor whose permit expires $permitDays days from today (negative: already expired). */
    private function worker(Contractor $contractor, string $name, int $permitDays, array $attributes = []): Worker
    {
        static $n = 0;
        $n++;

        return $contractor->workerRecords()->create(array_merge([
            'name' => $name, 'passport_no' => "P{$n}", 'nationality' => 'Myanmar', 'type' => 'normal', 'status' => 'active', 'substatus' => 'Hired',
            'permit_expires_at' => today()->addDays($permitDays), 'entered_at' => today()->subYears(7)->addDays($permitDays),
        ], $attributes));
    }

    /** A Special Pass for $worker, made in the contractor's Special Pass tab: pending, or approved on $approvedOn. */
    private function specialPass(Contractor $contractor, Worker $worker, ?CarbonInterface $approvedOn = null): SpecialPass
    {
        $application = $contractor->specialPassApplications()->create(['reason' => 'FOMEMA appeal', 'applied_at' => today()->subDays(50), 'applied_by' => 'Nurul Nadia']);
        $pass = $application->passes()->create([
            'contractor_id' => $contractor->id, 'worker_id' => $worker->id, 'worker_name' => $worker->name, 'passport_no' => $worker->passport_no, 'nationality' => $worker->nationality,
        ]);
        if ($approvedOn) {
            $application->approve($approvedOn);
        }

        return $pass->refresh();
    }

    /**
     * A renewal of these workers, at $status, with its documents and receipt in. Past its approval, every worker
     * is at $status too, with the step dates given in $attributes (jim_submitted_at, jim_received_at…).
     */
    private function renewal(Contractor $contractor, array $workers, string $status = 'draft', array $attributes = []): PermitRenewal
    {
        $workerColumns = ['jim_submitted_at', 'paid_at', 'jim_received_at', 'tp_received_at', 'contractor_told_at'];
        $stepDates = array_intersect_key($attributes, array_flip($workerColumns));
        $attributes = array_diff_key($attributes, $stepDates);
        $renewal = PermitRenewal::create(array_merge([
            'workorder_no' => PermitRenewal::nextWorkorderNo(today()), 'contractor_id' => $contractor->id, 'branch' => 'KL', 'status' => $status,
            'submitted_at' => today()->subDays(10), 'attending_officer' => 'Nurul Nadia', 'created_by' => 'Nurul Nadia', 'sender_name' => 'Encik Izzat', 'sender_phone' => '012',
            'documents_received' => collect(PermitRenewal::REQUIRED_DOCUMENTS)->map(fn () => ['on' => today()->subDays(10)->toDateString(), 'by' => 'Nurul Nadia'])->all(),
            'receipt_no' => 'OR100001-KL',
        ], $attributes));
        $renewal->addWorkers($workers);
        if (in_array($status, PermitRenewal::WORKER_STAGES, true)) {
            $renewal->workers()->update(['stage' => $status] + $stepDates);
        }

        return $renewal->refresh();
    }

    /** A payment request of $purpose for the renewal's workers waiting for it, approved and paid. */
    private function paid(PermitRenewal $renewal, string $purpose): PaymentRequest
    {
        $finance = User::factory()->create(['name' => 'Chong Mei Ling', 'role' => User::ROLE_SUPER_ADMIN]);
        $waiting = $renewal->fresh()->workers->filter(fn (PermitRenewalWorker $worker) => $worker->canBeInPaymentFor($purpose));
        $request = PermitRenewal::requestPayment($finance, $purpose, $waiting->mapWithKeys(fn (PermitRenewalWorker $worker) => [$worker->id => 2055])->all())->sole();
        $request->update(['status' => 'approved']);
        $request->markPaid($finance, today(), null);

        return $request;
    }

    public function test_the_counter_takes_any_active_normal_worker_with_warnings_and_refuses_only_one_already_in_a_renewal(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $expired = $this->worker($contractor, 'Aung Min', -20);
        $validLonger = $this->worker($contractor, 'Thura Oo', 60);
        $pastLimit = $this->worker($contractor, 'Soe Naing', 3, ['entered_at' => today()->subYears(14)]);
        $noPermitDate = $this->worker($contractor, 'Ko Ko', 0, ['permit_expires_at' => null]);
        $this->worker($contractor, 'Kyaw Zin', 30, ['entered_at' => today()->addMonthsNoOverflow(6)->subYears(13)]);
        $this->worker($contractor, 'Thant Zin', 30, ['passport_expires_at' => today()->addMonthsNoOverflow(6)]);
        $this->worker($contractor, 'Zaw Lin', -5, ['type' => 'outsource']);
        $this->worker($contractor, 'Hla Win', -5, ['status' => 'inactive', 'substatus' => 'Runaway']);
        $inAnother = $this->worker($contractor, 'Min Thu', 2);
        $this->renewal($contractor, [$inAnother], 'submitted');

        $page = Livewire::actingAs($this->staff())->test(Create::class)
            ->set('contractorId', (string) $contractor->id)
            ->assertSet('senderName', 'Encik Izzat')
            ->assertSee('Aung Min')->assertSee('Thura Oo')
            ->assertDontSee('Zaw Lin')->assertDontSee('Hla Win')
            ->assertSee('Already in a renewal')->assertSee('Past 13-year limit')
            ->assertSee('13-year limit '.today()->addMonthsNoOverflow(6)->subDay()->format('d M Y'))
            // A passport ending first is marked on its date; a date not on record shows as "—", not as a note
            ->assertSeeHtmlInOrder(['Thant Zin', today()->addMonthsNoOverflow(6)->format('d M Y'), 'Before the new permit'])
            ->assertDontSee('No permit date on record');

        $page->set('workerIds', [(string) $inAnother->id])->call('submit')->assertHasErrors('workerIds.0');
        $page->set('workerIds', [])->call('submit')->assertHasErrors(['workerIds' => 'required']);
        $this->assertSame(1, PermitRenewal::count());

        // Warnings don't stop it: e-CLAB, not SKIM, decides who renews at the counter
        $page->set('workerIds', [(string) $expired->id, (string) $validLonger->id, (string) $noPermitDate->id])->call('submit')->assertHasNoErrors();
        $renewal = PermitRenewal::latest('id')->first();
        $this->assertSame(3, $renewal->workers_count);
        $line = $renewal->workers->firstWhere('worker_id', $noPermitDate->id);
        $this->assertSame([null, today()->addYear()->toDateString()], [$line->permit_expires_at, $line->new_permit_expires_at->toDateString()]);

        // Past the 13-year limit: in the Year 11–13 group, an application of its own
        $page->set('workerIds', [(string) $pastLimit->id])->call('submit')->assertHasNoErrors();
        $this->assertSame([$pastLimit->id], PermitRenewal::latest('id')->first()->workers->pluck('worker_id')->all());
    }

    public function test_inactive_workers_can_be_renewed_once_staff_include_them(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $active = $this->worker($contractor, 'Aung Min', 30);
        $this->worker($contractor, 'Zaw Htet', -5);
        $runaway = $this->worker($contractor, 'Hla Win', -40, ['status' => 'inactive', 'substatus' => 'Runaway']);
        $onlyInactive = $this->contractor('Tiang Utama Bhd.');
        $cancelled = $this->worker($onlyInactive, 'Kyaw Zin', -10, ['status' => 'inactive', 'substatus' => 'Cancel Permit']);

        // The most urgent permit first, not by name. Inactive workers aren't listed until asked; then after the active ones,
        // though the permit expired earlier
        $page = Livewire::actingAs($this->staff())->test(Create::class);
        $this->assertContains($onlyInactive->id, $page->instance()->contractorOptions->pluck('id')->all());
        $page->set('contractorId', (string) $contractor->id)
            ->assertSee('Aung Min')->assertDontSee('Hla Win')
            ->assertSeeHtmlInOrder(['Zaw Htet', 'Aung Min'])
            ->set('includeInactive', true)
            ->assertSeeHtmlInOrder(['Zaw Htet', 'Active', 'Aung Min', 'Active', 'Hla Win', 'Inactive', 'Runaway']);

        // Left out of the list again, they're left out of the selection too
        $page->set('workerIds', [(string) $active->id, (string) $runaway->id])
            ->set('includeInactive', false)->assertSet('workerIds', [(string) $active->id])
            ->set('includeInactive', true)->set('workerIds', [(string) $active->id, (string) $runaway->id])
            ->call('submit')->assertHasNoErrors();
        $this->assertEqualsCanonicalizing([$active->id, $runaway->id], PermitRenewal::latest('id')->first()->workers->pluck('worker_id')->all());

        // Started from an inactive worker: listed and picked
        Livewire::withQueryParams(['worker' => $cancelled->id])->test(Create::class)
            ->assertSet('includeInactive', true)->assertSet('workerIds', [(string) $cancelled->id]);
    }

    public function test_the_counter_lists_ten_workers_a_page_and_a_new_search_or_contractor_starts_again_from_the_first(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        // The most urgent permit first: Worker 01 to Worker 12
        $workers = collect(range(1, 12))->map(fn (int $n) => $this->worker($contractor, sprintf('Worker %02d', $n), 30 + $n));
        $other = $this->contractor('Tiang Utama Bhd.');
        $this->worker($other, 'Kyaw Zin', 20);

        $page = Livewire::actingAs($this->staff())->test(Create::class)
            ->set('contractorId', (string) $contractor->id)
            ->assertSee('Worker 10')->assertDontSee('Worker 11')
            ->set('workerIds', [(string) $workers[0]->id])
            ->call('nextPage')->assertSee('Worker 12')->assertDontSee('Worker 10')
            // Picked on the first page, still picked
            ->assertSet('workerIds', [(string) $workers[0]->id]);

        $page->set('search', 'Worker 0')->assertSee('Worker 01')->assertSee('Worker 09');
        $page->call('nextPage')->set('includeInactive', true)->assertSee('Worker 01');
        $page->call('nextPage')->set('contractorId', (string) $other->id)->assertSee('Kyaw Zin');
    }

    public function test_clearing_the_contractor_takes_away_its_workers_and_its_sender(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $worker = $this->worker($contractor, 'Aung Min', 20);

        // The picker's x sends null
        Livewire::actingAs($this->staff())->test(Create::class)
            ->set('contractorId', (string) $contractor->id)
            ->set('workerIds', [(string) $worker->id])
            ->assertSee('Aung Min')->assertSet('senderName', 'Encik Izzat')
            ->set('contractorId', null)
            ->assertSet('contractorId', '')->assertSet('workerIds', [])
            ->assertSet('senderName', '')->assertSet('senderPhone', '')->assertSet('senderEmail', '')
            ->assertDontSee('Aung Min')->assertSee('Choose the contractor to see its workers.');
    }

    public function test_only_an_expired_clab_membership_stops_a_renewal(): void
    {
        $lapsed = $this->contractor('Tiang Utama Bhd.', ['membership_expires_at' => today()->subDay()]);
        $worker = $this->worker($lapsed, 'Aung Min', -3);

        Livewire::actingAs($this->staff())->test(Create::class)
            ->set('contractorId', (string) $lapsed->id)
            ->assertSee('Membership expired')
            ->set('workerIds', [(string) $worker->id])
            ->call('submit')->assertHasErrors('contractorId');
        $this->assertSame(0, PermitRenewal::count());

        // A draft whose contractor's membership has since expired can't be processed
        $draft = $this->renewal($lapsed, [$worker]);
        $this->assertStringContainsString("Tiang Utama Bhd.'s CLAB membership expired on", $draft->processProblem());
        Livewire::actingAs($this->holding('operation', 'Aida Kamaruddin'))->test(Show::class, ['renewal' => $draft])->call('startProcess')->assertStatus(400);
        $this->assertStringContainsString('membership expired', $draft->markProcessed(User::where('name', 'Aida Kamaruddin')->sole()));
        $this->assertSame(['draft', 0], [$draft->fresh()->status, ApprovalRequest::count()]);
    }

    public function test_a_counter_application_is_saved_as_a_draft_with_the_next_workorder_no_and_a_year_on_each_permit(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $worker = $this->worker($contractor, 'Aung Min', -3, ['next_of_kin_name' => 'U Tin', 'next_of_kin_relationship' => 'Father']);
        $vdrWorkorder = VdrWorkorder::create(['contractor_id' => $contractor->id, 'worker_type' => 'normal', 'workorder_no' => VdrWorkorder::nextWorkorderNo(today()), 'submitted_at' => today()]);

        Livewire::actingAs($this->staff())->test(Create::class, [])
            ->set('contractorId', (string) $contractor->id)
            ->set('documents', ['passport', 'fomema'])
            ->set('fees', ['clab'])
            ->set('workerIds', [(string) $worker->id])
            ->call('submit')
            ->assertHasNoErrors()
            ->assertRedirect(route('renewals.show', PermitRenewal::sole()));

        $renewal = PermitRenewal::sole();
        $line = $renewal->workers->sole();
        // One sequence of workorder numbers with VDR, as in legacy
        $this->assertSame(((int) $vdrWorkorder->workorder_no + 1).'/'.today()->format('m/y'), $renewal->workorder_no);
        // The permit had expired: a Special Pass workorder
        $this->assertSame(['draft', 'special_pass', 1, ['clab']], [$renewal->status, $renewal->workorder_type, $renewal->workers_count, $renewal->fees]);
        $this->assertSame(['passport', 'fomema'], array_keys($renewal->documents_received));
        $this->assertSame([$worker->id, 'U Tin', 8], [$line->worker_id, $line->next_of_kin_name, $line->renewal_year]);
        $this->assertTrue($line->new_permit_expires_at->equalTo($worker->permit_expires_at->copy()->addYear()));
        $this->assertSame('Special Pass application received at the counter as a draft with 1 worker.', $renewal->logs()->value('remarks'));
        // Whoever keys it in attends to it; its person in charge is whoever processes it, so no one yet
        $this->assertSame(['Nurul Nadia', null], [$renewal->attending_officer, $renewal->person_in_charge]);
    }

    public function test_the_sender_phone_is_kept_in_international_form_and_an_incomplete_number_is_refused(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $worker = $this->worker($contractor, 'Aung Min', 20);

        // The contractor's phone is on record the Malaysian way (0123456789)
        $page = Livewire::actingAs($this->staff())->test(Create::class)
            ->set('contractorId', (string) $contractor->id)
            ->assertSet('senderPhone', '+60123456789');

        foreach (['019-876 5432' => '+60198765432', '+65 9123 4567' => '+6591234567', '0065 9123 4567' => '+6591234567'] as $typed => $kept) {
            $page->set('senderPhone', $typed)->call('submit')->assertSet('senderPhone', $kept)->assertHasNoErrors('senderPhone');
        }

        $page->set('workerIds', [(string) $worker->id])->set('senderPhone', '12345')->call('submit')
            ->assertHasErrors(['senderPhone' => 'regex'])
            ->assertSee('Enter one full phone number, e.g. 012-345 6789.');
        $this->assertSame(0, PermitRenewal::count());

        $page->set('senderPhone', '019-876 5432')->call('submit')->assertHasNoErrors();
        $this->assertSame('+60198765432', PermitRenewal::sole()->sender_phone);
    }

    public function test_workers_of_more_than_one_nationality_or_year_group_are_saved_as_one_draft_each_once_staff_confirm(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $tenthYear = $this->worker($contractor, 'Aung Min', 20, ['entered_at' => today()->addDays(20)->subYears(9)]);
        $eleventhYear = $this->worker($contractor, 'Kyaw Zin', 20, ['entered_at' => today()->addDays(20)->subYears(10)]);
        $nepali = $this->worker($contractor, 'Ram Thapa', -5, ['nationality' => 'Nepal']);
        $sameGroup = $this->worker($contractor, 'Thura Oo', 30);
        $noEntryDate = $this->worker($contractor, 'Min Thu', 40, ['entered_at' => null]);
        $page = Livewire::actingAs($this->staff())->test(Create::class, [])
            ->set('contractorId', (string) $contractor->id)
            ->set('receiptNo', 'OR100001-KL')
            ->assertDontSee('no date of entry on record')
            ->set('workerIds', array_map(fn (Worker $worker) => (string) $worker->id, [$tenthYear, $eleventhYear, $nepali, $sameGroup, $noEntryDate]));

        // A worker with no date of entry: staff are alerted, with where to key it in
        $page->assertSee(['1 selected worker has no date of entry on record', route('labour.workers.edit', ['worker' => $noEntryDate, 'section' => 'passport'])]);

        // Staff are told first: nothing is saved until they confirm
        $page->call('submit')->assertHasNoErrors()->assertNoRedirect()
            ->assertSee(['Save as 4 applications?', 'Myanmar · Year 1–10', '2 workers: Aung Min, Thura Oo', 'Myanmar · Year 11–13', 'Nepal · Year 1–10', 'Special Pass', 'Myanmar · Year not known']);
        $this->assertSame(0, PermitRenewal::count());

        $page->call('submit', true)->assertHasNoErrors()
            ->assertRedirect(route('renewals.index', ['search' => $contractor->clab_id, 'stage' => 'draft']));
        $renewals = PermitRenewal::with('workers')->orderBy('id')->get();
        $this->assertSame([[$tenthYear->id, $sameGroup->id], [$eleventhYear->id], [$nepali->id], [$noEntryDate->id]], $renewals->map(fn (PermitRenewal $r) => $r->workers->pluck('worker_id')->all())->all());
        $this->assertSame([[10, 8], [11], [8], [null]], $renewals->map(fn (PermitRenewal $r) => $r->workers->pluck('renewal_year')->all())->all());
        // Each its own workorder type and number, with the same receipt
        $this->assertSame(['plks', 'plks', 'special_pass', 'plks'], $renewals->pluck('workorder_type')->all());
        $this->assertSame(['OR100001-KL'], $renewals->pluck('receipt_no')->unique()->values()->all());
        [$first, $second, $third, $fourth] = $renewals->pluck('workorder_no')->all();
        $this->assertSame("Normal/PLKS application received at the counter as a draft with 2 workers. Split by nationality and year of renewal (Myanmar · Year 1–10): the other workers are in {$second}, {$third} and {$fourth}.",
            $renewals[0]->logs()->value('remarks'));
    }

    public function test_the_workorder_type_follows_the_workers_until_staff_choose_and_a_mismatch_only_warns(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $valid = $this->worker($contractor, 'Thura Oo', 30);
        $expired = $this->worker($contractor, 'Aung Min', -5);
        $page = Livewire::actingAs($this->staff())->test(Create::class)->set('contractorId', (string) $contractor->id);

        $page->set('workerIds', [(string) $valid->id])->assertSet('workorderType', 'plks')
            ->set('workerIds', [(string) $valid->id, (string) $expired->id])->assertSet('workorderType', 'special_pass')
            // Applied for before that permit expired: no Special Pass
            ->set('submittedAt', today()->subDays(6)->toDateString())->assertSet('workorderType', 'plks')
            ->set('submittedAt', today()->toDateString())->assertSet('workorderType', 'special_pass');

        // Staff choose: it no longer follows the workers, and a type that doesn't fit is a warning, not a stop
        $page->set('workorderType', 'plks')
            ->assertSee("1 worker's permit had expired by the date submitted: a Special Pass workorder is needed.")
            ->set('workerIds', [(string) $expired->id])->assertSet('workorderType', 'plks')
            ->call('submit')->assertHasNoErrors();
        $renewal = PermitRenewal::sole();
        $this->assertSame('plks', $renewal->workorder_type);

        // In the draft the type can still be changed; once sent on, it can't
        $staff = $this->staff();
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal])
            ->assertSee('Check the workorder type: Normal/PLKS')
            ->set('workorderType', 'special_pass')
            ->assertDontSee('Check the workorder type');
        $this->assertSame(['special_pass', 'Workorder type changed to Special Pass.'], [$renewal->fresh()->workorder_type, $renewal->logs()->value('remarks')]);

        $submitted = $this->renewal($contractor, [$valid], 'submitted');
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $submitted])->set('workorderType', 'special_pass')->assertStatus(400);
    }

    public function test_a_draft_is_processed_only_with_every_document_and_the_official_receipt_by_those_on_the_list_and_so_sent_for_approval(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)], attributes: ['documents_received' => null, 'receipt_no' => null]);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $this->holding('hou_operation', 'Lim Siew Peng');
        User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $this->assertSame(0, PermitRenewal::waitingFor($operation)->count());
        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal])->call('startProcess')->assertStatus(400);

        // Anyone who edits Renewal puts the draft right; those on the list are shown it once nothing is missing
        $staff = $this->staff();
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal]);
        foreach (array_keys(PermitRenewal::REQUIRED_DOCUMENTS) as $key) {
            $page->set("received.{$key}", today()->toDateString());
        }
        $this->assertSame('Key in the official receipt no. first.', $renewal->fresh()->processProblem());
        $page->set('receiptNo', 'OR100002-KL')->assertSee('Aida Kamaruddin can mark it as processed.')->assertDontSeeHtml('wire:click="startProcess"');
        $this->assertSame([[$renewal->id], []], [PermitRenewal::waitingFor($operation)->pluck('id')->all(), PermitRenewal::waitingFor($staff)->pluck('id')->all()]);
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])->call('startProcess')->assertForbidden();
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])->call('markProcessed')->assertForbidden();

        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal->fresh()])->call('startProcess')
            ->assertSee('Verified by Finance (Chong Mei Ling), then Verified by HOU Operation (Lim Siew Peng), then Approved by CEO (Datuk Hamid)')
            ->call('markProcessed')->assertHasNoErrors()->assertSee('Pending Finance');

        $renewal->refresh();
        $this->assertSame(['in_approval', 'Aida Kamaruddin', 'Aida Kamaruddin', $operation->id, 'OR100002-KL'],
            [$renewal->status, $renewal->person_in_charge, $renewal->processed_by, $renewal->processed_by_id, $renewal->receipt_no]);
        $this->assertNotNull($renewal->processed_at);
        $this->assertSame(['pending', 'permit_renewal', $operation->id, 1], [$renewal->approvalRequest->status, $renewal->approvalRequest->flow_type, $renewal->approvalRequest->requested_by, $renewal->approvalRequest->round]);
        $this->assertSame("PLKS renewal {$renewal->workorder_no} needs your approval", $finance->notifications()->sole()->data['title']);
        $this->assertSame('Processed by Operation. Sent for approval.', $renewal->logs()->value('remarks'));

        // Ticked by someone else meanwhile: told so, and not sent twice
        $this->assertStringContainsString('is “Pending Finance” now', $renewal->markProcessed($operation));
        $this->assertSame(1, ApprovalRequest::count());
    }

    public function test_mark_as_processed_on_a_draft_not_ready_opens_and_points_out_the_tab_where_it_is_put_right(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $staff = $this->holding('operation', 'Aida Kamaruddin');
        $button = fn (PermitRenewal $renewal) => Str::before(Str::after(
            $this->actingAs($staff)->get(route('renewals.show', $renewal))->assertOk()->getContent(), '<div class="detail-actions">'), 'aria-label="More actions"');
        $opens = fn (string $tab) => "x-on:click=\"\$wire.\$set('tab', '{$tab}').then(() => \$pointOut('{$tab}'))\"";

        // Documents or the receipt no. missing: Documents & Payment, pointed out
        $noDocuments = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)], attributes: ['documents_received' => null]);
        $this->assertStringContainsString($opens('documents'), $button($noDocuments));
        $this->get(route('renewals.show', $noDocuments))->assertSeeHtml('data-point-out="documents"');
        $noReceipt = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin', -3)], attributes: ['receipt_no' => null]);
        $this->assertStringContainsString($opens('documents'), $button($noReceipt));

        // Every worker taken out: Workers
        $noWorkers = $this->renewal($contractor, [$this->worker($contractor, 'Thura Oo', -3)]);
        $noWorkers->workers()->delete();
        $this->assertStringContainsString($opens('workers'), $button($noWorkers));

        // The contractor's membership, put right outside the renewal: still a disabled button saying why
        $lapsed = $this->renewal($contractor, [$this->worker($contractor, 'Min Thu', -3)]);
        $contractor->update(['membership_expires_at' => today()->subDay()]);
        $html = $button($lapsed);
        $this->assertStringNotContainsString('$pointOut', $html);
        $this->assertStringContainsString('disabled', $html);
        $this->assertStringContainsString('CLAB membership expired on', $html);

        // Ready: it asks
        $contractor->update(['membership_expires_at' => today()->addYear()]);
        $this->assertStringContainsString('wire:click="startProcess"', $button($lapsed));
    }

    public function test_the_approvers_decide_a_processed_renewal_in_order_in_their_notifications_and_the_last_approves_it(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $hou = $this->holding('hou_operation', 'Lim Siew Peng');
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $renewal = $this->processed($this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)]), $operation);
        $request = $renewal->approvalRequest;
        $decide = fn (User $user) => Livewire::actingAs($user)->test(Notifications::class)->call('showRequest', $request->id)->call('approve');

        // Only the approver of the step it waits at, one after the other
        $this->assertSame([[$renewal->id], []], array_map(fn (User $user) => PermitRenewal::waitingForDecisionBy($user)->pluck('id')->all(), [$finance, $hou]));
        $this->assertFalse($request->canBeDecidedBy($hou));
        Livewire::actingAs($finance)->test(Show::class, ['renewal' => $renewal])->assertSee('Your step: Verified by Finance')->assertSeeHtml(route('notifications', ['request' => $request->id]));
        $decide($finance)->assertHasNoErrors();
        $decide($hou)->assertHasNoErrors();
        $this->assertSame('Pending CEO', $renewal->fresh()->stageLabel());

        // The list's details leave out the workorder number: it is the reference
        $this->assertSame(['who' => 'Mega Bina Sdn. Bhd.', 'what' => '1 permit'], $request->fresh()->brief());
        $renewal->update(['workorder_type' => 'special_pass']);
        $this->assertSame('1 permit · Special Pass', $request->fresh()->brief()['what']);
        $renewal->update(['workorder_type' => 'plks']);
        $this->assertSame(1, $ceo->notifications()->where('type', ApprovalRequested::class)->count());
        Livewire::actingAs($operation)->withQueryParams(['tab' => 'approval'])->test(Show::class, ['renewal' => $renewal->fresh()])->assertSet('tab', 'approval')
            ->assertSeeInOrder(['1. Processed by Operation', 'Done', 'Aida Kamaruddin', '1. Verified by Finance', 'Chong Mei Ling', '2. Verified by HOU Operation', 'Lim Siew Peng', '3. Approved by CEO', 'Datuk Hamid', 'After Approval', '1. Submitted to FWCMS/JIM', 'Not yet', '2. Lanjutan paid', '3. Received from JIM', '4. Processed GC/TP', '5. CIDB temporary pass (TP CIDB) received']);

        Livewire::actingAs($ceo)->test(Notifications::class)
            ->call('showRequest', $request->id)->assertSee('Mega Bina Sdn. Bhd.')
            ->assertSeeInOrder(['Approval chain', 'Aida Kamaruddin', 'Requester', 'Chong Mei Ling', 'Lim Siew Peng', 'Datuk Hamid', 'waiting'])
            ->call('approve')->assertHasNoErrors();

        // From now each worker goes on alone, first to JIM: each worker's move is in the Activity Logs, by the CEO
        $this->assertSame(['approved', ['approved']], [$renewal->fresh()->status, $renewal->workers()->pluck('stage')->all()]);
        $worker = $renewal->workers()->sole();
        $log = ActivityLog::where('subject_type', $worker->getMorphClass())->where('subject_id', $worker->id)->where('action', 'updated')->latest('id')->first();
        $this->assertSame([$ceo->id, [null, 'approved']], [$log->user_id, $log->fields['stage']]);
        $this->assertSame(['Approved by CEO.', 'Verified by HOU Operation.', 'Verified by Finance.', 'Processed by Operation. Sent for approval.'],
            $renewal->logs()->reorder()->orderByDesc('id')->limit(4)->pluck('remarks')->all());
        // Who processed it hears it once, from the request
        $this->assertSame(1, $operation->unreadNotifications()->count());
    }

    public function test_a_renewal_returned_for_correction_or_taken_back_is_a_draft_until_it_is_processed_again_from_the_first_step(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $hou = $this->holding('hou_operation', 'Lim Siew Peng');
        $other = $this->staff();
        $renewal = $this->processed($this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)]), $operation, steps: 1);

        // HOU Operation return it, with the reason: neither they nor Finance reject a renewal yet
        Livewire::actingAs($hou)->test(Notifications::class)->call('showRequest', $renewal->approvalRequest->id)
            ->assertSeeHtml('Return for correction')->assertDontSeeHtml('startReject');
        $this->assertNull($renewal->approvalRequest->returnForCorrection($hou, 'The FOMEMA slip is not clear.'));
        $renewal->refresh();
        $this->assertSame(['draft', null, null, null, 'Aida Kamaruddin'], [$renewal->status, $renewal->processed_at, $renewal->processed_by_id, $renewal->processed_by, $renewal->person_in_charge]);
        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal])->assertSee('Returned for correction by Lim Siew Peng')->assertSee('The FOMEMA slip is not clear.')
            ->call('startProcess')->call('markProcessed')->assertHasNoErrors();
        $renewal->refresh();
        $this->assertSame(['in_approval', 2, 'Pending Finance'], [$renewal->status, $renewal->approvalRequest->round, $renewal->stageLabel()]);
        $this->assertSame('Processed by Operation. Sent for approval again (round 2).', $renewal->logs()->reorder()->orderByDesc('id')->value('remarks'));

        // Whoever ticked it takes it back before the last step is decided: no one else but a Super Admin
        Livewire::actingAs($other)->test(Show::class, ['renewal' => $renewal])->assertDontSeeHtml('wire:click="startTakeBack"')->call('takeBack')->assertForbidden();
        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal])->assertSeeHtml('wire:click="startTakeBack"')
            ->call('startTakeBack')->call('takeBack')->assertHasNoErrors()->assertSee('Taken back by Aida Kamaruddin');
        $renewal->refresh();
        $this->assertSame(['draft', null, 'taken_back'], [$renewal->status, $renewal->processed_at, $renewal->approvalRequest->status]);
        $this->assertSame(0, $finance->unreadNotifications()->count(), 'What waited for them is gone.');

        // Both rounds stay on its Approval tab, the latest first
        Livewire::actingAs($operation)->withQueryParams(['tab' => 'approval'])->test(Show::class, ['renewal' => $renewal])
            ->assertSeeInOrder(['1. Processed by Operation', 'Waiting', 'Approval, round 2', 'Taken back', 'Approval, round 1', 'Chong Mei Ling', 'Lim Siew Peng', 'The FOMEMA slip is not clear.']);
    }

    /**
     * Two rounds: the first with Chong Mei Ling at Finance, returned by the CEO; the second with Nurul Huda there
     * instead, waiting for the CEO.
     *
     * @return array{users: array<string, User>, requests: list<ApprovalRequest>}
     */
    private function twoRounds(): array
    {
        $users = [
            'sender' => $this->holding('operation', 'Aida Kamaruddin'), 'chong' => $this->holding('finance', 'Chong Mei Ling'),
            'lim' => $this->holding('hou_operation', 'Lim Siew Peng'), 'ceo' => User::factory()->ceo()->create(['name' => 'Datuk Hamid']), 'idle' => $this->staff(),
        ];
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->processed($this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)]), $users['sender'], steps: 2);
        $first = $renewal->approvalRequest;
        $first->returnForCorrection($users['ceo'], 'Wrong quota.');
        $users['nurul'] = $this->holding('finance', 'Nurul Huda');

        return ['users' => $users, 'requests' => [$first->fresh(), $this->processed($renewal, $users['sender'], steps: 2)->approvalRequest->fresh()]];
    }

    public function test_a_requests_approval_chain_names_who_did_each_step_in_the_round_it_was_made_in(): void
    {
        ['users' => $users, 'requests' => [$first, $second]] = $this->twoRounds();

        Livewire::actingAs($users['ceo'])->test(Notifications::class)
            ->call('showRequest', $first->id)->assertDontSee('Nurul Huda')
            ->assertSeeInOrder(['Approval chain', 'Aida Kamaruddin', 'Requester', 'Chong Mei Ling', 'Finance', 'Lim Siew Peng', 'Datuk Hamid', 'CEO', 'returned'])
            ->call('showRequest', $second->id)->assertDontSee('Chong Mei Ling')
            ->assertSeeInOrder(['Approval chain', 'Aida Kamaruddin', 'Requester', 'Nurul Huda', 'Finance', 'Lim Siew Peng', 'Datuk Hamid', 'CEO', 'waiting']);
    }

    public function test_anyone_sees_only_the_requests_whose_steps_they_decide_or_did_with_their_own_part_as_status(): void
    {
        ['users' => $users, 'requests' => [$first, $second]] = $this->twoRounds();

        // Each step's person sees the requests of the rounds they did it in; its approver now, the earlier ones at it too;
        // someone who did none, nothing
        $sees = fn (string $who): array => ApprovalRequest::visibleTo($users[$who])->orderBy('id')->pluck('id')->all();
        $this->assertSame([[$first->id, $second->id], [$first->id, $second->id], [$first->id, $second->id], [$first->id], [$first->id, $second->id], []],
            array_map($sees, ['ceo', 'lim', 'sender', 'chong', 'nurul', 'idle']));
        $this->assertSame([true, false], [$first->isVisibleTo($users['chong']), $second->isVisibleTo($users['chong'])]);

        // While the CEO decides, Pending is theirs; the sender sees where it waits, anyone else their own part
        $this->assertSame([['Pending', 'amber'], ['Pending CEO', 'amber'], ['Verified by you', 'sky']],
            array_map(fn (string $who) => $second->statusFor($users[$who]), ['ceo', 'sender', 'nurul']));
        $this->assertSame(['Returned', 'orange'], $first->statusFor($users['chong']));

        // Lim's list: both, by their part in each, and filtered by it
        $list = Livewire::actingAs($users['lim'])->test(Notifications::class)->set('tab', 'approvals')
            ->assertSet('statusOptions.verified-by-you', 'Verified by you (1)')->assertSet('statusOptions.returned', 'Returned (1)')->assertSet('statusOptions.waiting', 'Waiting for me (0)');
        $shown = fn (string $status): array => $list->set('requestStatus', $status)->instance()->requests->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $shown(''));
        $this->assertSame([[$second->id], [$first->id]], [$shown('verified-by-you'), $shown('returned')]);
    }

    public function test_workers_are_renewal_in_progress_from_processing_until_they_get_the_new_permit(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $hired = $this->worker($contractor, 'Aung Min', 5);
        $runaway = $this->worker($contractor, 'Hla Win', -40, ['status' => 'inactive', 'substatus' => 'Runaway']);
        $refused = $this->worker($contractor, 'Kyaw Zin', -10, ['substatus' => 'Permit Expired']);
        $takenOut = $this->worker($contractor, 'Thura Oo', 20);
        $changed = $this->worker($contractor, 'Min Thu', 15);
        $renewal = $this->renewal($contractor, [$hired, $runaway, $refused, $takenOut, $changed]);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $state = fn (Worker $worker) => [$worker->fresh()->status, $worker->fresh()->substatus];

        // Processed by Operation: Renewal In-Progress, Active or Inactive as they were
        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal])->call('markProcessed');
        $this->assertSame(['active', 'Renewal In-Progress'], $state($hired));
        $this->assertSame(['inactive', 'Renewal In-Progress'], $state($runaway));
        $this->assertSame(["In PLKS renewal {$renewal->workorder_no}, processed by Operation.", 'Aida Kamaruddin'],
            [$runaway->statusChanges()->sole()->reason, $runaway->statusChanges()->sole()->changed_by]);

        // Returned: one taken out of the draft gets back what they had unless staff choose otherwise; processed again,
        // the others don't change twice
        $renewal->fresh()->approvalRequest->returnForCorrection($finance, 'Wrong receipt.');
        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->call('confirmRemove', $renewal->workers->firstWhere('worker_id', $takenOut->id)->id)->call('removeWorker')->assertHasNoErrors();
        $this->assertSame(['active', 'Hired'], $state($takenOut));
        $this->processed($renewal, $operation);
        $this->assertSame(1, $hired->statusChanges()->count());

        // Staff change one by hand while it's in the renewal
        $changed->fresh()->changeSubstatus('Runaway', 'Left the site.', 'Aida Kamaruddin');

        // A new permit makes them Hired, whatever they were; not renewed, back to what they had
        $renewal->update(['status' => 'paid']);
        $renewal->workers()->update(['stage' => 'paid']);
        $lines = $renewal->fresh()->workers->keyBy('worker_id');
        $renewed = ['renewed' => true, 'expires_at' => today()->addYear()->toDateString(), 'note' => null];
        $renewal->fresh()->recordJimResult($operation, today(), null, [
            $lines[$hired->id]->id => $renewed, $lines[$runaway->id]->id => $renewed,
            $lines[$refused->id]->id => ['renewed' => false, 'expires_at' => null, 'note' => 'FOMEMA unsuitable.'],
            $lines[$changed->id]->id => ['renewed' => false, 'expires_at' => null, 'note' => 'Not at the counter.'],
        ]);
        $this->assertSame(['active', 'Hired'], $state($hired));
        $this->assertSame(['active', 'Hired'], $state($runaway));
        $this->assertSame(['active', 'Permit Expired'], $state($refused));
        $this->assertSame(['inactive', 'Runaway'], $state($changed), 'Changed by hand since: left as it is.');

        // Closed before JIM: their status stays as it is
        $closing = $this->processed($this->renewal($contractor, [$takenOut]), $operation);
        $this->assertSame(['active', 'Renewal In-Progress'], $state($takenOut));
        $closing->approvalRequest->returnForCorrection($finance, 'The contractor withdrew it.');
        $closing->fresh()->close($operation, 'The contractor will renew online.', today());
        $this->assertSame(['active', 'Renewal In-Progress'], $state($takenOut));
    }

    public function test_closing_a_processed_renewal_puts_each_workers_status_back_when_ticked_but_not_one_staff_changed_since(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $hired = $this->worker($contractor, 'Hla Win', 30);
        $runaway = $this->worker($contractor, 'Aung Ko', 25, ['status' => 'inactive', 'substatus' => 'Runaway']);
        $changed = $this->worker($contractor, 'Min Thu', 15);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $this->holding('finance', 'Chong Mei Ling');
        $this->holding('hou_operation', 'Lim Siew Peng');
        User::factory()->ceo()->create();
        $state = fn (Worker $worker) => [$worker->fresh()->status, $worker->fresh()->substatus];

        // Approved by all, and not submitted to JIM yet
        $renewal = $this->processed($this->renewal($contractor, [$hired, $runaway, $changed]), $operation, 3);
        $this->assertSame('approved', $renewal->status);
        $changed->fresh()->changeSubstatus('Permit Expired', 'Permit ended.', 'Aida Kamaruddin');

        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal])->call('startClose')
            ->assertSee('2 workers are still Renewal In-Progress')
            ->set('actionReason', 'The contractor will renew online.')->set('putStatusBack', true)->call('closeRenewal')->assertHasNoErrors();

        $this->assertSame(['closed', true], [$renewal->fresh()->status, $renewal->fresh()->isDone()]);
        $this->assertSame(['active', 'Hired'], $state($hired));
        $this->assertSame(['inactive', 'Runaway'], $state($runaway));
        $this->assertSame('Permit Expired', $changed->fresh()->substatus, 'Changed by hand since: left as it is.');
        $this->assertSame("PLKS renewal {$renewal->workorder_no} closed: The contractor will renew online.", $hired->statusChanges()->reorder('id', 'desc')->first()->reason);
        $this->assertTrue($renewal->logs()->where('remarks', 'Status from before the renewal put back for 2 workers.')->exists());
    }

    public function test_a_renewal_rejected_in_approval_is_closed_off_by_whoever_sent_it_who_chooses_whether_each_workers_status_goes_back(): void
    {
        ApprovalFlow::ofType('permit_renewal')->update(['can_reject' => true]);
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $hired = $this->worker($contractor, 'Hla Win', 30);
        $changed = $this->worker($contractor, 'Min Thu', 15);
        $left = $this->worker($contractor, 'Aung Ko', 25);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $other = $this->holding('operation', 'Faizal Rahim');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $renewal = $this->processed($this->renewal($contractor, [$hired, $changed]), $operation);
        $changed->fresh()->changeSubstatus('Permit Expired', 'Permit ended.', 'Aida Kamaruddin');

        Livewire::actingAs($finance)->test(Notifications::class)->call('showRequest', $renewal->approvalRequest->id)
            ->set('decisionNote', 'The contractor withdrew it.')->call('reject')->assertHasNoErrors();
        $renewal->refresh();
        $this->assertSame(['approval_rejected', 'Rejected: to close off', false], [$renewal->status, $renewal->stageLabel(), $renewal->isDone()]);
        $this->assertSame('Rejected by Chong Mei Ling: The contractor withdrew it. Choose what to undo on its page, so it can be closed off.',
            $operation->notifications()->where('type', ApprovalDecided::class)->sole()->data['text']);
        $this->assertSame('Rejected by Chong Mei Ling: The contractor withdrew it. Aida Kamaruddin chooses what to undo, then it is closed off.',
            $other->notifications()->where('data->title', "PLKS renewal {$renewal->workorder_no} rejected")->sole()->data['text']);

        // Not an ending yet: its workers are still in it, and the nightly close-off leaves it alone
        $this->assertContains($hired->id, PermitRenewal::workerIdsInOpenRenewals());
        $this->assertSame([0, false], [PermitRenewal::closeOffEnded(), $renewal->canClose()]);
        $this->assertSame([1, 0], [PermitRenewal::waitingFor($operation)->count(), PermitRenewal::waitingFor($other)->count()]);
        Livewire::actingAs($operation)->test(Index::class)->assertSee("Rejected, to close off: {$renewal->workorder_no}.");
        Livewire::actingAs($other)->test(Show::class, ['renewal' => $renewal])
            ->assertSee('Aida Kamaruddin chooses what to undo')->call('startCloseOff')->assertForbidden();

        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal])->call('startCloseOff')
            ->assertSet('undo', ['statuses'])->assertSee('Hla Win is still Renewal In-Progress')
            ->call('closeOffRejection')->assertHasNoErrors()->assertSee('Rejected in approval by Chong Mei Ling');
        $renewal->refresh();
        $this->assertSame(['rejected', true, 'Aida Kamaruddin'], [$renewal->status, $renewal->isDone(), $renewal->done_by]);
        $this->assertSame(['Hired', 'Permit Expired'], [$hired->fresh()->substatus, $changed->fresh()->substatus]);
        $this->assertNotContains($hired->id, PermitRenewal::workerIdsInOpenRenewals());
        $this->assertSame("PLKS renewal {$renewal->workorder_no} is “Rejected” now.", $renewal->closeOffRejection($operation, []));

        // Unticked, they stay as they are, which is kept with the done mark
        $renewal = $this->processed($this->renewal($contractor, [$left]), $operation);
        $this->assertNull($renewal->approvalRequest->reject($finance, 'Not needed.'));
        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal->fresh()])->call('startCloseOff')->set('undo', [])->call('closeOffRejection');
        $this->assertSame(['rejected', 'Closed off after its rejection in approval. Its workers stay Renewal In-Progress.', 'Renewal In-Progress'],
            [$renewal->fresh()->status, $renewal->fresh()->done_note, $left->fresh()->substatus]);
    }

    public function test_staff_choose_the_status_of_a_worker_leaving_the_renewal_without_a_new_permit_seeing_the_passport_and_permit_dates(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $takenOut = $this->worker($contractor, 'Thura Oo', -20, ['passport_expires_at' => today()->addMonths(2)]);
        $refused = $this->worker($contractor, 'Kyaw Zin', -10, ['status' => 'inactive', 'substatus' => 'Runaway', 'passport_expires_at' => today()->subDay()]);
        $renewal = $this->renewal($contractor, [$takenOut, $refused]);
        [$first, $second] = $renewal->workers->modelKeys();
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $this->processed($renewal, $operation)->approvalRequest->returnForCorrection($finance, 'Wrong receipt.');
        $state = fn (Worker $worker) => [$worker->fresh()->status, $worker->fresh()->substatus];

        // Taken out: at first what they had before; the status follows the substatus chosen, and staff can change it
        $passportDate = today()->addMonths(2)->format('d M Y');
        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->assertDontSee($passportDate)
            ->call('confirmRemove', $first)
            ->assertSet('substatusAfter', 'Hired')->assertSet('statusAfter', 'active')->assertSee($passportDate)
            ->set('substatusAfter', 'Renewal In-Progress')->call('removeWorker')->assertHasErrors('substatusAfter')
            ->set('substatusAfter', 'Leave Without Notice')->assertSet('statusAfter', 'inactive')
            ->set('statusAfter', 'active')->call('removeWorker')->assertHasNoErrors();
        $this->assertSame(['active', 'Leave Without Notice'], $state($takenOut));
        $this->assertSame("Taken out of PLKS renewal {$renewal->workorder_no}.", $takenOut->statusChanges()->reorder()->latest('id')->value('reason'));

        // Not renewed by JIM: the same choice for each worker, on the JIM result page
        $this->processed($renewal, $operation);
        $renewal->update(['status' => 'paid']);
        $renewal->workers()->update(['stage' => 'paid']);
        Livewire::actingAs($operation)->test(RecordJimResult::class, ['renewal' => $renewal->fresh()])
            ->assertSet('substatusAfter', [$second => 'Runaway'])->assertSet('statusAfter', [$second => 'inactive'])
            ->assertSee(today()->subDay()->format('d M Y'))
            ->set("outcomes.{$second}", 'not_renewed')->set("outcomeNotes.{$second}", 'FOMEMA unsuitable.')
            ->set("substatusAfter.{$second}", '')->call('submit')->assertHasErrors("substatusAfter.{$second}")
            ->set("substatusAfter.{$second}", 'Permit Expired')->assertSet("statusAfter.{$second}", 'active')
            ->call('submit')->assertHasNoErrors();
        $this->assertSame(['active', 'Permit Expired'], $state($refused));
        $this->assertSame("Not renewed by JIM in PLKS renewal {$renewal->workorder_no}.", $refused->statusChanges()->reorder()->latest('id')->value('reason'));
    }

    public function test_a_passport_changed_in_labour_during_the_renewal_becomes_its_new_passport(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $worker = $this->worker($contractor, 'Aung Min', 30);
        $renewal = $this->renewal($contractor, [$worker]);
        $this->actingAs($this->staff());

        $worker->update(['passport_no' => 'MP900002', 'passport_expires_at' => '2036-03-01']);
        $line = $renewal->workers()->sole();
        $this->assertSame(['MP900002', '2036-03-01'], [$line->new_passport_no, $line->new_passport_expires_at->toDateString()]);
        $this->assertSame(['New passport MP900002 (expires 01 Mar 2036) for Aung Min, from their record in Labour.', 'Nurul Nadia'],
            [$renewal->logs()->value('remarks'), $renewal->logs()->value('attend_by')]);
    }

    public function test_jims_result_renews_the_permit_on_the_workers_record_and_at_the_counter_the_contractor_is_told_before_the_passports_go_back(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewed = $this->worker($contractor, 'Aung Min', -15, ['substatus' => 'Permit Expired', 'passport_expires_at' => today()->addMonths(3)]);
        $refused = $this->worker($contractor, 'Kyaw Zin', 4);
        $oldPassport = $renewed->passport_no;
        $renewal = $this->renewal($contractor, [$renewed, $refused], 'approved');
        $staff = $this->staff();
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal]);
        $newPermit = today()->addMonths(11)->toDateString();

        // A new passport is given in the draft, and saved on the worker's record only once JIM renew the permit
        $renewal->workers[0]->update(['new_passport_no' => 'MP900001', 'new_passport_expires_at' => today()->addYears(5)]);

        [$first, $second] = $renewal->workers->modelKeys();
        $page->call('startProgress', 'approved')->assertSet('jimChoices', [$first => 'submit', $second => 'submit'])
            ->set('actionNote', 'Batch 12')->call('submitToJim')->assertHasNoErrors();
        $this->assertSame('submitted', $renewal->fresh()->status);
        $this->assertSame(['Batch 12', 'Batch 12'], $renewal->workers()->pluck('jim_submission_note')->all());
        $this->assertSame('Submitted to FWCMS/JIM. Batch 12', $renewal->logs()->value('remarks'));

        // Lanjutan comes first: until it is paid, there is no result to record
        $page->assertSee('Next: Request Lanjutan payment')->assertSeeHtml(e($renewal->paymentPage('lanjutan')));
        Livewire::actingAs($staff)->test(RecordJimResult::class, ['renewal' => $renewal->fresh()])->assertRedirect(route('renewals.show', $renewal));
        $this->paid($renewal, 'lanjutan');
        $this->assertSame('paid', $renewal->fresh()->status);

        // JIM's result is recorded on a page of its own, which goes back to the renewal
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])->assertSee(route('renewals.jim-result', $renewal));
        Livewire::actingAs($staff)->test(RecordJimResult::class, ['renewal' => $renewal->fresh()])
            ->assertSet('outcomes', [$first => 'renewed', $second => 'renewed'])
            // A year after the last permit at most: from today for one that had lapsed, from its expiry for one renewed early
            ->set("permitExpiry.{$first}", today()->addYear()->addDay()->toDateString())
            ->set("permitExpiry.{$second}", today()->addDays(4)->addYear()->toDateString())
            ->call('submit')->assertHasErrors("permitExpiry.{$first}")->assertHasNoErrors("permitExpiry.{$second}")
            ->assertSee('A work permit lasts a year: at most '.today()->addYear()->format('d M Y').'.')
            ->set("permitExpiry.{$first}", $newPermit)
            ->set("outcomes.{$second}", 'not_renewed')
            ->call('submit')->assertHasErrors("outcomeNotes.{$second}")
            ->set("outcomeNotes.{$second}", 'FOMEMA unsuitable.')
            ->call('submit')->assertHasNoErrors()
            ->assertRedirect(route('renewals.show', $renewal));
        $this->get(route('renewals.jim-result', $renewal))->assertRedirect(route('renewals.show', $renewal));
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()]);

        // Not renewed, there is no temporary pass: the passport still goes back to the contractor
        $this->assertSame(['jim_received', 1], [$renewal->fresh()->status, $renewal->fresh()->renewed_count]);
        $this->assertSame(['jim_received', 'tp_received'], $renewal->workers()->pluck('stage')->all());
        $renewed->refresh();
        $this->assertSame([$newPermit, 'MP900001', $oldPassport, 'Hired'],
            [$renewed->permit_expires_at->toDateString(), $renewed->passport_no, $renewed->old_passport_no, $renewed->substatus]);
        $this->assertSame(today()->addDays(4)->toDateString(), $refused->fresh()->permit_expires_at->toDateString());
        // The passport and permit replaced are kept on the worker's record, with the renewal that replaced them
        [$passport, $permit] = [$renewed->pastPassports->sole(), $renewed->pastPermits->sole()];
        $this->assertSame([$oldPassport, today()->addMonths(3)->toDateString(), today()->toDateString(), $staff->name, "PLKS renewal {$renewal->workorder_no}"],
            [$passport->passport_no, $passport->expires_at->toDateString(), $passport->replaced_on->toDateString(), $passport->replaced_by, $passport->note]);
        $this->assertSame([today()->subDays(15)->toDateString(), "PLKS renewal {$renewal->workorder_no}"], [$permit->expires_at->toDateString(), $permit->note]);
        $this->assertSame(0, $refused->pastPermits()->count());

        // The green card is asked for, then processed with CIDB with the money transferred: the temporary pass comes next
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])->assertSeeHtml(e($renewal->paymentPage('green_card')));
        PaymentRequest::askForGreenCards($staff, 'plks', [$first])->sole()->update(['status' => 'paid', 'paid_at' => today()]);
        $page->call('startProgress', 'gc_transferred')->assertSet('progressIds', [(string) $first])
            ->set('proformaInvoice', 'PFHQP26120001234')->call('processGreenCards')->assertHasNoErrors()->assertSee('Next: Record CIDB temporary pass');
        $this->assertSame('Processed GC/TP for Aung Min, proforma invoice PFHQP26120001234.', $renewal->logs()->value('remarks'));
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->call('startProgress', 'gc_processed')->assertSet('progressIds', [(string) $first])
            ->set('cardValidUntil', today()->addYear()->toDateString())->call('recordTp')->assertHasNoErrors()->assertSee('Next: Notify contractor');
        foreach (['handOver', 'uploadToEclab'] as $notYet) {
            Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])->call($notYet)->assertStatus(400);
        }

        $page->call('startProgress', 'tp_received')->assertSet('progressIds', [(string) $first, (string) $second])
            ->set('toldVia', 'phone')->call('tellContractor')->assertHasNoErrors();
        $this->assertSame('contractor_told', $renewal->fresh()->status);
        $this->assertSame([['phone', $staff->name], ['phone', $staff->name]], $renewal->workers()->get()->map(fn ($w) => [$w->contractor_told_via, $w->contractor_told_by])->all());
        $this->assertSame('Contractor notified by phone that the ePass is ready. Passports ready to collect.', $renewal->logs()->value('remarks'));
        $this->assertFalse($renewal->fresh()->isDone());

        $page->call('startProgress', 'contractor_told')->set('handoverType', 'courier')->set('actionNote', 'EX123')->call('handOver')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame(['completed', today()->toDateString(), $staff->name], [$renewal->status, $renewal->completed_at->toDateString(), $renewal->completed_by]);
        $this->assertSame([['courier', 'EX123'], ['courier', 'EX123']], $renewal->workers->map(fn ($w) => [$w->handover_type, $w->courier_tracking_no])->all());
        $this->assertSame('Passports sent back by reverse courier (EX123). Renewal completed.', $renewal->logs()->value('remarks'));
        $this->assertSame([$staff->name, 'Passports sent back by reverse courier (EX123). Renewal completed.'], [$renewal->done_by, $renewal->done_note]);
    }

    public function test_a_worker_immigration_hold_up_waits_on_hold_while_the_others_go_to_jim_and_is_followed_up_after_14_days(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', 5), $this->worker($contractor, 'Kyaw Zin', 5), $this->worker($contractor, 'Thura Oo', 5)], 'approved');
        [, , $thura] = $renewal->workers->modelKeys();
        $staff = $this->staff();
        $stages = fn () => $renewal->workers()->get()->map(fn ($w) => [$w->stage, $w->hold_reason])->all();

        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal])
            ->call('startProgress', 'approved')
            ->set("jimChoices.{$thura}", 'stuck')->call('submitToJim')->assertHasErrors("jimChoices.{$thura}")
            ->set("jimChoices.{$thura}", 'special_pass')->call('submitToJim')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame([['submitted', null], ['submitted', null], ['approved', 'special_pass']], $stages());
        $this->assertSame([today()->toDateString(), $staff->name], [$renewal->workers[2]->held_at->toDateString(), $renewal->workers[2]->held_by]);
        $this->assertSame('submitted', $renewal->status, "At its least advanced worker's stage, the one on hold left out.");
        $this->assertSame('Submitted to FWCMS/JIM for Aung Min and Kyaw Zin. On hold: Thura Oo (Special Pass).', $renewal->logs()->value('remarks'));
        $page->assertSee('Next: Request Lanjutan payment · Aung Min and Kyaw Zin')->assertSee('1 on hold')
            ->assertSee('On hold · Thura Oo')->assertSee('Special Pass since '.today()->format('d M Y').'.');

        // In the list at both stages, flagged
        Livewire::actingAs($staff)->test(Index::class)->assertSee('1 on hold')
            ->set('stage', 'submitted')->assertSee($renewal->workorder_no)
            ->set('stage', 'approved')->assertSee($renewal->workorder_no)
            ->set('stage', 'jim_received')->assertDontSee($renewal->workorder_no);

        // Followed up once on hold over 14 days, and not as one not with JIM yet
        $this->travel(14)->days();
        $this->assertSame([0, 0], [PermitRenewal::followUp('held')->count(), PermitRenewal::followUp('processing')->count()]);
        $this->travel(1)->days();
        $this->assertSame([1, 0], [PermitRenewal::followUp('held')->count(), PermitRenewal::followUp('processing')->count()]);
        $this->actingAs($staff)->get(route('renewals.show', $renewal))->assertSee('Over 14 days: follow it up with Immigration.');

        // Let through later: submitted alone, the hold kept as history
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->call('startProgress', 'approved')->assertSet('jimChoices', [$thura => 'special_pass'])
            ->set("jimChoices.{$thura}", 'submit')->call('submitToJim')->assertHasNoErrors();
        $line = $renewal->workers()->find($thura);
        $this->assertSame(['submitted', 'special_pass', today()->toDateString()], [$line->stage, $line->hold_reason, $line->jim_submitted_at->toDateString()]);
        $this->assertSame(['submitted', 0], [$renewal->fresh()->status, PermitRenewal::followUp('held')->count()]);
        $this->assertSame('Submitted to FWCMS/JIM for Thura Oo.', $renewal->logs()->value('remarks'));
    }

    public function test_a_worker_with_a_special_pass_pending_or_in_force_is_linked_to_it_when_keyed_in_and_shown_on_the_renewal(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $pending = $this->worker($contractor, 'Aung Min', 5);
        $expired = $this->worker($contractor, 'Kyaw Zin', 5);
        $pendingPass = $this->specialPass($contractor, $pending);
        $this->specialPass($contractor, $expired, today()->subDays(SpecialPassApplication::VALID_DAYS + 10));
        $staff = $this->staff();

        // Seen before picking: only a pass still pending or in force
        Livewire::actingAs($staff)->test(Create::class)
            ->set('contractorId', (string) $contractor->id)
            ->assertSee('Special Pass · Pending approval')->assertDontSee('Special Pass · Expired')
            ->set('workerIds', [(string) $pending->id, (string) $expired->id])->call('submit')->assertHasNoErrors();

        $renewal = PermitRenewal::sole();
        $this->assertSame([$pendingPass->id, null], $renewal->workers->pluck('special_pass_id')->all());

        // On the application from any tab, and opening the application in the contractor's Special Pass tab
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal])
            ->assertSee('1 with a Special Pass')
            ->assertSeeHtml(route('contractors.show', [$contractor, 'application' => $pendingPass->application_id]));
    }

    public function test_a_worker_put_on_hold_for_a_special_pass_is_only_noted_with_nothing_applied_for_or_sent_to_the_ceo(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $workers = [$this->worker($contractor, 'Aung Min', 5), $this->worker($contractor, 'Kyaw Zin', 5), $this->worker($contractor, 'Thura Oo', 5)];
        $renewal = $this->renewal($contractor, $workers, 'approved');
        [$aung, $kyaw] = $renewal->workers->modelKeys();
        // Applied for in the Special Pass tab after the renewal was keyed in, so not linked
        $kyawPass = $this->specialPass($contractor, $workers[1], today()->subDays(5));
        $ceo = User::factory()->ceo()->create();
        $staff = $this->staff();

        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal])
            ->call('startProgress', 'approved')
            ->assertSee("Special Pass {$kyawPass->application->reference_no} · Active")
            ->set("jimChoices.{$aung}", 'special_pass')->set("jimChoices.{$kyaw}", 'special_pass')
            ->call('submitToJim')->assertHasNoErrors();

        $lines = $renewal->workers()->get();
        $this->assertSame([['approved', 'special_pass', null], ['approved', 'special_pass', null], ['submitted', null, null]],
            $lines->map(fn ($line) => [$line->stage, $line->hold_reason, $line->special_pass_id])->all());
        $this->assertSame([1, 0], [SpecialPassApplication::count(), $ceo->notifications()->count()]);
        $this->assertSame('Submitted to FWCMS/JIM for Thura Oo. On hold: Aung Min (Special Pass), Kyaw Zin (Special Pass).', $renewal->logs()->value('remarks'));
    }

    public function test_an_application_made_in_the_special_pass_tab_is_linked_to_a_renewal_not_yet_at_jim_and_shows_it(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $aung = $this->worker($contractor, 'Aung Min', 5);
        $kyaw = $this->worker($contractor, 'Kyaw Zin', 5);
        $draft = $this->renewal($contractor, [$aung]);
        $withJim = $this->renewal($contractor, [$kyaw], 'submitted');
        $staff = $this->staff();

        Livewire::actingAs($staff)->test(SpecialPassCreate::class, ['contractor' => $contractor])
            ->set('reason', 'FOMEMA appeal')->set('workerIds', [(string) $aung->id, (string) $kyaw->id])->call('submit')->assertHasNoErrors();

        // Only where the worker hasn't gone to JIM yet
        $application = SpecialPassApplication::sole();
        $this->assertSame($application->passes->firstWhere('worker_id', $aung->id)->id, $draft->workers->sole()->fresh()->special_pass_id);
        $this->assertNull($withJim->workers->sole()->fresh()->special_pass_id);
        $this->assertSame("Linked Aung Min to their Special Pass {$application->reference_no}, applied for in the contractor's Special Pass tab.", $draft->logs()->value('remarks'));

        // The application shows the renewal, opened from there by staff who open Renewal
        Livewire::actingAs($staff)->test(ContractorShow::class, ['contractor' => $contractor])->call('viewApplication', $application->id)
            ->assertSeeHtml(route('renewals.show', ['renewal' => $draft, 'tab' => 'workers']))->assertSee($draft->workorder_no)->assertDontSee($withJim->workorder_no);
        $noRenewal = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['contractor']]);
        Livewire::actingAs($noRenewal)->test(ContractorShow::class, ['contractor' => $contractor])->call('viewApplication', $application->id)
            ->assertSee('PLKS renewal')->assertSee($draft->workorder_no)->assertDontSeeHtml(route('renewals.show', ['renewal' => $draft, 'tab' => 'workers']));
    }

    public function test_each_step_is_for_the_workers_ticked_and_the_renewal_completes_with_its_last_worker(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', 5), $this->worker($contractor, 'Kyaw Zin', 5), $this->worker($contractor, 'Thura Oo', 5)],
            'paid', ['jim_submitted_at' => today()->subDays(20), 'paid_at' => today()->subDays(10)]);
        [$aung, $kyaw, $thura] = $renewal->workers->modelKeys();
        $staff = $this->staff();
        $stages = fn () => $renewal->workers()->pluck('stage')->all();

        // JIM's results as they come back: one not back yet stays with JIM
        Livewire::actingAs($staff)->test(RecordJimResult::class, ['renewal' => $renewal])
            ->set('outcomes', [$aung => 'pending', $kyaw => 'pending', $thura => 'pending'])->call('submit')
            ->assertHasErrors(['outcomes' => "Record at least one worker's result. The others stay with JIM."])
            ->set("outcomes.{$aung}", 'renewed')->set("outcomes.{$kyaw}", 'renewed')
            ->set('actionDate', today()->subDays(11)->toDateString())->call('submit')->assertHasErrors('actionDate')
            ->set('actionDate', today()->subDays(2)->toDateString())->call('submit')->assertHasNoErrors();
        $this->assertSame(['jim_received', 'jim_received', 'paid'], $stages());
        $this->assertSame(['paid', 2], [$renewal->fresh()->status, $renewal->fresh()->renewed_count]);
        $this->assertSame('Received from JIM: 2 of 2 permits renewed.', $renewal->logs()->value('remarks'));

        // The green card processed for the one ticked, from the day JIM's result came back; paid by the employer, the pass is next
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->assertSee('Next: Request green card payment · Aung Min and Kyaw Zin')->assertSee('Next: Record JIM result · Thura Oo')
            ->call('startProgress', 'jim_received')->assertSet('progressIds', [(string) $aung, (string) $kyaw])
            ->set('progressIds', [])->call('processGreenCards')->assertHasErrors(['progressIds' => 'Tick at least one worker.'])
            ->set('progressIds', [(string) $thura])->call('processGreenCards')->assertHasErrors('progressIds.0')
            ->set('progressIds', [(string) $aung])->set('actionDate', today()->subDays(3)->toDateString())->call('processGreenCards')->assertHasErrors('actionDate')
            ->set('actionDate', today()->subDay()->toDateString())->call('processGreenCards')->assertHasNoErrors();
        $this->assertSame(['gc_processed', 'jim_received', 'paid'], $stages());

        // The temporary pass, from the day it was processed
        $page->assertSee('Next: Record CIDB temporary pass · Aung Min')
            ->call('startProgress', 'gc_processed')->assertSet('progressIds', [(string) $aung])
            ->set('actionDate', today()->subDays(2)->toDateString())->call('recordTp')->assertHasErrors('actionDate')
            ->set('actionDate', today()->toDateString())->set('cardValidUntil', today()->toDateString())->call('recordTp')->assertHasErrors(['cardValidUntil' => 'after'])
            ->set('cardValidUntil', $validUntil = today()->addYear()->toDateString())->call('recordTp')->assertHasNoErrors();
        $this->assertSame(['tp_received', 'jim_received', 'paid'], $stages());
        $this->assertSame('CIDB temporary pass (TP CIDB) received for Aung Min. Green card valid until '.today()->addYear()->format('d M Y').'.', $renewal->logs()->value('remarks'));
        // The date on the TP goes on the record of the worker it came for, no one else's
        $this->assertSame([$validUntil, null], [PermitRenewalWorker::find($aung)->labourWorker->green_card_expires_at?->toDateString(), PermitRenewalWorker::find($kyaw)->labourWorker->green_card_expires_at?->toDateString()]);

        // Told and handed back alone: the others don't wait
        $page->call('startProgress', 'tp_received')->set('toldVia', 'phone')->call('tellContractor')->assertHasNoErrors()
            ->call('startProgress', 'contractor_told')->call('handOver')->assertHasNoErrors()
            ->set('tab', 'approval')->assertSeeInOrder(['Handed over', '1 of 3 done', $staff->name]);
        $this->assertSame(['completed', 'jim_received', 'paid'], $stages());
        $this->assertSame(['paid', false], [$renewal->fresh()->status, $renewal->fresh()->isDone()]);
        $this->assertSame('Passports handed back at the counter for Aung Min.', $renewal->logs()->value('remarks'));

        // The last back from JIM, not renewed: no temporary pass, the passport goes back with the others'
        Livewire::actingAs($staff)->test(RecordJimResult::class, ['renewal' => $renewal->fresh()])
            ->assertSet('outcomes', [$thura => 'renewed'])
            ->set("outcomes.{$thura}", 'not_renewed')->set("outcomeNotes.{$thura}", 'FOMEMA unsuitable.')->call('submit')->assertHasNoErrors();
        $this->assertSame(['completed', 'jim_received', 'tp_received'], $stages());

        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->call('startProgress', 'jim_received')->call('processGreenCards')->assertHasNoErrors()
            ->call('startProgress', 'gc_processed')->set('cardValidUntil', today()->addYear()->toDateString())->call('recordTp')->assertHasNoErrors()
            ->call('startProgress', 'tp_received')->assertSet('progressIds', [(string) $kyaw, (string) $thura])->set('toldVia', 'phone')->call('tellContractor')->assertHasNoErrors()
            ->call('startProgress', 'contractor_told')->call('handOver')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame(['completed', 2, true], [$renewal->status, $renewal->renewed_count, $renewal->isDone()]);
        $this->assertSame('Passports handed back at the counter for Kyaw Zin and Thura Oo. Renewal completed.', $renewal->logs()->value('remarks'));
    }

    public function test_a_worker_still_to_submit_is_left_out_with_the_reason_and_their_status_as_for_a_permit_not_renewed(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $leaving = $this->worker($contractor, 'Thura Oo', -10, ['substatus' => 'Permit Expired']);
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', 5), $leaving]);
        [$aung, $thura] = $renewal->workers->modelKeys();
        $staff = $this->holding('operation', 'Aida Kamaruddin');
        $this->processed($renewal, $staff)->update(['status' => 'approved']);
        $renewal->workers()->update(['stage' => 'approved']);
        $renewal->workers()->whereKey($thura)->update(['hold_reason' => 'senarai_syak', 'held_at' => today()->subDays(20)]);
        $this->assertSame('Renewal In-Progress', $leaving->fresh()->substatus);

        // Draft-only changes stay closed; a worker already with JIM can't be left out
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()]);
        $page->call('editWorker', $thura)->assertStatus(400);
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->call('confirmRemove', $thura)->assertSet('substatusAfter', 'Permit Expired')
            ->call('removeWorker')->assertHasErrors(['actionReason' => 'Give the reason, for the tracking log.'])
            ->set('actionReason', 'Senarai Syak: Immigration would not clear him.')->call('removeWorker')->assertHasNoErrors();

        $line = $renewal->workers()->find($thura);
        $this->assertSame(['not_submitted', 'Senarai Syak: Immigration would not clear him.', 'tp_received'], [$line->outcome, $line->outcome_note, $line->stage]);
        $this->assertSame(['active', 'Permit Expired'], [$leaving->fresh()->status, $leaving->fresh()->substatus]);
        $this->assertSame('Thura Oo ('.$line->passport_no.') will not be submitted to FWCMS/JIM: Senarai Syak: Immigration would not clear him.', $renewal->logs()->value('remarks'));
        $this->assertSame([0, 'approved'], [PermitRenewal::followUp('held')->count(), $renewal->fresh()->status]);

        $page->call('startProgress', 'approved')->assertSet('jimChoices', [$aung => 'submit'])->call('submitToJim')->assertHasNoErrors();
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])->call('confirmRemove', $aung)->assertStatus(400);
    }

    public function test_a_renewal_from_eclab_needs_only_its_payment_ref_and_is_completed_by_uploading_the_epass_and_tp_to_eclab(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $workers = [$this->worker($contractor, 'Aung Min', 20)];
        $draft = $this->renewal($contractor, $workers, attributes: ['eclab_no' => 'eCLAB-2921', 'documents_received' => null, 'receipt_no' => null]);

        // No counter documents: only the payment's ref. no. is needed before it is processed
        $this->assertSame('Key in the e-CLAB payment ref. no. first.', $draft->processProblem());
        Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $draft])->set('tab', 'documents')
            ->assertSee('Paid in e-CLAB')->assertSee('Not needed')->assertDontSee('Original passport')->assertDontSee('Jabatan Imigresen')
            ->set('receiptNo', 'OR-L-123456-1234')->assertHasNoErrors();
        $this->assertNull($draft->fresh()->processProblem());
        foreach (['received.passport' => today()->toDateString(), 'fees' => ['clab']] as $field => $value) {
            Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $draft->fresh()])->set($field, $value)->assertStatus(400);
        }
        $this->assertSame(['OR-L-123456-1234', null, null], [$draft->fresh()->receipt_no, $draft->fresh()->fees, $draft->fresh()->documents_received]);

        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin', 20)], 'jim_received', ['eclab_no' => 'eCLAB-2922', 'jim_received_at' => today()->subDay()]);
        $staff = $this->staff();
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal]);

        $page->call('startProgress', 'jim_received')->call('processGreenCards')->assertHasNoErrors()
            ->call('startProgress', 'gc_processed')->set('cardValidUntil', today()->addYear()->toDateString())->call('recordTp')->assertHasNoErrors()->assertSee('Next: Upload to e-CLAB');
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])->call('tellContractor')->assertStatus(400);
        $page->call('startProgress', 'tp_received')->call('uploadToEclab')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame(['completed', today()->toDateString(), $staff->name], [$renewal->status, $renewal->completed_at->toDateString(), $renewal->completed_by]);
        $this->assertSame(['completed', null], [$renewal->workers[0]->stage, $renewal->workers[0]->handover_type]);
        $this->assertSame('ePass and CIDB temporary pass uploaded to e-CLAB (eCLAB-2922). Renewal completed.', $renewal->logs()->value('remarks'));
        $this->assertSame([$staff->name, 'ePass and CIDB temporary pass uploaded to e-CLAB (eCLAB-2922). Renewal completed.'], [$renewal->done_by, $renewal->done_note]);
    }

    public function test_the_contractor_is_asked_about_its_runaway_workers_with_the_epass_and_each_answer_is_recorded(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $runaway = ['status' => 'inactive', 'substatus' => 'Runaway'];
        $budi = $this->worker($contractor, 'Budi Santoso', -90, $runaway + ['nationality' => 'Indonesia']);
        $aung = $this->worker($contractor, 'Aung Ko', -90, $runaway);
        $sone = $this->worker($contractor, 'Sone Vilay', -90, $runaway + ['nationality' => 'Laos']);
        $this->worker($this->contractor('Lain Bina Sdn. Bhd.'), 'Other Runaway', -90, $runaway);
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin', 5)], 'tp_received', ['tp_received_at' => today()->subDay()]);
        $staff = $this->staff();
        $asked = fn () => RunawayCheck::where('permit_renewal_id', $renewal->id)->orderBy('worker_id')->pluck('answer', 'worker_id')->all();

        // Told the ePass is ready, the contractor is asked about its runaway workers, each with its Cancel Permit fee
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal])
            ->call('startProgress', 'tp_received')
            ->assertSet('runawayAnswers', [$aung->id => '', $budi->id => '', $sone->id => ''])
            // SKIM's email asks them itself; only one sent outside SKIM, or a call, is recorded here
            ->call('tellContractor')->assertHasErrors('toldVia')->set('toldVia', 'email')
            ->assertSeeInOrder(['Runaway workers', 'Aung Ko', 'RM 750.00', 'Budi Santoso', 'RM 250.00', 'Sone Vilay', 'fee not set'])
            ->assertDontSee('Other Runaway')
            ->set("runawayAnswers.{$budi->id}", 'with_contractor')->set("runawayAnswers.{$aung->id}", 'left_contractor')
            ->set("runawayAnswers.{$sone->id}", 'gone')->call('tellContractor')->assertHasErrors("runawayAnswers.{$sone->id}")
            ->set("runawayAnswers.{$sone->id}", '')->call('tellContractor')->assertHasNoErrors();

        // Still with it: Hired again. No longer with it: still Runaway, its Cancel Permit due. No answer yet: awaited.
        $this->assertSame([$budi->id => 'with_contractor', $aung->id => 'left_contractor', $sone->id => null], $asked());
        $this->assertSame(['active', 'Hired', "Mega Bina Sdn. Bhd. said the worker is still with them (PLKS renewal {$renewal->workorder_no})."],
            [$budi->fresh()->status, $budi->fresh()->substatus, $budi->statusChanges()->value('reason')]);
        $this->assertSame(['inactive', 'Runaway'], [$aung->fresh()->status, $aung->fresh()->substatus]);
        $this->assertSame(['ePass emailed to the contractor. Passports ready to collect.',
            "Asked Mega Bina Sdn. Bhd. about its runaway workers: Aung Ko ({$aung->passport_no}), Budi Santoso ({$budi->passport_no}) and Sone Vilay ({$sone->passport_no}). "
            ."Still with their contractor, set back to Hired: Budi Santoso ({$budi->passport_no}). "
            ."No longer with their contractor: Aung Ko ({$aung->passport_no}). Cancel Permit due once the police report and fee are in."],
            $renewal->logs()->take(2)->pluck('remarks')->all());
        $logged = ActivityLog::where('subject_type', $aung->getMorphClass())->where('subject_id', $aung->id)->get()->first(fn (ActivityLog $log) => isset($log->fields['runaway_check']));
        $this->assertSame([null, 'Mega Bina Sdn. Bhd.: No longer with them ('.today()->format('d M Y').')'], $logged->fields['runaway_check']);

        // Its Cancel Permit is due in Labour > Change Status
        $due = fn () => Livewire::actingAs($staff)->test(ChangeStatus::class)->set('reportDue', true)->set('cancelPermitDue', true)->assertSet('reportDue', false)
            ->instance()->workers->pluck('name')->all();
        $this->assertSame(['Aung Ko'], $due());

        // The answer still awaited comes later, on the renewal page
        $page = Livewire::actingAs($staff)->withQueryParams(['tab' => 'workers'])->test(Show::class, ['renewal' => $renewal->fresh()])
            ->assertSee('Awaiting Mega Bina Sdn. Bhd.')
            ->assertSeeInOrder(['Runaway workers', 'Aung Ko', 'No longer with them', 'Cancel Permit due', 'Sone Vilay', 'Awaiting answer', 'Budi Santoso', 'Still with them', 'Set back to Hired'])
            ->call('startRunawayAnswers')->assertSet('runawayAnswers', [$sone->id => ''])
            ->call('saveRunawayAnswers')->assertHasErrors(['runawayAnswers' => 'Choose at least one answer. The others wait for theirs.'])
            ->set("runawayAnswers.{$sone->id}", 'with_contractor')->call('saveRunawayAnswers')->assertHasNoErrors()
            ->assertDontSee('Awaiting Mega Bina Sdn. Bhd.');
        $this->assertSame(['active', 'Hired'], [$sone->fresh()->status, $sone->fresh()->substatus]);
        $this->assertSame([$budi->id => 'with_contractor', $aung->id => 'left_contractor', $sone->id => 'with_contractor'], $asked());
        $this->assertSame("Still with their contractor, set back to Hired: Sone Vilay ({$sone->passport_no}).", $renewal->logs()->value('remarks'));
        $page->call('startRunawayAnswers')->assertStatus(400);

        // Its next renewal names the one no longer with it, but doesn't ask again
        $next = $this->renewal($contractor, [$this->worker($contractor, 'Thura Oo', 5)], 'tp_received', ['tp_received_at' => today()]);
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $next])->call('startProgress', 'tp_received')
            ->assertSet('runawayAnswers', [])->set('toldVia', 'phone')->assertSee('Aung Ko: no longer with them, the police report and Cancel Permit fee still to come.')
            ->call('tellContractor')->assertHasNoErrors();
        $this->assertSame(1, $aung->runawayChecks()->count());

        // Once its permit is cancelled, it is no longer due
        Livewire::actingAs($staff)->test(ChangeStatus::class)->call('toggle', $aung->id)->set('newSubstatus', Worker::CANCEL_PERMIT_SUBSTATUS)->set('reason', 'OR110721-KL')
            ->call('reviewSelection')->assertHasNoErrors()->call('applyChanges');
        $this->assertSame([], $due());
    }

    public function test_the_contractor_is_not_asked_about_a_runaway_worker_who_is_back_with_it(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $runaway = ['status' => 'inactive', 'substatus' => 'Runaway'];
        $back = $this->worker($contractor, 'Aung Ko', -90, $runaway);
        $elsewhere = $this->worker($contractor, 'Budi Santoso', -90, $runaway);
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin', 5)], 'tp_received', ['tp_received_at' => today()->subDay()]);
        $staff = $this->staff();
        $page = fn () => Livewire::actingAs($staff)->withQueryParams(['tab' => 'workers'])->test(Show::class, ['renewal' => $renewal->fresh()]);

        $page()->call('startProgress', 'tp_received')->assertSet('runawayAnswers', [$back->id => '', $elsewhere->id => ''])
            ->set('toldVia', 'phone')->call('tellContractor')->assertHasNoErrors()->assertSee('Awaiting Mega Bina Sdn. Bhd.\'s answer · Aung Ko and Budi Santoso');

        // Both came back through VDR, on a new record: one to this contractor, the other to another
        $back->cameBackAs()->associate($this->worker($contractor, 'Aung Ko', 300, ['passport_no' => $back->passport_no]))->save();
        $elsewhere->cameBackAs()->associate($this->worker($this->contractor('Beta Bina'), 'Budi Santoso', 300, ['passport_no' => $elsewhere->passport_no]))->save();
        $answers = $page()->assertSee('Awaiting Mega Bina Sdn. Bhd.\'s answer · Budi Santoso')->call('startRunawayAnswers')->assertSet('runawayAnswers', [$elsewhere->id => ''])
            ->set("runawayAnswers.{$elsewhere->id}", 'with_contractor')->call('saveRunawayAnswers');
        $this->assertSame('Budi Santoso: came back as a new worker, now at Beta Bina, so this old record stays inactive.', $answers->errors()->first('runawayAnswers'));
        $answers->set("runawayAnswers.{$elsewhere->id}", 'left_contractor')->call('saveRunawayAnswers')->assertHasNoErrors()->assertDontSee('Awaiting Mega Bina');
        $this->assertSame(['Runaway', 'Runaway'], [$back->fresh()->substatus, $elsewhere->fresh()->substatus]);
    }

    public function test_a_worker_who_came_back_and_ran_away_again_is_asked_about_on_their_latest_record_alone(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $runaway = ['status' => 'inactive', 'substatus' => 'Runaway'];
        $old = $this->worker($contractor, 'Aung Ko', -90, $runaway);
        $latest = $this->worker($contractor, 'Aung Ko', 200, [...$runaway, 'passport_no' => $old->passport_no]);
        $old->cameBackAs()->associate($latest)->save();
        // On a new passport since they came back
        Worker::replacing('Edit Worker', fn () => $latest->update(['passport_no' => 'MP900001']));
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin', 5)], 'tp_received', ['tp_received_at' => today()->subDay()]);

        Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $renewal])->call('startProgress', 'tp_received')->assertSet('runawayAnswers', [$latest->id => ''])
            ->set("runawayAnswers.{$latest->id}", 'with_contractor')->set('toldVia', 'phone')->call('tellContractor')->assertHasNoErrors();

        $this->assertSame([['inactive', 'Runaway'], ['active', 'Hired']], array_map(fn (Worker $worker) => [$worker->fresh()->status, $worker->fresh()->substatus], [$old, $latest]));
    }

    public function test_from_eclab_the_contractor_is_asked_about_its_runaway_workers_when_the_epass_goes_to_eclab(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $aung = $this->worker($contractor, 'Aung Ko', -90, ['status' => 'inactive', 'substatus' => 'Runaway']);
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin', 20)], 'tp_received', ['eclab_no' => 'eCLAB-2922', 'tp_received_at' => today()->subDay()]);

        Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $renewal])
            ->call('startProgress', 'tp_received')->assertSet('runawayAnswers', [$aung->id => ''])
            ->set("runawayAnswers.{$aung->id}", 'left_contractor')->call('uploadToEclab')->assertHasNoErrors();

        $this->assertSame(['left_contractor', 'completed'], [$aung->runawayChecks()->sole()->answer, $renewal->fresh()->status]);
        $this->assertSame('ePass and CIDB temporary pass uploaded to e-CLAB (eCLAB-2922). Renewal completed.', $renewal->logs()->value('remarks'));
    }

    public function test_the_notify_contractor_email_is_copied_to_the_templates_cc(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin', 5)], 'tp_received', ['tp_received_at' => today()->subDay()]);
        $staff = $this->staff();
        $open = fn (User $user) => Livewire::actingAs($user->fresh())->test(NotifyEmail::class, ['renewal' => $renewal]);
        // Aida's own version, saved before templates had a CC
        $aida = User::factory()->create(['name' => 'Aida Kamaruddin', 'role' => User::ROLE_STAFF, 'email_templates' => [
            'notify_contractor_ready' => ['subject' => 'Your passports', 'body' => 'Hi {pic_name}', 'changed_at' => now()->toDateTimeString()],
        ]]);

        // None until the template has one; only email addresses, kept separated by commas
        $page = $open($staff)->assertSet('cc', '')->set('tab', 'template')->assertSet('templateCc', '')
            ->set('templateCc', 'ops@example.com, finance')->call('saveTemplate')->assertHasErrors('templateCc');
        $this->assertSame('finance: not an email address. Separate several addresses with a comma.', $page->errors()->first('templateCc'));
        $page->set('templateCc', ' ops@example.com;finance@example.com  ops@example.com')->call('saveTemplate')->assertHasNoErrors()
            ->assertSet('templateCc', 'ops@example.com, finance@example.com')->assertSet('cc', 'ops@example.com, finance@example.com')
            // SKIM's own template has no CC to put back
            ->call('restoreTemplate')->assertSet('templateCc', 'ops@example.com, finance@example.com')
            // Changed for this email only, until it is written again
            ->set('cc', 'hod@example.com')->call('startAgain')->assertSet('cc', 'ops@example.com, finance@example.com');

        // Everyone's CC in a version saved without one, until it is saved with its own, or none
        $open($aida)->assertSet('source', 'mine')->assertSet('subject', 'Your passports')->assertSet('cc', 'ops@example.com, finance@example.com')
            ->set('templateCc', '')->call('saveTemplate')->assertHasNoErrors()->assertSet('cc', '')
            ->set('source', 'everyone')->assertSet('cc', 'ops@example.com, finance@example.com');
        $open($aida)->assertSet('source', 'mine')->assertSet('cc', '');
    }

    public function test_notify_contractor_opens_the_email_on_hold_while_the_contractor_has_runaway_workers_else_ready(): void
    {
        ListOption::inList('nationalities')->update(['cancel_permit_fee' => null]);
        ListOption::inList('nationalities')->whereIn('value', ['Indonesia', 'Thailand'])->update(['cancel_permit_fee' => 250]);
        ListOption::inList('nationalities')->where('value', 'Vietnam')->update(['cancel_permit_fee' => 1500]);
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $runaway = ['status' => 'inactive', 'substatus' => 'Runaway'];
        $budi = $this->worker($contractor, 'Budi Santoso', -90, $runaway + ['nationality' => 'Indonesia']);
        $aung = $this->worker($contractor, 'Aung Ko', -90, $runaway);
        $aung->runawayChecks()->create(['contractor_id' => $contractor->id, 'asked_on' => today()->subMonth(), 'asked_by' => 'Nurul Nadia',
            'answer' => 'left_contractor', 'answered_on' => today()->subMonth(), 'answered_by' => 'Nurul Nadia']);
        $kyaw = $this->worker($contractor, 'Kyaw Zin', 5);
        $thura = $this->worker($contractor, 'Thura Oo', 5);
        $renewal = $this->renewal($contractor, [$kyaw, $thura], 'tp_received', ['tp_received_at' => today()->subDay()]);
        $renewal->workers()->where('worker_id', $kyaw->id)->update(['outcome' => 'renewed', 'new_passport_no' => 'A04103260', 'new_permit_expires_at' => '2027-12-27']);
        $renewal->workers()->where('worker_id', $thura->id)->update(['outcome' => 'not_renewed']);
        $runningNo = Str::before($renewal->workorder_no, '/');
        $staff = $this->staff();
        $url = route('renewals.notify-email', $renewal);

        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal])->call('startProgress', 'tp_received')->call('writeEmail')->assertRedirect($url);

        // On hold while the contractor has Runaway workers, those asked about before too; the ePass and TP only for the worker renewed
        $hold = strtr(NotifyContractorEmail::HOLD_BODY, [
            '{ready_passports}' => 'two (2) ready passports',
            // The new permit's expiry; for the one not renewed, the last permit's, not the date applied for
            '{ready_workers}' => "Kyaw Zin\tA04103260\tPLKS expiry: 27 Dec 2027\nThura Oo\t{$thura->passport_no}\tPLKS expiry: ".today()->addDays(5)->format('d M Y').' (not renewed)',
            '{runaway_count}' => '2 workers',
            '{runaway_workers}' => "{$aung->passport_no}\tAung Ko\n{$budi->passport_no}\tBudi Santoso",
            '{cancel_permit_fees}' => "RM250.00 – Indonesia / Thailand\nRM1,500.00 – Vietnam",
        ]);
        $page = Livewire::actingAs($staff)->test(NotifyEmail::class, ['renewal' => $renewal])
            ->assertSet('kind', 'hold')
            ->assertSet('to', 'office@example.com')
            ->assertSet('subject', "PASSPORT READY HOLD - {$runningNo} Mega Bina Sdn. Bhd.")
            ->assertSet('message', $hold)
            ->assertSee('ePass of Kyaw Zin')->assertDontSee('ePass of Thura Oo')
            ->assertSee('Borang Bayaran Atas Talian')
            // Staff change it as they like; Start again writes it from the template again
            ->set('message', 'Dear Sir/Madam, your passports are ready.')->call('startAgain')->assertSet('message', $hold);
        $page->call('downloadPaymentForm')->assertFileDownloaded('Borang Bayaran Atas Talian.pdf');

        // Ready, for a contractor with no Runaway workers: no payment form
        $plainContractor = $this->contractor('Jaya Teknik Sdn. Bhd.', ['pic_name' => '']);
        $minThu = $this->worker($plainContractor, 'Min Thu', 5);
        $plain = $this->renewal($plainContractor, [$minThu], 'tp_received', ['tp_received_at' => today()->subDay()]);
        $plainRunningNo = Str::before($plain->workorder_no, '/');
        $minThuLine = "Min Thu\t{$minThu->passport_no}\tPLKS expiry: ".today()->addDays(5)->addYearNoOverflow()->format('d M Y');
        Livewire::actingAs($staff)->test(NotifyEmail::class, ['renewal' => $plain])
            ->assertSet('kind', 'ready')
            ->assertSet('subject', "PASSPORT READY - {$plainRunningNo} Jaya Teknik Sdn. Bhd.")
            ->assertSet('message', strtr(NotifyContractorEmail::READY_BODY, ['{ready_passports}' => 'one (1) ready passport', '{ready_workers}' => $minThuLine]))
            ->assertSee('ePass of Min Thu')->assertDontSee('Borang Bayaran Atas Talian');

        // The PIC changes either email's template on the same page, for every renewal and everyone: only variables SKIM knows, no list in the subject
        $page = Livewire::actingAs($staff)->test(NotifyEmail::class, ['renewal' => $renewal])->set('tab', 'template')
            ->assertSet('editingKind', 'hold')->assertSet('templateBody', NotifyContractorEmail::HOLD_BODY)->assertSee('SKIM\'s own, not changed yet.')
            ->set('editingKind', 'ready')->assertSet('templateBody', NotifyContractorEmail::READY_BODY)
            ->set('templateSubject', 'Passports for {ready_workers}')->set('templateBody', "Dear {pic},\n\n{ready_workers}")->call('saveTemplate')
            ->assertHasErrors(['templateSubject', 'templateBody']);
        $this->assertSame(['{ready_workers}: a list goes in the message only.', '{pic}: not a variable SKIM knows. Pick from Variables.'],
            [$page->errors()->first('templateSubject'), $page->errors()->first('templateBody')]);
        // Not this renewal's email: it isn't written again
        $page->set('templateSubject', 'Passports ready: {workorder_no}')
            ->set('templateBody', "Dear {pic_name},\r\n\r\nReady:\r\n{ready_workers}\r\n\r\nNot renewed:\r\n{not_renewed_workers}\r\n\r\nFrom {sender}")
            ->call('saveTemplate')->assertHasNoErrors()->assertSet('message', $hold);
        $this->assertSame(['Passports ready: {workorder_no}', NotifyContractorEmail::HOLD_SUBJECT],
            [NotifyContractorEmail::shared('ready')['subject'], NotifyContractorEmail::shared('hold')['subject']]);
        // A paragraph with a variable that has nothing for the renewal is left out
        $other = User::factory()->create(['name' => 'Aida Kamaruddin', 'role' => User::ROLE_STAFF]);
        Livewire::actingAs($other)->test(NotifyEmail::class, ['renewal' => $plain])
            ->assertSet('templateSubject', 'Passports ready: {workorder_no}')->assertSee('Last changed by Nurul Nadia on '.today()->format('d M Y').'.')
            ->assertSet('message', "Dear Sir/Madam,\n\nReady:\n{$minThuLine}\n\nFrom Aida Kamaruddin");
        // SKIM's own template comes back in the form, saved only with Save template
        $this->actingAs($staff);
        $page->call('restoreTemplate')->assertSet('templateBody', NotifyContractorEmail::READY_BODY);
        $this->assertSame('Passports ready: {workorder_no}', NotifyContractorEmail::shared('ready')['subject']);

        // Each one can make their own version from everyone's, used by them only
        Livewire::actingAs($other)->test(NotifyEmail::class, ['renewal' => $plain])->set('tab', 'template')
            ->set('editing', 'mine')->assertSet('templateSubject', 'Passports ready: {workorder_no}')->assertSee('You have no version of your own yet.')
            ->set('templateSubject', 'Your passports: {workorder_no}')->set('templateBody', "Hi {pic_name},\n\n{ready_workers}\n\n{sender}")
            ->call('saveTemplate')->assertHasNoErrors()
            ->assertSet('source', 'mine')->assertSet('message', "Hi Sir/Madam,\n\n{$minThuLine}\n\nAida Kamaruddin");
        $this->assertSame('Passports ready: {workorder_no}', NotifyContractorEmail::shared('ready')['subject']);
        Livewire::actingAs($staff)->test(NotifyEmail::class, ['renewal' => $plain])
            ->assertSet('subject', "Passports ready: {$plain->workorder_no}")
            // One without a version of their own has only everyone's
            ->set('source', 'mine')->assertSet('source', 'everyone');
        // Opened again, theirs is used for that email only, or everyone's if they choose; deleted, everyone's again
        Livewire::actingAs($other->fresh())->test(NotifyEmail::class, ['renewal' => $renewal])->assertSet('source', 'everyone');
        Livewire::actingAs($other->fresh())->test(NotifyEmail::class, ['renewal' => $plain])
            ->assertSet('source', 'mine')->assertSet('subject', "Your passports: {$plain->workorder_no}")
            ->set('source', 'everyone')->assertSet('subject', "Passports ready: {$plain->workorder_no}")
            ->set('source', 'mine')->set('tab', 'template')->assertSet('editing', 'mine')->assertSet('templateSubject', 'Your passports: {workorder_no}')
            ->call('deleteOwnTemplate')->assertSet('source', 'everyone')->assertSet('subject', "Passports ready: {$plain->workorder_no}");
        $this->assertNull(NotifyContractorEmail::own($other->fresh(), 'ready'));

        // Only for a counter renewal with workers whose ePass is ready, and for those who can change renewals
        $this->actingAs($staff)->get($url)->assertOk()->assertSee('Notify Contractor by Email');
        $this->actingAs(User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['renewal']]))->get($url)->assertForbidden();
        $eclab = $this->renewal($contractor, [$this->worker($contractor, 'Min Thu', 5)], 'tp_received', ['eclab_no' => 'eCLAB-2923']);
        $notReady = $this->renewal($contractor, [$this->worker($contractor, 'Zaw Win', 5)], 'jim_received');
        $this->actingAs($staff)->get(route('renewals.notify-email', $eclab))->assertNotFound();
        $this->actingAs($staff)->get(route('renewals.notify-email', $notReady))->assertNotFound();
    }

    public function test_documents_uploaded_to_the_application_are_for_it_only_or_go_on_the_workers_records_too(): void
    {
        Storage::fake();
        $pdf = fn (string $name) => UploadedFile::fake()->create($name, 200, 'application/pdf');
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $aung = $this->worker($contractor, 'Aung Min', 20);
        $kyaw = $this->worker($contractor, 'Kyaw Zin', 20);
        $renewal = $this->renewal($contractor, [$aung, $kyaw]);
        [$aungLine, $kyawLine] = $renewal->workers;
        $staff = $this->staff();

        // Each file is for the application only at first; the worker whose passport no. is in its name is picked for it
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal])
            ->set('incoming', [$pdf("PLKS {$aung->passport_no}.pdf"), $pdf('FOMEMA results.pdf'), UploadedFile::fake()->create('Letter.docx', 50, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')])
            ->assertSet('fileFor', ['renewal', 'renewal', 'renewal'])
            ->assertSet('fileWorkers', [[(string) $aungLine->id], [], []])
            ->assertSet('fileTypes', ['permit', 'medical', 'other'])
            // For workers: a PDF or an image only, the workers named, and what an Other is
            ->set('fileFor.0', 'workers')->set('fileFor.1', 'workers')->set('fileFor.2', 'workers')->set('fileTypes.1', 'other')
            ->call('uploadDocuments')->assertHasErrors(['fileFor.2', 'fileWorkers.1', 'fileNotes.1'])
            ->set('fileFor.2', 'renewal')->set('fileTypes.1', 'medical')->set('fileWorkers.1', [(string) $aungLine->id, (string) $kyawLine->id])
            ->call('uploadDocuments')->assertHasNoErrors();

        [$permit, $medical, $letter] = [
            $renewal->documents()->where('file_name', "PLKS {$aung->passport_no}.pdf")->sole(),
            $renewal->documents()->where('file_name', 'FOMEMA results.pdf')->sole(),
            $renewal->documents()->where('file_name', 'Letter.docx')->sole(),
        ];
        Storage::assertExists([$permit->path, $medical->path, $letter->path]);
        $this->assertSame("3 documents uploaded: PLKS {$aung->passport_no}.pdf (on the record of Aung Min, as Work permit (PLKS)), "
            .'FOMEMA results.pdf (on the record of Aung Min and Kyaw Zin, as Medical (FOMEMA)), Letter.docx.', $renewal->logs()->value('remarks'));

        // On each worker's record, sharing the file rather than a copy, named as theirs are
        $onRecord = $aung->documents()->where('type', 'permit')->sole();
        $this->assertSame(["{$aung->passport_no}-PLKS-1.pdf", $permit->path, $permit->id, "From PLKS renewal {$renewal->workorder_no}", $staff->id],
            [$onRecord->file_name, $onRecord->path, $onRecord->renewal_document_id, $onRecord->description, $onRecord->uploaded_by_id]);
        $this->assertSame([$medical->path, $medical->path], [$aung->documents()->where('type', 'medical')->value('path'), $kyaw->documents()->where('type', 'medical')->value('path')]);
        $this->assertSame(0, $kyaw->documents()->where('type', 'permit')->count());
        $this->actingAs($staff)->get(route('renewals.show', ['renewal' => $renewal, 'tab' => 'documents']))
            ->assertSeeInOrder(['Application documents', 'Letter.docx', 'This application', 'FOMEMA results.pdf', 'Aung Min and Kyaw Zin', 'On their records as Medical (FOMEMA)']);
        $page->call('downloadDocument', $letter->id)->assertFileDownloaded('Letter.docx');

        // Deleted from the application, it stays on the workers' records, and so does its file
        $page->call('confirmDeleteDocument', $permit->id)->call('deleteDocument');
        $this->assertModelMissing($permit);
        Storage::assertExists($onRecord->path);
        $this->assertNull($onRecord->fresh()->renewal_document_id);
        $this->assertSame('Document deleted: PLKS '.$aung->passport_no.'.pdf. It stays on the record of Aung Min.', $renewal->logs()->value('remarks'));
        $page->call('confirmDeleteDocument', $letter->id)->call('deleteDocument');
        Storage::assertMissing($letter->path);
        // A worker's copy deleted keeps the file the application still uses
        $this->assertTrue($aung->documents()->where('type', 'medical')->sole()->fileIsShared());

        // Staff delete only what they uploaded; with Renewal view only, documents are downloaded only
        $other = User::factory()->create(['name' => 'Aida Kamaruddin', 'role' => User::ROLE_STAFF]);
        Livewire::actingAs($other)->test(Show::class, ['renewal' => $renewal->fresh()])->call('confirmDeleteDocument', $medical->id)->assertForbidden();
        $viewOnly = User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['renewal']]);
        Livewire::actingAs($viewOnly)->test(Show::class, ['renewal' => $renewal->fresh()])->call('downloadDocument', $medical->id)->assertFileDownloaded('FOMEMA results.pdf');
        Livewire::actingAs($viewOnly)->test(Show::class, ['renewal' => $renewal->fresh()])->call('uploadDocuments')->assertForbidden();
        // Not another renewal's to give out
        $another = $this->renewal($contractor, [$this->worker($contractor, 'Thura Oo', 20)]);
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $another])->call('downloadDocument', $medical->id)->assertNotFound();
        // Marked as done, it takes no more
        $renewal->update(['done_at' => now(), 'done_by' => $staff->name]);
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])->set('incoming', [$pdf('Late.pdf')])->call('uploadDocuments')->assertForbidden();
    }

    public function test_in_the_draft_a_worker_is_changed_or_taken_out_and_closing_frees_the_workers_for_another_renewal(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $staying = $this->worker($contractor, 'Aung Min', -3);
        $leaving = $this->worker($contractor, 'Kyaw Zin', 2);
        $renewal = $this->renewal($contractor, [$staying, $leaving]);
        [$first, $second] = $renewal->workers->modelKeys();
        $page = Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $renewal]);

        $page->call('editWorker', $first)
            ->assertSet('lastPermitDate', today()->subDays(3)->toDateString())
            ->set('newPassportNo', 'mp 900001 ')->set('newPermitDate', today()->subDays(5)->toDateString())
            ->call('saveWorker')->assertHasErrors(['newPassportExpiry', 'newPermitDate'])
            // Cleared with the date picker's x, which sends null along with the save, as the browser does
            ->update(calls: [['method' => 'saveWorker', 'params' => [], 'path' => '']], updates: ['newPassportExpiry' => null])
            ->assertHasErrors(['newPassportExpiry' => 'Pick the new passport\'s expiry date.'])
            ->set('newPassportExpiry', today()->addYears(5)->toDateString())
            // The permit had lapsed: a year from today at most
            ->set('newPermitDate', today()->addYear()->addDay()->toDateString())->call('saveWorker')
            ->assertHasErrors('newPermitDate')->assertSee('A work permit lasts a year: the new permit date can be at most '.today()->addYear()->format('d M Y').'.')
            ->set('newPermitDate', today()->addYear()->toDateString())
            ->call('saveWorker')->assertHasNoErrors();
        $this->assertSame('MP900001', $renewal->workers()->find($first)->new_passport_no);
        // Another record's no. is no new passport of theirs
        $page->call('editWorker', $first)->set('newPassportNo', $leaving->passport_no)->set('newPassportExpiry', today()->addYears(5)->toDateString())->call('saveWorker')
            ->assertHasErrors(['newPassportNo' => 'unique'])->assertSee('Another record in Labour has this passport no.');

        $page->call('confirmRemove', $second)->call('removeWorker');
        $this->assertSame([1, [$first]], [$renewal->fresh()->workers_count, $renewal->workers()->pluck('id')->all()]);

        $this->assertSame([$staying->id], PermitRenewal::workerIdsInOpenRenewals());
        $page->call('startClose')->set('actionReason', 'The contractor withdrew it.')->call('closeRenewal')->assertHasNoErrors();
        $this->assertSame([], PermitRenewal::workerIdsInOpenRenewals());
        $this->assertSame('Application closed: The contractor withdrew it.', $renewal->fresh()->done_note);

        // Once with JIM it can't be closed
        $submitted = $this->renewal($contractor, [$staying], 'submitted');
        Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $submitted])->call('startClose')->assertStatus(400);
    }

    public function test_the_list_shows_the_eclab_no_finds_renewals_by_worker_or_eclab_no_and_shows_those_waiting_for_you(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $ready = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)]);
        $sent = $this->processed($this->renewal($contractor, [$this->worker($contractor, 'Thura Oo', -3)]), $operation);
        $otherContractor = $this->contractor('Tiang Utama Bhd.');
        $other = $this->renewal($otherContractor, [$this->worker($otherContractor, 'Kyaw Zin', 2)], attributes: ['eclab_no' => 'eCLAB-2921', 'receipt_no' => null]);

        // To process: complete drafts only, for those on the list. To decide: in Notifications, for the step's approver
        Livewire::actingAs($operation)->test(Index::class)
            ->assertSee('1 renewal waiting for you')->assertDontSee('waiting for your decision')
            ->call('showWaiting')->assertSee($ready->workorder_no)->assertDontSee($sent->workorder_no)->assertDontSee($other->workorder_no);
        Livewire::actingAs($finance)->test(Index::class)
            ->assertSee('1 renewal waiting for your decision')->assertSeeHtml(route('notifications', ['tab' => 'approvals']))->assertDontSee('1 renewal waiting for you</');

        Livewire::actingAs($this->staff())->test(Index::class)
            ->assertDontSee('waiting for you')
            ->assertSee('eCLAB-2921')
            ->set('search', 'Kyaw Zin')->assertSee($other->workorder_no)->assertDontSee($ready->workorder_no)
            ->set('search', 'eCLAB-2921')->assertSee($other->workorder_no)->assertDontSee($ready->workorder_no);
    }

    public function test_the_list_gear_menu_picks_columns_and_exports_the_filtered_list(): void
    {
        Queue::fake();
        Storage::fake();
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $withJim = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', 5), $this->worker($contractor, 'Kyaw Zin', 5)], 'submitted', ['eclab_no' => 'eCLAB-2921']);
        $this->renewal($contractor, [$this->worker($contractor, 'Thura Oo', 5)]);
        $staff = $this->staff();
        $headings = fn () => preg_split('/\s*\n\s*/', trim(strip_tags(Str::after(Str::between(
            $this->actingAs($staff)->get(route('renewals.index'))->getContent(), '<thead', '</thead>'), '>'))));

        Livewire::actingAs($staff)->test(Index::class)
            ->call('startArrange')->set('picked', [...PermitRenewalList::DEFAULT_COLUMNS, 'clab_id', 'workorder_type'])->call('saveColumns');
        $this->assertSame(['Workorder no.', 'eCLAB no.', 'Contractor', 'Nationality', 'Workers', 'Renewed', 'Stage', 'Submitted', 'CLAB ID', 'Workorder type', 'Export', 'Edit columns'], $headings());

        // Only those with JIM: the bell says which
        Livewire::actingAs($staff)->test(Index::class)->set('stage', 'submitted')->call('export');
        Queue::pushed(ExportList::class)->sole()->handle();

        $notice = $staff->notifications()->sole();
        $this->assertSame('1 renewal (Stage: Submitted to FWCMS/JIM). The file is kept for 7 days.', $notice->data['text']);
        $csv = $this->get($notice->data['url'])->assertOk()->streamedContent();
        $this->assertSame([
            ['Workorder no.', 'eCLAB no.', 'Contractor', 'Nationality', 'Workers', 'Renewed', 'Stage', 'Submitted', 'CLAB ID', 'Workorder type'],
            [$withJim->workorder_no, 'eCLAB-2921', 'Mega Bina Sdn. Bhd.', 'Myanmar', '2', '', 'Submitted to FWCMS/JIM', today()->subDays(10)->toDateString(), $contractor->clab_id, 'Normal/PLKS'],
        ], array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\n", trim(Str::after($csv, "\xEF\xBB\xBF")))));
    }

    public function test_the_list_shows_each_applications_nationality(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $myanmar = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', 5), $this->worker($contractor, 'Kyaw Zin', 5)], attributes: ['submitted_at' => today()->subDay()]);
        $bangladesh = $this->renewal($contractor, [$this->worker($contractor, 'Rahim Uddin', 5, ['nationality' => 'Bangladesh'])], attributes: ['submitted_at' => today()]);

        Livewire::actingAs($this->staff())->test(Index::class)
            ->assertSeeInOrder(['Nationality', $bangladesh->workorder_no, 'Bangladesh', $myanmar->workorder_no, 'Myanmar']);
    }

    public function test_the_dashboard_counts_workers_due_for_counter_renewal_outside_a_renewal(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $this->worker($contractor, 'Aung Min', -3);
        $this->worker($contractor, 'Kyaw Zin', 5);
        $this->worker($contractor, 'Thura Oo', 30);
        $this->renewal($contractor, [$this->worker($contractor, 'Min Thu', 1)], 'submitted');
        $this->renewal($contractor, [$this->worker($contractor, 'Nay Lin', 1)], 'paid');
        // Submitted before SKIM asked for the Lanjutan: with JIM all the same
        $this->renewal($contractor, [$this->worker($contractor, 'Zin Ko', 1)], 'submitted')->workers()->update(['without_lanjutan' => true]);
        $this->renewal($contractor, [$this->worker($contractor, 'Ko Ko', 1)], 'gc_processed');
        $this->renewal($contractor, [$this->worker($contractor, 'Hla Win', 1)], 'contractor_told');

        $page = Livewire::actingAs($this->staff())->test(RenewalDashboard::class)->assertSee('Mega Bina Sdn. Bhd.');
        $this->assertSame(['due' => 2, 'expired' => 1, 'to_be_paid' => 1, 'with_jim' => 2, 'to_finish' => 2, 'to_collect' => 1],
            array_intersect_key($page->instance()->stats, array_flip(['due', 'expired', 'to_be_paid', 'with_jim', 'to_finish', 'to_collect'])));
    }

    public function test_the_dashboard_counts_renewals_to_follow_up_how_long_this_years_took_and_each_months_applications(): void
    {
        $this->travelTo('2026-12-13 10:00');
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = fn (string $name, string $status, array $attributes, int $workers = 1) => $this->renewal($contractor,
            collect(range(1, $workers))->map(fn (int $i) => $this->worker($contractor, "{$name} {$i}", 60))->all(), $status, $attributes);

        $draft = $renewal('Aung Min', 'draft', ['submitted_at' => '2026-12-13']);
        $renewal('Kyaw Zin', 'in_approval', ['submitted_at' => '2026-12-05', 'eclab_no' => 'eCLAB-2921']);
        $withJim = $renewal('Thura Oo', 'submitted', ['submitted_at' => '2026-10-24', 'jim_submitted_at' => '2026-11-10']);
        $renewal('Soe Naing', 'completed', ['submitted_at' => '2026-11-23', 'completed_at' => '2026-12-03', 'workorder_type' => 'special_pass'], workers: 2);
        $renewal('Ko Ko', 'completed', ['submitted_at' => '2026-10-14', 'completed_at' => '2026-11-23', 'eclab_no' => 'eCLAB-2922']);
        $renewal('Hla Win', 'closed', ['submitted_at' => '2026-12-10', 'closed_at' => '2026-12-11']);

        $page = Livewire::actingAs($this->staff())->test(RenewalDashboard::class)->assertSee('Time to complete');
        $dashboard = $page->instance();
        $this->assertSame([1, 1, 0, 1, 0], array_column($dashboard->followUpRows, 'count'));
        $this->assertSame(['within_15' => 1, 'within_30' => 0, 'over_30' => 1, 'open' => 2, 'open_over_30' => 1],
            array_combine(array_keys(RenewalDashboard::TURNAROUND), array_column($dashboard->turnaroundRows, 'count')));

        $months = collect($dashboard->monthlyApplications)->keyBy(fn (array $month) => substr($month['month'], 0, 7));
        $this->assertSame([12, '2026-01-01'], [$months->count(), $months->first()['month']]);
        $this->assertSame(['eclab' => 1, 'counter' => 2, 'special_pass' => 0], array_intersect_key($months['2026-12'], array_flip(['eclab', 'counter', 'special_pass'])));
        $this->assertSame([1, 2], [$months['2026-11']['special_pass'], $months['2026-11']['special_pass_workers']]);

        // Each row to follow up opens the list filtered to it
        $list = Livewire::actingAs($this->staff())->withQueryParams(['followUp' => 'jim'])->test(Index::class)
            ->assertSee('With JIM over 30 days, no PLKS yet')->assertSee($withJim->workorder_no)->assertDontSee($draft->workorder_no);

        // Both are in the Filters popover, counted on its button
        $this->assertSame(1, $list->instance()->advancedFilterCount());
        $this->assertSame(2, $list->set('waiting', true)->instance()->advancedFilterCount());
    }

    public function test_the_workers_tab_is_searched_sorted_and_exported_even_view_only_and_opens_in_a_page_of_its_own(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $bravo = $this->worker($contractor, 'Bravo Min', 20, ['passport_no' => 'A1000000', 'nationality' => 'Myanmar']);
        $renewal = $this->renewal($contractor, [
            $bravo,
            $this->worker($contractor, 'Charlie Zin', 20, ['passport_no' => 'C3000000', 'nationality' => 'Indonesia']),
            $this->worker($contractor, 'Alpha Aung', 20, ['passport_no' => 'B2000000', 'nationality' => 'Myanmar']),
        ]);
        $this->specialPass($contractor, $bravo);
        $viewOnly = User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['renewal']]);
        $page = Livewire::actingAs($viewOnly)->test(Show::class, ['renewal' => $renewal])
            ->assertSee('Export')
            ->assertSee(route('renewals.workers', $renewal));
        $shown = fn () => $page->instance()->shownWorkers()->pluck('name')->all();

        $this->assertSame(['Alpha Aung', 'Bravo Min', 'Charlie Zin'], $shown());
        $page->call('sortWorkers', 'passport_no');
        $this->assertSame(['Bravo Min', 'Alpha Aung', 'Charlie Zin'], $shown());
        $page->call('sortWorkers', 'passport_no');
        $this->assertSame(['Charlie Zin', 'Alpha Aung', 'Bravo Min'], $shown());
        // Indonesia first, then the Myanmar workers by name.
        $page->call('sortWorkers', 'nationality');
        $this->assertSame(['Charlie Zin', 'Alpha Aung', 'Bravo Min'], $shown());

        $page->set('workerSearch', 'myanmar');
        $this->assertSame(['Alpha Aung', 'Bravo Min'], $shown());
        $page->set('workerSearch', 'C3000');
        $this->assertSame(['Charlie Zin'], $shown());
        $page->set('workerSearch', 'nobody')->assertSee('No workers match');

        $page->set('workerSearch', 'myanmar')->call('sortWorkers', 'name')->call('sortWorkers', 'name')
            ->call('exportWorkers')
            ->assertFileDownloaded('plks-renewal-'.str_replace('/', '-', $renewal->workorder_no).'-workers-'.today()->format('Y-m-d').'.csv');
        ob_start();
        $page->instance()->exportWorkers()->sendContent();
        $lines = array_values(array_filter(explode("\n", ob_get_clean())));
        $this->assertStringStartsWith("\xEF\xBB\xBFNo.,Worker,\"Special Pass\",Progress", $lines[0]);
        $this->assertCount(3, $lines);
        $this->assertStringStartsWith('1,"Bravo Min","Pending approval"', $lines[1]);
        $this->assertStringStartsWith('2,"Alpha Aung",,', $lines[2]);

        // The page of its own lists them all, Special Pass too, with nothing to change there: no row actions even for staff on a draft.
        $this->actingAs($this->staff())->get(route('renewals.workers', $renewal))->assertOk()
            ->assertSee(['Alpha Aung', 'Bravo Min', 'Charlie Zin', 'Special Pass · Pending approval', 'Export'])
            ->assertDontSee('Open in new tab')
            ->assertDontSee('Actions for Alpha Aung');
        $this->actingAs($viewOnly)->get(route('renewals.workers', $renewal))->assertOk();
    }

    public function test_each_workers_row_actions_are_in_one_menu_holding_only_what_can_be_done_to_them(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $staff = $this->staff();
        $draft = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', 20)]);
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $draft])
            ->assertSee(['Actions for Aung Min', 'Change details', 'Take out of the renewal'])
            ->assertDontSee('Leave out: not submitted to FWCMS/JIM');

        $approved = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin', 20), $submitted = $this->worker($contractor, 'Zaw Win', 20)], 'approved');
        $approved->workers()->where('worker_id', $submitted->id)->update(['stage' => 'submitted', 'jim_submitted_at' => today()]);

        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $approved->fresh()])
            ->assertSee(['Actions for Kyaw Zin', 'Leave out: not submitted to FWCMS/JIM'])
            ->assertDontSee(['Actions for Zaw Win', 'Change details', 'Take out of the renewal']);
    }

    public function test_management_cannot_open_the_renewal_pages(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)]);
        $management = User::factory()->create(['role' => User::ROLE_MANAGEMENT]);

        foreach ([route('renewals.dashboard'), route('renewals.index'), route('renewals.create'), route('renewals.show', $renewal), route('renewals.workers', $renewal)] as $url) {
            $this->actingAs($management)->get($url)->assertForbidden();
        }
        $this->actingAs($this->staff())->get(route('renewals.show', $renewal))->assertOk()->assertSee($renewal->workorder_no);
    }

    public function test_a_renewal_done_when_it_ends_is_marked_done_again_only_by_its_mark_as_done_list_once_a_super_admin_undoes_it(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)]);
        $staff = $this->onStatusList($this->staff(), 'renewal.mark_done');
        $vdrOnly = $this->onStatusList(User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['vdr']]), 'renewal.mark_done');
        $offTheList = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['renewal']]);
        $renewal->close($staff, 'The contractor withdrew.', today());

        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->assertSee('Done: ticked by Nurul Nadia')->assertSee('Remark: Application closed: The contractor withdrew.');
        $page->set('logRemarks', 'One more note.')->call('addLog')->assertForbidden();
        $this->assertSame(['Application closed: The contractor withdrew.'], $renewal->logs()->pluck('remarks')->all());
        $this->actingAs($staff)->get(route('renewals.index'))->assertSeeInOrder([$renewal->workorder_no, 'Closed', 'Done']);

        $renewal->fresh()->undoDone(User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]), 'Closed on the wrong date.');
        $this->assertSame([false, false, true], [$renewal->fresh()->canMarkDone($vdrOnly), $renewal->fresh()->canMarkDone($offTheList), $renewal->fresh()->canMarkDone($staff)]);
        Livewire::actingAs($offTheList)->test(Show::class, ['renewal' => $renewal->fresh()])->call('startMarkDone')->assertForbidden();
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->call('startMarkDone')->set('doneRemark', 'Date checked.')->call('markDone')->assertHasNoErrors()
            ->assertSee('Remark: Date checked.');
    }

    public function test_renewals_that_ended_before_ticking_was_automatic_are_ticked_from_the_tracking_log_event_that_ended_them(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $completed = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', 20)], 'completed', ['completed_at' => today()->subWeek()]);
        PermitRenewalLog::create(['permit_renewal_id' => $completed->id, 'kind' => 'event', 'logged_at' => now()->subWeek(), 'attend_by' => 'Nurul Nadia', 'remarks' => 'Passports handed back at the counter. Renewal completed.']);
        $open = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin', 20)], 'submitted');

        $this->assertSame(1, PermitRenewal::closeOffEnded());

        $completed->refresh();
        $this->assertSame(['Nurul Nadia', 'Passports handed back at the counter. Renewal completed.', today()->subWeek()->toDateString()], [$completed->done_by, $completed->done_note, $completed->done_at->toDateString()]);
        $this->assertFalse($open->fresh()->isDone());
    }

    public function test_each_user_tags_renewals_for_themselves_at_any_stage_and_filters_the_list_by_their_tags(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $tagged = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)]);
        $other = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin', 2)]);
        $staff = $this->staff();
        $colleague = User::factory()->create(['name' => 'Aida Kamaruddin', 'role' => User::ROLE_STAFF]);

        // Kept once each, in Finder's order; a colour not on the list is refused
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $tagged])
            ->set('tags', ['blue', 'red', 'red'])->assertHasNoErrors()->assertSet('tags', ['red', 'blue']);
        $this->assertSame(['red', 'blue'], Tag::colorsOf($staff, 'renewal', $tagged->id));
        $page->set('tags', ['red', 'pink'])->assertHasErrors('tags.1');
        $this->assertSame(['red', 'blue'], Tag::colorsOf($staff, 'renewal', $tagged->id));
        $this->assertFalse(ActivityLog::where('subject_type', (new Tag)->getMorphClass())->exists());

        Livewire::actingAs($staff)->test(Index::class)
            ->assertSee('Your tags: Red, Blue')
            ->set('tag', 'red')->assertSee($tagged->workorder_no)->assertDontSee($other->workorder_no)
            ->set('tag', 'green')->assertDontSee($tagged->workorder_no)->assertDontSee($other->workorder_no)
            ->set('tag', 'pink')->assertSee($tagged->workorder_no)->assertSee($other->workorder_no);

        // From a row's Tag menu in the list too, only on a renewal that is there
        Livewire::actingAs($staff)->test(Index::class)
            ->assertSet("rowTags.{$tagged->id}", ['red', 'blue'])->assertSet("rowTags.{$other->id}", [])
            ->set("rowTags.{$other->id}", ['yellow'])->assertHasNoErrors()->assertSee('Your tags: Yellow');
        $this->assertSame(['yellow'], Tag::colorsOf($staff, 'renewal', $other->id));
        Livewire::actingAs($staff)->test(Index::class)->set('rowTags.999999', ['red'])->assertNotFound();

        // Only the user who tagged sees them
        Livewire::actingAs($colleague)->test(Show::class, ['renewal' => $tagged])->assertSet('tags', []);
        Livewire::actingAs($colleague)->test(Index::class)
            ->assertDontSee('Your tags')
            ->set('tag', 'red')->assertDontSee($tagged->workorder_no);

        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $tagged])->set('tags', [])->assertHasNoErrors();
        $this->assertSame([], Tag::colorsOf($staff, 'renewal', $tagged->id));

        // Tagging changes nothing on the renewal: with Renewal view only, and once it is done, too
        $viewOnly = User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['renewal']]);
        Livewire::actingAs($viewOnly)->test(Show::class, ['renewal' => $other])->set('tags', ['green'])->assertHasNoErrors();
        $other->close($staff, 'The contractor withdrew.', today());
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $other->fresh()])->set('tags', ['purple'])->assertHasNoErrors();
        $this->assertSame([['green'], ['purple'], true], [Tag::colorsOf($viewOnly, 'renewal', $other->id), Tag::colorsOf($staff, 'renewal', $other->id), $other->fresh()->isDone()]);
    }

    public function test_a_colour_comes_off_every_renewal_the_list_shows_at_once_and_one_renewals_tags_all_in_one_go(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        [$first, $second, $third] = collect(['Aung Min', 'Kyaw Zin', 'Zaw Lin'])
            ->map(fn (string $name) => $this->renewal($contractor, [$this->worker($contractor, $name, -3)]))->all();
        $staff = $this->staff();
        $colleague = User::factory()->create(['name' => 'Aida Kamaruddin', 'role' => User::ROLE_STAFF]);
        Tag::set($staff, 'renewal', $first->id, ['red', 'blue']);
        Tag::set($staff, 'renewal', $second->id, ['red']);
        Tag::set($staff, 'renewal', $third->id, ['red']);
        Tag::set($colleague, 'renewal', $first->id, ['red']);
        $mine = fn (PermitRenewal $renewal): array => Tag::colorsOf($staff, 'renewal', $renewal->id);

        Livewire::actingAs($staff)->test(Index::class)->assertDontSee('Remove Red from')->call('removeTag')->assertStatus(400);

        // Only from those the list shows, on every page: here the search leaves one
        Livewire::actingAs($staff)->test(Index::class)
            ->set('tag', 'red')->assertSee('Remove Red from these 3')
            ->set('search', $third->workorder_no)->assertSee('Remove Red from this one')
            ->call('removeTag')->assertSet('tag', '');
        $this->assertSame([['red', 'blue'], ['red'], []], [$mine($first), $mine($second), $mine($third)]);

        // Then from the rest: the user's other colours, and other people's tags, stay
        Livewire::actingAs($staff)->test(Index::class)->set('tag', 'red')->call('removeTag');
        $this->assertSame([['blue'], [], ['red']], [$mine($first), $mine($second), Tag::colorsOf($colleague, 'renewal', $first->id)]);

        // One renewal's tags, all in one go: from its row in the list, or on its page
        Tag::set($staff, 'renewal', $second->id, ['green', 'grey']);
        Livewire::actingAs($staff)->test(Index::class)->assertSee('Remove all tags')->call('$set', "rowTags.{$first->id}", []);
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $second])->call('$set', 'tags', [])->assertSet('tags', []);
        $this->assertSame([[], []], [$mine($first), $mine($second)]);
    }
}
