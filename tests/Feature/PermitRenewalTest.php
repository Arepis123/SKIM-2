<?php

namespace Tests\Feature;

use App\Livewire\Contractors\Show as ContractorShow;
use App\Livewire\Contractors\SpecialPasses\Create as SpecialPassCreate;
use App\Livewire\Notifications\Index as Notifications;
use App\Livewire\Renewals\Create;
use App\Livewire\Renewals\Dashboard as RenewalDashboard;
use App\Livewire\Renewals\Index;
use App\Livewire\Renewals\RecordJimResult;
use App\Livewire\Renewals\Show;
use App\Models\ActivityLog;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalLog;
use App\Models\SpecialPass;
use App\Models\SpecialPassApplication;
use App\Models\Tag;
use App\Models\User;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use App\Notifications\ApprovalRequested;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    /** A staff member holding a position in the approval chain (User::POSITIONS). */
    private function holding(string $position, string $name): User
    {
        return User::factory()->create(['name' => $name, 'role' => User::ROLE_STAFF, 'position' => $position]);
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
     * A renewal of these workers, at $status, with its documents and receipt in. Past the CEO's approval, every worker
     * is at $status too, with the step dates given in $attributes (jim_submitted_at, jim_received_at…).
     */
    private function renewal(Contractor $contractor, array $workers, string $status = 'draft', array $attributes = []): PermitRenewal
    {
        $workerColumns = ['jim_submitted_at', 'jim_received_at', 'tp_received_at', 'contractor_told_at'];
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

        // A draft whose contractor's membership has since expired can't be sent for approval
        $draft = $this->renewal($lapsed, [$worker]);
        $this->assertStringContainsString("Tiang Utama Bhd.'s CLAB membership expired on", $draft->sendProblem());
        Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $draft])->call('startSend')->assertStatus(400);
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

    public function test_a_draft_is_sent_for_approval_only_with_every_document_and_the_official_receipt(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)], attributes: ['documents_received' => null, 'receipt_no' => null]);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $renewal])->call('startSend')->assertStatus(400);

        $page = Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $renewal]);
        foreach (array_keys(PermitRenewal::REQUIRED_DOCUMENTS) as $key) {
            $page->set("received.{$key}", today()->toDateString());
        }
        $this->assertSame('Key in the official receipt no. first.', $renewal->fresh()->sendProblem());

        $page->set('receiptNo', 'OR100002-KL')->call('startSend')->call('sendForApproval');

        $renewal->refresh();
        $this->assertSame(['in_approval', 'processed', 'OR100002-KL'], [$renewal->status, $renewal->approval_step, $renewal->receipt_no]);
        $this->assertSame("PLKS renewal {$renewal->workorder_no} is waiting for you: Processed by Operation", $operation->notifications()->sole()->data['title']);
    }

    public function test_finance_verify_before_hou_operation_and_the_ceo_approves_through_management(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)], 'in_approval', ['approval_step' => 'processed', 'approval_round' => 2]);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $hou = $this->holding('hou_operation', 'Lim Siew Peng');
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $page = fn (User $user) => Livewire::actingAs($user)->test(Show::class, ['renewal' => $renewal]);

        // An earlier round went through Received by Operation, a step no longer in the chain: its history keeps the name
        $renewal->approvalSteps()->create(['round' => 1, 'step' => 'received', 'outcome' => 'returned', 'user_id' => $operation->id,
            'by_name' => 'Aida Kamaruddin', 'comment' => 'Wrong contractor.', 'acted_at' => now()->subWeek()]);
        Livewire::actingAs($operation)->withQueryParams(['tab' => 'approval'])->test(Show::class, ['renewal' => $renewal])
            ->assertSeeInOrder(['Round 1: returned by Aida Kamaruddin at “Received by Operation”', 'Wrong contractor.'])
            ->assertDontSee('1. Received by Operation');

        $page($operation)->call('completeStep');
        // Whoever marks it processed is its person in charge
        $this->assertSame(['finance_verified', 'Aida Kamaruddin'], [$renewal->fresh()->approval_step, $renewal->fresh()->person_in_charge]);
        $page($hou)->call('completeStep')->assertForbidden();
        $page($finance)->call('completeStep');
        $page($hou)->call('completeStep');

        $request = $renewal->fresh()->approvalRequest;
        $this->assertSame(['ceo_approved', 'pending'], [$renewal->fresh()->approval_step, $request->status]);
        // The list's details leave out the workorder number: it is the reference
        $this->assertSame(['who' => 'Mega Bina Sdn. Bhd.', 'what' => '1 permit'], $request->brief());
        $renewal->update(['workorder_type' => 'special_pass']);
        $this->assertSame('1 permit · Special Pass', $request->fresh()->brief()['what']);
        $renewal->update(['workorder_type' => 'plks']);
        $this->assertSame(1, $ceo->notifications()->where('type', ApprovalRequested::class)->count());
        Livewire::actingAs($operation)->withQueryParams(['tab' => 'approval'])->test(Show::class, ['renewal' => $renewal->fresh()])->assertSet('tab', 'approval')
            ->assertSeeInOrder(['3. Verified by HOU Operation', 'Done', 'Lim Siew Peng', '4. Approved by CEO', 'Waiting', 'The CEO']);

        Livewire::actingAs($ceo)->test(Notifications::class)
            ->call('showRequest', $request->id)->assertSee('Mega Bina Sdn. Bhd.')->assertSee('Verified by HOU Operation')
            ->call('approve')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame(['approved', null], [$renewal->status, $renewal->approval_step]);
        // From now each worker goes on alone, first to JIM
        $this->assertSame(['approved'], $renewal->workers()->pluck('stage')->all());
        $this->assertSame(['processed', 'finance_verified', 'hou_verified', 'ceo_approved'], $renewal->roundSteps()->keys()->all());
        $this->assertSame("PLKS renewal {$renewal->workorder_no} approved by the CEO", $operation->unreadNotifications()->sole()->data['title']);
    }

    public function test_workers_are_renewal_in_progress_from_processing_until_they_get_the_new_permit(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $hired = $this->worker($contractor, 'Aung Min', 5);
        $runaway = $this->worker($contractor, 'Hla Win', -40, ['status' => 'inactive', 'substatus' => 'Runaway']);
        $refused = $this->worker($contractor, 'Kyaw Zin', -10, ['substatus' => 'Permit Expired']);
        $takenOut = $this->worker($contractor, 'Thura Oo', 20);
        $changed = $this->worker($contractor, 'Min Thu', 15);
        $renewal = $this->renewal($contractor, [$hired, $runaway, $refused, $takenOut, $changed], 'in_approval', ['approval_step' => 'processed', 'approval_round' => 1]);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $state = fn (Worker $worker) => [$worker->fresh()->status, $worker->fresh()->substatus];

        // Processed by Operation: Renewal In-Progress, Active or Inactive as they were
        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal])->call('completeStep');
        $this->assertSame(['active', 'Renewal In-Progress'], $state($hired));
        $this->assertSame(['inactive', 'Renewal In-Progress'], $state($runaway));
        $this->assertSame(["In PLKS renewal {$renewal->workorder_no}, processed by Operation.", 'Aida Kamaruddin'],
            [$runaway->statusChanges()->sole()->reason, $runaway->statusChanges()->sole()->changed_by]);

        // Sent back: one taken out of the draft gets back what they had unless staff choose otherwise; processed again,
        // the others don't change twice
        $renewal->fresh()->returnToOperation($finance, 'Wrong receipt.');
        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->call('confirmRemove', $renewal->workers->firstWhere('worker_id', $takenOut->id)->id)->call('removeWorker')->assertHasNoErrors();
        $this->assertSame(['active', 'Hired'], $state($takenOut));
        $renewal->fresh()->sendForApproval($operation);
        $renewal->fresh()->completeStep($operation);
        $this->assertSame(1, $hired->statusChanges()->count());

        // Staff change one by hand while it's in the renewal
        $changed->fresh()->changeSubstatus('Runaway', 'Left the site.', 'Aida Kamaruddin');

        // A new permit makes them Hired, whatever they were; not renewed, back to what they had
        $renewal->update(['status' => 'submitted', 'approval_step' => null]);
        $renewal->workers()->update(['stage' => 'submitted']);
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
        $closing = $this->renewal($contractor, [$takenOut], 'in_approval', ['approval_step' => 'processed', 'approval_round' => 1]);
        $closing->completeStep($operation);
        $this->assertSame(['active', 'Renewal In-Progress'], $state($takenOut));
        $closing->fresh()->returnToOperation($finance, 'The contractor withdrew it.');
        $closing->fresh()->close($operation, 'The contractor will renew online.', today());
        $this->assertSame(['active', 'Renewal In-Progress'], $state($takenOut));
    }

    public function test_staff_choose_the_status_of_a_worker_leaving_the_renewal_without_a_new_permit_seeing_the_passport_and_permit_dates(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $takenOut = $this->worker($contractor, 'Thura Oo', -20, ['passport_expires_at' => today()->addMonths(2)]);
        $refused = $this->worker($contractor, 'Kyaw Zin', -10, ['status' => 'inactive', 'substatus' => 'Runaway', 'passport_expires_at' => today()->subDay()]);
        $renewal = $this->renewal($contractor, [$takenOut, $refused], 'in_approval', ['approval_step' => 'processed', 'approval_round' => 1]);
        [$first, $second] = $renewal->workers->modelKeys();
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $renewal->completeStep($operation);
        $renewal->fresh()->returnToOperation($this->holding('finance', 'Chong Mei Ling'), 'Wrong receipt.');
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
        $renewal->fresh()->sendForApproval($operation);
        $renewal->fresh()->completeStep($operation);
        $renewal->update(['status' => 'submitted', 'approval_step' => null]);
        $renewal->workers()->update(['stage' => 'submitted']);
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

    public function test_a_step_waits_only_for_holders_who_open_renewal(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)], 'in_approval', ['approval_step' => 'processed', 'approval_round' => 1]);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $vdrFinance = $this->holding('finance', 'Siti Hajar');
        $vdrFinance->update(['modules' => ['vdr']]);

        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal])->call('completeStep');

        $this->assertSame('finance_verified', $renewal->fresh()->approval_step);
        $this->assertSame(1, $finance->notifications()->count());
        $this->assertSame(0, $vdrFinance->notifications()->count());
        $this->assertSame(0, PermitRenewal::waitingFor($vdrFinance)->count());
        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->assertSee('Chong Mei Ling can do this step.')->assertDontSee('Siti Hajar');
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
        $this->assertSame('Submitted to JIM. Batch 12', $renewal->logs()->value('remarks'));

        // JIM's result is recorded on a page of its own, which goes back to the renewal
        $page->assertSee(route('renewals.jim-result', $renewal));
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

        $page->call('startProgress', 'jim_received')->assertSet('progressIds', [(string) $first])
            ->call('recordTp')->assertHasNoErrors()->assertSee('Next: Tell the contractor');
        foreach (['handOver', 'uploadToEclab'] as $notYet) {
            Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])->call($notYet)->assertStatus(400);
        }

        $page->call('startProgress', 'tp_received')->assertSet('progressIds', [(string) $first, (string) $second])
            ->set('toldVia', 'phone')->call('tellContractor')->assertHasNoErrors();
        $this->assertSame('contractor_told', $renewal->fresh()->status);
        $this->assertSame([['phone', $staff->name], ['phone', $staff->name]], $renewal->workers()->get()->map(fn ($w) => [$w->contractor_told_via, $w->contractor_told_by])->all());
        $this->assertSame('Contractor told by phone the ePass is ready. Passports ready to collect.', $renewal->logs()->value('remarks'));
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
            ->set("jimChoices.{$thura}", 'special_pass')->set('specialPassReason', 'FOMEMA appeal')->call('submitToJim')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame([['submitted', null], ['submitted', null], ['approved', 'special_pass']], $stages());
        $this->assertSame([today()->toDateString(), $staff->name], [$renewal->workers[2]->held_at->toDateString(), $renewal->workers[2]->held_by]);
        $this->assertSame('submitted', $renewal->status, "At its least advanced worker's stage, the one on hold left out.");
        // Then the Special Pass applied for (see test_a_worker_put_on_hold_for_a_special_pass_…)
        $this->assertSame('Submitted to JIM for Aung Min and Kyaw Zin. On hold: Thura Oo (Special Pass).', $renewal->logs()->pluck('remarks')[1]);
        $page->assertSee('Next: Record JIM result · Aung Min and Kyaw Zin')->assertSee('1 on hold')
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
        $this->assertSame('Submitted to JIM for Thura Oo.', $renewal->logs()->value('remarks'));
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

    public function test_staff_apply_for_a_special_pass_for_a_worker_until_they_go_to_jim_and_it_goes_to_the_ceo(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', 5)], 'in_approval', ['approval_step' => 'processed']);
        $aung = $renewal->workers->sole();
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $staff = $this->staff();

        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal])
            ->assertSeeHtml("Apply for a Special Pass for {$aung->name}")
            ->call('startSpecialPass', $aung->id)
            ->call('applyForSpecialPass')->assertHasErrors(['specialPassReason' => 'required'])
            ->set('specialPassReason', 'Passport renewal at the embassy or lost passport')->call('applyForSpecialPass')->assertHasNoErrors();

        // Saved in the contractor's Special Pass tab as if made there, linked to the worker, and sent to the CEO
        $application = SpecialPassApplication::sole();
        $pass = $application->passes->sole();
        $this->assertSame([$contractor->id, 'Passport renewal at the embassy or lost passport', $staff->name, 'pending'],
            [$application->contractor_id, $application->reason, $application->applied_by, $application->status()]);
        $this->assertSame([$contractor->id, $aung->worker_id, $aung->passport_no], [$pass->contractor_id, $pass->worker_id, $pass->passport_no]);
        $this->assertSame($pass->id, $aung->fresh()->special_pass_id);
        $this->assertSame('pending', $application->approvalRequest->status);
        $this->assertSame(1, $ceo->notifications()->where('type', ApprovalRequested::class)->count());
        $this->assertSame("Applied for a Special Pass for Aung Min ({$application->reference_no}): Passport renewal at the embassy or lost passport. Sent to the CEO for approval.",
            $renewal->logs()->value('remarks'));

        // Not twice while it is pending, nor once the worker has gone to JIM
        $page->assertSee('1 with a Special Pass')->assertDontSeeHtml("Apply for a Special Pass for {$aung->name}")
            ->call('startSpecialPass', $aung->id)->assertStatus(400);
        $submitted = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin', 5)], 'submitted');
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $submitted])
            ->call('startSpecialPass', $submitted->workers->sole()->id)->assertStatus(400);
    }

    public function test_a_worker_put_on_hold_for_a_special_pass_gets_one_applied_for_unless_one_is_pending_or_in_force(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $workers = [$this->worker($contractor, 'Aung Min', 5), $this->worker($contractor, 'Kyaw Zin', 5), $this->worker($contractor, 'Thura Oo', 5), $this->worker($contractor, 'Soe Naing', 5)];
        $renewal = $this->renewal($contractor, $workers, 'approved');
        [$aung, $kyaw, $thura, $soe] = $renewal->workers->modelKeys();
        // Applied for in the Special Pass tab after the renewal was keyed in, so not linked yet
        $kyawPass = $this->specialPass($contractor, $workers[1], today()->subDays(5));
        User::factory()->ceo()->create();
        $staff = $this->staff();

        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal])
            ->call('startProgress', 'approved')
            ->assertSee("Special Pass {$kyawPass->application->reference_no} · Active")
            ->set("jimChoices.{$aung}", 'special_pass')->set("jimChoices.{$kyaw}", 'special_pass')->set("jimChoices.{$thura}", 'senarai_syak')
            // Asked only for whoever has none pending or in force
            ->assertSee('Special Pass reason')->assertSee('Aung Min has no Special Pass.')
            ->call('submitToJim')->assertHasErrors(['specialPassReason' => 'required']);
        $this->assertSame(1, SpecialPassApplication::count());

        $page->set('specialPassReason', 'FOMEMA appeal')->call('submitToJim')->assertHasNoErrors();

        $application = SpecialPassApplication::latest('id')->first();
        $lines = $renewal->workers()->get()->keyBy('id');
        $this->assertSame([2, 'FOMEMA appeal', [$workers[0]->id]], [SpecialPassApplication::count(), $application->reason, $application->passes->pluck('worker_id')->all()]);
        $this->assertSame([$application->passes->sole()->id, $kyawPass->id, null, null], $lines->pluck('special_pass_id')->values()->all());
        $this->assertSame(['submitted', 'approved', 'approved', 'approved'], [$lines[$soe]->stage, $lines[$aung]->stage, $lines[$kyaw]->stage, $lines[$thura]->stage]);
        $this->assertSame('pending', ApprovalRequest::where('subject_type', $application->getMorphClass())->where('subject_id', $application->id)->value('status'));
        $this->assertSame([
            "Applied for a Special Pass for Aung Min ({$application->reference_no}): FOMEMA appeal. Sent to the CEO for approval.",
            "Linked Kyaw Zin to their Special Pass {$kyawPass->application->reference_no}.",
        ], $renewal->logs()->limit(2)->pluck('remarks')->all());

        // Kept on hold later: nothing applied for again
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->call('startProgress', 'approved')->assertDontSee('Special Pass reason')
            ->call('submitToJim')->assertHasNoErrors();
        $this->assertSame(2, SpecialPassApplication::count());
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
            'submitted', ['jim_submitted_at' => today()->subDays(20)]);
        [$aung, $kyaw, $thura] = $renewal->workers->modelKeys();
        $staff = $this->staff();
        $stages = fn () => $renewal->workers()->pluck('stage')->all();

        // JIM's results as they come back: one not back yet stays with JIM
        Livewire::actingAs($staff)->test(RecordJimResult::class, ['renewal' => $renewal])
            ->set('outcomes', [$aung => 'pending', $kyaw => 'pending', $thura => 'pending'])->call('submit')
            ->assertHasErrors(['outcomes' => "Record at least one worker's result. The others stay with JIM."])
            ->set("outcomes.{$aung}", 'renewed')->set("outcomes.{$kyaw}", 'renewed')
            ->set('actionDate', today()->subDays(21)->toDateString())->call('submit')->assertHasErrors('actionDate')
            ->set('actionDate', today()->subDays(2)->toDateString())->call('submit')->assertHasNoErrors();
        $this->assertSame(['jim_received', 'jim_received', 'submitted'], $stages());
        $this->assertSame(['submitted', 2], [$renewal->fresh()->status, $renewal->fresh()->renewed_count]);
        $this->assertSame('Received from JIM: 2 of 2 permits renewed.', $renewal->logs()->value('remarks'));

        // The temporary pass for the one ticked, from the day JIM's result came back
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->assertSee('Next: Record CIDB temporary pass · Aung Min and Kyaw Zin')->assertSee('Next: Record JIM result · Thura Oo')
            ->call('startProgress', 'jim_received')->assertSet('progressIds', [(string) $aung, (string) $kyaw])
            ->set('progressIds', [])->call('recordTp')->assertHasErrors(['progressIds' => 'Tick at least one worker.'])
            ->set('progressIds', [(string) $thura])->call('recordTp')->assertHasErrors('progressIds.0')
            ->set('progressIds', [(string) $aung])->set('actionDate', today()->subDays(3)->toDateString())->call('recordTp')->assertHasErrors('actionDate')
            ->set('actionDate', today()->toDateString())->call('recordTp')->assertHasNoErrors();
        $this->assertSame(['tp_received', 'jim_received', 'submitted'], $stages());
        $this->assertSame('CIDB temporary pass (TP CIDB) received for Aung Min.', $renewal->logs()->value('remarks'));

        // Told and handed back alone: the others don't wait
        $page->call('startProgress', 'tp_received')->call('tellContractor')->assertHasNoErrors()
            ->call('startProgress', 'contractor_told')->call('handOver')->assertHasNoErrors()
            ->set('tab', 'approval')->assertSeeInOrder(['Handed over', '1 of 3 done', $staff->name]);
        $this->assertSame(['completed', 'jim_received', 'submitted'], $stages());
        $this->assertSame(['submitted', false], [$renewal->fresh()->status, $renewal->fresh()->isDone()]);
        $this->assertSame('Passports handed back at the counter for Aung Min.', $renewal->logs()->value('remarks'));

        // The last back from JIM, not renewed: no temporary pass, the passport goes back with the others'
        Livewire::actingAs($staff)->test(RecordJimResult::class, ['renewal' => $renewal->fresh()])
            ->assertSet('outcomes', [$thura => 'renewed'])
            ->set("outcomes.{$thura}", 'not_renewed')->set("outcomeNotes.{$thura}", 'FOMEMA unsuitable.')->call('submit')->assertHasNoErrors();
        $this->assertSame(['completed', 'jim_received', 'tp_received'], $stages());

        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->call('startProgress', 'jim_received')->call('recordTp')->assertHasNoErrors()
            ->call('startProgress', 'tp_received')->assertSet('progressIds', [(string) $kyaw, (string) $thura])->call('tellContractor')->assertHasNoErrors()
            ->call('startProgress', 'contractor_told')->call('handOver')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame(['completed', 2, true], [$renewal->status, $renewal->renewed_count, $renewal->isDone()]);
        $this->assertSame('Passports handed back at the counter for Kyaw Zin and Thura Oo. Renewal completed.', $renewal->logs()->value('remarks'));
    }

    public function test_a_worker_still_to_submit_is_left_out_with_the_reason_and_their_status_as_for_a_permit_not_renewed(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $leaving = $this->worker($contractor, 'Thura Oo', -10, ['substatus' => 'Permit Expired']);
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', 5), $leaving], 'in_approval', ['approval_step' => 'processed', 'approval_round' => 1]);
        [$aung, $thura] = $renewal->workers->modelKeys();
        $staff = $this->holding('operation', 'Aida Kamaruddin');
        $renewal->completeStep($staff);
        $renewal->update(['status' => 'approved', 'approval_step' => null]);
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
        $this->assertSame('Thura Oo ('.$line->passport_no.') will not be submitted to JIM: Senarai Syak: Immigration would not clear him.', $renewal->logs()->value('remarks'));
        $this->assertSame([0, 'approved'], [PermitRenewal::followUp('held')->count(), $renewal->fresh()->status]);

        $page->call('startProgress', 'approved')->assertSet('jimChoices', [$aung => 'submit'])->call('submitToJim')->assertHasNoErrors();
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])->call('confirmRemove', $aung)->assertStatus(400);
    }

    public function test_a_renewal_from_eclab_needs_only_its_payment_ref_and_is_completed_by_uploading_the_epass_and_tp_to_eclab(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $workers = [$this->worker($contractor, 'Aung Min', 20)];
        $draft = $this->renewal($contractor, $workers, attributes: ['eclab_no' => 'eCLAB-2921', 'documents_received' => null, 'receipt_no' => null]);

        // No counter documents: only the payment's ref. no. is needed before it is sent for approval
        $this->assertSame('Key in the e-CLAB payment ref. no. first.', $draft->sendProblem());
        Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $draft])->set('tab', 'documents')
            ->assertSee('Paid in e-CLAB')->assertSee('Not needed')->assertDontSee('Original passport')->assertDontSee('Jabatan Imigresen')
            ->set('receiptNo', 'OR-L-123456-1234')->assertHasNoErrors();
        $this->assertNull($draft->fresh()->sendProblem());
        foreach (['received.passport' => today()->toDateString(), 'fees' => ['clab']] as $field => $value) {
            Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $draft->fresh()])->set($field, $value)->assertStatus(400);
        }
        $this->assertSame(['OR-L-123456-1234', null, null], [$draft->fresh()->receipt_no, $draft->fresh()->fees, $draft->fresh()->documents_received]);

        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin', 20)], 'jim_received', ['eclab_no' => 'eCLAB-2922', 'jim_received_at' => today()->subDay()]);
        $staff = $this->staff();
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal]);

        $page->call('startProgress', 'jim_received')->call('recordTp')->assertHasNoErrors()->assertSee('Next: Upload to e-CLAB');
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])->call('tellContractor')->assertStatus(400);
        $page->call('startProgress', 'tp_received')->call('uploadToEclab')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame(['completed', today()->toDateString(), $staff->name], [$renewal->status, $renewal->completed_at->toDateString(), $renewal->completed_by]);
        $this->assertSame(['completed', null], [$renewal->workers[0]->stage, $renewal->workers[0]->handover_type]);
        $this->assertSame('ePass and CIDB temporary pass uploaded to e-CLAB (eCLAB-2922). Renewal completed.', $renewal->logs()->value('remarks'));
        $this->assertSame([$staff->name, 'ePass and CIDB temporary pass uploaded to e-CLAB (eCLAB-2922). Renewal completed.'], [$renewal->done_by, $renewal->done_note]);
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
            ->set('newPassportNo', 'mp900001')->set('newPermitDate', today()->subDays(5)->toDateString())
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

    public function test_the_list_shows_the_eclab_no_finds_renewals_by_worker_or_eclab_no_and_shows_those_waiting_for_your_step(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $mine = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)], 'in_approval', ['approval_step' => 'finance_verified', 'approval_round' => 1]);
        $otherContractor = $this->contractor('Tiang Utama Bhd.');
        $other = $this->renewal($otherContractor, [$this->worker($otherContractor, 'Kyaw Zin', 2)], attributes: ['eclab_no' => 'eCLAB-2921']);

        Livewire::actingAs($this->holding('finance', 'Chong Mei Ling'))->test(Index::class)
            ->assertSee('1 renewal waiting for you')
            ->call('showWaiting')->assertSee($mine->workorder_no)->assertDontSee($other->workorder_no);

        Livewire::actingAs($this->staff())->test(Index::class)
            ->assertDontSee('waiting for you')
            ->assertSee('eCLAB-2921')
            ->set('search', 'Kyaw Zin')->assertSee($other->workorder_no)->assertDontSee($mine->workorder_no)
            ->set('search', 'eCLAB-2921')->assertSee($other->workorder_no)->assertDontSee($mine->workorder_no);
    }

    public function test_the_dashboard_counts_workers_due_for_counter_renewal_outside_a_renewal(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $this->worker($contractor, 'Aung Min', -3);
        $this->worker($contractor, 'Kyaw Zin', 5);
        $this->worker($contractor, 'Thura Oo', 30);
        $this->renewal($contractor, [$this->worker($contractor, 'Min Thu', 1)], 'submitted');
        $this->renewal($contractor, [$this->worker($contractor, 'Ko Ko', 1)], 'tp_received');
        $this->renewal($contractor, [$this->worker($contractor, 'Hla Win', 1)], 'contractor_told');

        $page = Livewire::actingAs($this->staff())->test(RenewalDashboard::class)->assertSee('Mega Bina Sdn. Bhd.');
        $this->assertSame(['due' => 2, 'expired' => 1, 'with_jim' => 1, 'to_finish' => 2, 'to_collect' => 1],
            array_intersect_key($page->instance()->stats, array_flip(['due', 'expired', 'with_jim', 'to_finish', 'to_collect'])));
    }

    public function test_the_dashboard_counts_renewals_to_follow_up_how_long_this_years_took_and_each_months_applications(): void
    {
        $this->travelTo('2026-12-13 10:00');
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = fn (string $name, string $status, array $attributes, int $workers = 1) => $this->renewal($contractor,
            collect(range(1, $workers))->map(fn (int $i) => $this->worker($contractor, "{$name} {$i}", 60))->all(), $status, $attributes);

        $draft = $renewal('Aung Min', 'draft', ['submitted_at' => '2026-12-13']);
        $renewal('Kyaw Zin', 'in_approval', ['submitted_at' => '2026-12-05', 'approval_step' => 'finance_verified', 'approval_round' => 1, 'eclab_no' => 'eCLAB-2921']);
        $withJim = $renewal('Thura Oo', 'submitted', ['submitted_at' => '2026-10-24', 'jim_submitted_at' => '2026-11-10']);
        $renewal('Soe Naing', 'completed', ['submitted_at' => '2026-11-23', 'completed_at' => '2026-12-03', 'workorder_type' => 'special_pass'], workers: 2);
        $renewal('Ko Ko', 'completed', ['submitted_at' => '2026-10-14', 'completed_at' => '2026-11-23', 'eclab_no' => 'eCLAB-2922']);
        $renewal('Hla Win', 'closed', ['submitted_at' => '2026-12-10', 'closed_at' => '2026-12-11']);

        $page = Livewire::actingAs($this->staff())->test(RenewalDashboard::class)->assertSee('Time to complete');
        $dashboard = $page->instance();
        $this->assertSame([1, 1, 0, 1], array_column($dashboard->followUpRows, 'count'));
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

    public function test_management_cannot_open_the_renewal_pages(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)]);
        $management = User::factory()->create(['role' => User::ROLE_MANAGEMENT]);

        foreach ([route('renewals.dashboard'), route('renewals.index'), route('renewals.create'), route('renewals.show', $renewal)] as $url) {
            $this->actingAs($management)->get($url)->assertForbidden();
        }
        $this->actingAs($this->staff())->get(route('renewals.show', $renewal))->assertOk()->assertSee($renewal->workorder_no);
    }

    public function test_a_renewal_done_when_it_ends_is_marked_done_again_only_by_staff_who_open_renewal_once_a_super_admin_undoes_it(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', -3)]);
        $staff = $this->staff();
        $vdrOnly = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['vdr']]);
        $renewal->close($staff, 'The contractor withdrew.', today());

        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->assertSee('Done: ticked by Nurul Nadia')->assertSee('Remark: Application closed: The contractor withdrew.');
        $page->set('logRemarks', 'One more note.')->call('addLog')->assertForbidden();
        $this->assertSame(['Application closed: The contractor withdrew.'], $renewal->logs()->pluck('remarks')->all());
        $this->actingAs($staff)->get(route('renewals.index'))->assertSeeInOrder([$renewal->workorder_no, 'Closed', 'Done']);

        $renewal->fresh()->undoDone(User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]), 'Closed on the wrong date.');
        $this->assertSame([false, true], [$renewal->fresh()->canMarkDone($vdrOnly), $renewal->fresh()->canMarkDone($staff)]);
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
