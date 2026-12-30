<?php

namespace Tests\Feature;

use App\Jobs\ExportList;
use App\Livewire\Configuration\ApprovalSteps;
use App\Livewire\Configuration\FomemaFees;
use App\Livewire\Labour\OutsourceContracts;
use App\Livewire\Notifications\Index as Notifications;
use App\Livewire\OutsourceRenewals\Create;
use App\Livewire\OutsourceRenewals\Index;
use App\Livewire\OutsourceRenewals\RecordEpassResult;
use App\Livewire\OutsourceRenewals\RecordFomema;
use App\Livewire\OutsourceRenewals\Show;
use App\Livewire\PaymentRequests\Create as PaymentRequestCreate;
use App\Livewire\PaymentRequests\Index as PaymentRequestIndex;
use App\Livewire\PaymentRequests\Show as PaymentRequestShow;
use App\Livewire\Renewals\Dashboard as RenewalDashboard;
use App\Models\ActivityLog;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\ArrivalBatch;
use App\Models\Contractor;
use App\Models\DoneMark;
use App\Models\OutsourceRenewal;
use App\Models\OutsourceRenewalWorker;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestWorker;
use App\Models\PermitRenewal;
use App\Models\RunawayCheck;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerContract;
use App\Notifications\ApprovalRequested;
use App\Notifications\SystemAlert;
use App\Support\Lists\OutsourceRenewalList;
use App\Support\PaymentsToRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class OutsourceRenewalTest extends TestCase
{
    use RefreshDatabase;

    private function contractor(string $name): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create([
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

    /** The Record FOMEMA page, for the FOMEMA action given (?action=). */
    private function fomemaPage(OutsourceRenewal $renewal, string $action = 'registered', ?User $user = null)
    {
        return Livewire::actingAs($user ?? $this->staff())->withQueryParams(['action' => $action])
            ->test(RecordFomema::class, ['renewal' => $renewal->fresh()]);
    }

    /** A new payment request for the purpose given, with the renewal chosen, as its page links to it. */
    private function paymentPage(OutsourceRenewal $renewal, string $for = 'lanjutan', ?User $user = null)
    {
        return Livewire::actingAs($user ?? $this->staff())->withQueryParams(['type' => 'outsource', 'for' => $for, 'renewal' => (string) $renewal->id])
            ->test(PaymentRequestCreate::class);
    }

    /** The payment request's own page. */
    private function requestPage(PaymentRequest $request, User $user)
    {
        return Livewire::actingAs($user)->test(PaymentRequestShow::class, ['paymentRequest' => $request->fresh()]);
    }

    /**
     * Staff who tick Processed on outsource renewals and check Lanjutan payments (operation), or who approve the other
     * steps of both: Finance, who also approve FOMEMA payments and mark payments paid, and HOU Operation.
     */
    private function holding(string $position, string $name): User
    {
        $user = User::factory()->create(['name' => $name, 'role' => User::ROLE_STAFF]);
        foreach ([
            'operation' => [['payment_lanjutan', 'checked']],
            'finance' => [['outsource_renewal', 'finance_verified'], ['payment_lanjutan', 'finance_verified'], ['payment_fomema', 'finance_approved'], ['payment_fomema_appeal', 'finance_approved']],
            'hou_operation' => [['outsource_renewal', 'hou_verified'], ['payment_lanjutan', 'hou_verified']],
        ][$position] as [$type, $step]) {
            $this->nameApprover($type, $user, $step);
        }

        return $this->onStatusList($user, ...['operation' => ['outsource.processed'], 'finance' => ['payment.mark_paid']][$position] ?? []);
    }

    /** The request of $subject approved by $user, in their notifications. */
    private function approves(User $user, OutsourceRenewal|PaymentRequest $subject): void
    {
        Livewire::actingAs($user)->test(Notifications::class)
            ->call('showRequest', $subject->fresh()->approvalRequest->id)->call('approve')->assertHasNoErrors();
    }

    /** An active outsource worker placed with $contractor, whose permit expires $permitDays days from today, of the first arrival batch. */
    private function worker(Contractor $contractor, string $name, int $permitDays, array $attributes = []): Worker
    {
        static $n = 0;
        $n++;

        return $contractor->workerRecords()->create(array_merge([
            'name' => $name, 'passport_no' => "BD{$n}", 'nationality' => 'Bangladesh', 'type' => 'outsource', 'status' => 'active', 'substatus' => 'Hired',
            'permit_expires_at' => today()->addDays($permitDays), 'entered_at' => '2025-12-12',
        ], $attributes));
    }

    /**
     * A renewal of these workers at $status. Past its approval, every worker is at $status too, FOMEMA suitable,
     * with $workerAttributes (paid_at…).
     *
     * @param  list<Worker>  $workers
     */
    private function renewal(array $workers, string $status = 'draft', array $attributes = [], array $workerAttributes = []): OutsourceRenewal
    {
        $renewal = OutsourceRenewal::create(array_merge([
            'workorder_no' => OutsourceRenewal::nextWorkorderNo(today()), 'nationality' => $workers[0]->nationality, 'status' => $status,
            'submitted_at' => today()->subDays(30), 'created_by' => 'Nurul Nadia',
        ], $attributes));
        $renewal->addWorkers($workers);
        if (in_array($status, OutsourceRenewal::WORKER_STAGES, true)) {
            $renewal->workers()->update(['stage' => $status, 'fomema_status' => 'suitable', 'fomema_result_at' => today()->subDays(20)] + $workerAttributes);
        }

        return $renewal->refresh();
    }

    /** The renewal's line for $worker. */
    private function line(OutsourceRenewal $renewal, Worker $worker): OutsourceRenewalWorker
    {
        return $renewal->workers()->where('worker_id', $worker->id)->sole();
    }

    public function test_a_new_passport_in_the_draft_is_not_another_workers(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $karim = $this->worker($contractor, 'Karim', 20);
        $other = $this->worker($contractor, 'Rahim', 20);
        $renewal = $this->renewal([$karim]);
        $line = $this->line($renewal, $karim);

        Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $renewal])->call('editWorker', $line->id)
            ->set('newPassportNo', strtolower($other->passport_no))->set('newPassportExpiry', today()->addYears(5)->toDateString())
            ->call('saveWorker')->assertHasErrors(['newPassportNo' => 'unique'])->assertSee('Another record in Labour has this passport no.')
            ->set('newPassportNo', 'bd 900001')->call('saveWorker')->assertHasNoErrors();
        $this->assertSame('BD900001', $line->fresh()->new_passport_no);
    }

    public function test_outsource_workers_are_numbered_into_arrival_batches_by_entry_date_and_a_new_date_takes_the_next_number(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $first = $this->worker($contractor, 'Abdul Karim', 30, ['entered_at' => '2025-12-12']);
        $second = $this->worker($contractor, 'Rahim Uddin', 30, ['entered_at' => '2026-01-20']);
        $sameDay = $this->worker($contractor, 'Jamal Hossain', 30, ['entered_at' => '2025-12-12']);
        $normal = $this->worker($contractor, 'Aung Min', 30, ['type' => 'normal', 'entered_at' => '2026-02-01']);

        $this->assertSame([1, 2, 1, null], [$first->arrival_batch_no, $second->arrival_batch_no, $sameDay->arrival_batch_no, $normal->arrival_batch_no]);

        // A worker who becomes outsource joins the batch of their entry date, a new one here
        $normal->update(['type' => 'outsource']);
        $this->assertSame(3, $normal->fresh()->arrival_batch_no);
        $this->assertSame(['2025-12-12', '2026-01-20', '2026-02-01'], ArrivalBatch::orderBy('no')->get()->map(fn (ArrivalBatch $batch) => $batch->entered_on->toDateString())->all());
    }

    public function test_a_batch_opens_with_its_workers_due_ticked_and_workers_of_two_nationalities_open_one_draft_each(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $due = $this->worker($contractor, 'Abdul Karim', 40);
        $atClab = $this->worker(Contractor::clab(), 'Rahim Uddin', -5);
        $notYetDue = $this->worker($contractor, 'Jamal Hossain', 200);
        $nepali = $this->worker($contractor, 'Ram Bahadur', 40, ['nationality' => 'Nepal']);
        $this->worker($contractor, 'Sohel Rana', 40, ['status' => 'inactive', 'substatus' => 'Runaway']);
        $inOpenRenewal = $this->worker($contractor, 'Karim Mia', 40);
        $this->renewal([$inOpenRenewal]);
        $otherBatch = $this->worker($contractor, 'Nur Islam', 60, ['entered_at' => '2026-03-01']);

        $page = Livewire::actingAs($this->staff())->withQueryParams(['batch' => 1])->test(Create::class)
            ->assertSet('batchNo', '1')
            ->assertSee('Jamal Hossain')
            ->assertDontSee('Sohel Rana')->assertDontSee('Karim Mia')->assertDontSee('Nur Islam');
        $this->assertEqualsCanonicalizing([(string) $due->id, (string) $atClab->id, (string) $nepali->id], $page->get('workerIds'));

        // A worker already in an open renewal is refused; one of another batch is found by search
        $page->set('workerIds', [...$page->get('workerIds'), (string) $inOpenRenewal->id])->call('submit')->assertHasErrors('workerIds');
        $page->set('search', 'Nur Islam')->assertSee('Nur Islam')
            ->set('workerIds', [(string) $due->id, (string) $atClab->id, (string) $nepali->id, (string) $otherBatch->id]);

        // Two nationalities: staff confirm before one draft each is opened
        $page->call('submit')->assertHasNoErrors()->assertNoRedirect();
        $this->assertSame(1, OutsourceRenewal::count());
        $page->call('submit', true)->assertRedirect(route('outsource-renewals.index', ['stage' => 'draft']));

        $opened = OutsourceRenewal::whereKeyNot($inOpenRenewal->id)->where('arrival_batch_no', 1)->get()->keyBy('nationality');
        $this->assertSame(['Bangladesh' => 3, 'Nepal' => 1], $opened->map->workers_count->sort()->reverse()->all());
        $this->assertSame(['draft', 'draft'], $opened->pluck('status')->values()->all());
        $this->assertEqualsCanonicalizing([$due->id, $atClab->id, $otherBatch->id], $opened['Bangladesh']->workers()->pluck('worker_id')->all());
        // A draft changes no worker's status yet
        $this->assertSame('Hired', $due->fresh()->substatus);
        $this->assertNotContains($notYetDue->id, OutsourceRenewal::workerIdsInOpenRenewals());
    }

    public function test_fomema_results_are_keyed_in_an_unfit_worker_appeals_once_and_one_still_unfit_is_sent_home_on_com(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $fit = $this->worker($contractor, 'Abdul Karim', 40);
        $unfit = $this->worker($contractor, 'Rahim Uddin', 40);
        $appealing = $this->worker($contractor, 'Jamal Hossain', 40);
        $renewal = $this->renewal([$fit, $unfit, $appealing]);
        [$fitLine, $unfitLine, $appealLine] = [$this->line($renewal, $fit), $this->line($renewal, $unfit), $this->line($renewal, $appealing)];
        $show = fn () => Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $renewal->fresh()]);
        $show()->assertSeeInOrder(['1. FOMEMA process started', 'Next', '2. Processed by Operation'])
            ->assertSee(route('outsource-renewals.fomema', ['renewal' => $renewal, 'action' => 'registered']), false);
        $ticks = "ticks.c{$contractor->id}";

        // Recorded on its own page, back on the renewal after
        $this->fomemaPage($renewal)->assertSee('Record FOMEMA')
            ->assertSet($ticks, [(string) $fitLine->id, (string) $appealLine->id, (string) $unfitLine->id])
            ->set('date', today()->subDays(3)->toDateString())->call('submit')->assertHasNoErrors()
            ->assertRedirect(route('outsource-renewals.show', $renewal));
        $this->assertSame(['registered'], $renewal->workers()->distinct()->pluck('fomema_status')->all());
        $this->assertSame('Nurul Nadia', $fitLine->fresh()->fomema_registered_by);
        // The first step on the Approval tab: FOMEMA started, ticked once the workers are registered, on that day
        $started = ['1. FOMEMA process started', 'Done', 'Nurul Nadia', today()->subDays(3)->format('d M Y'), '2. Processed by Operation'];
        $show()->assertSeeInOrder($started);
        // The draft is now at FOMEMA started, still a draft to change and process; returned for correction, it is back there
        $this->assertSame(['fomema', 'FOMEMA started', true], [$renewal->fresh()->status, $renewal->fresh()->stageLabel(), $renewal->fresh()->isDraft()]);
        $this->assertSame(3, OutsourceRenewal::journeyCounts()['fomema_started']);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $this->assertSame([$renewal->id], OutsourceRenewal::waitingFor($operation)->pluck('id')->all());
        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal->fresh()])->call('startProcess')->call('markProcessed')->assertHasNoErrors();
        $this->assertSame('in_approval', $renewal->fresh()->status);
        $this->assertNull($renewal->fresh()->approvalRequest->returnForCorrection($finance, 'Wrong clinic.'));
        $this->assertSame(['fomema', null], [$renewal->fresh()->status, $renewal->fresh()->processed_at]);

        $this->fomemaPage($renewal)->set('action', 'suitable')->set($ticks, [(string) $fitLine->id])->call('submit')->assertHasNoErrors();
        $this->assertSame('suitable', $fitLine->fresh()->fomema_status);
        // Unfit needs the reason, kept on each worker ticked and in the tracking log
        $this->fomemaPage($renewal, 'unfit')->set($ticks, [(string) $unfitLine->id, (string) $appealLine->id])
            ->call('submit')->assertHasErrors(['unfitReason' => 'required'])
            ->set('unfitReason', ' Tuberculosis ')->call('submit')->assertHasNoErrors();
        $this->assertSame([null, 'Tuberculosis', 'Tuberculosis'], [$fitLine->fresh()->fomema_unfit_reason, $unfitLine->fresh()->fomema_unfit_reason, $appealLine->fresh()->fomema_unfit_reason]);
        $this->assertSame('FOMEMA: result: unfit (Tuberculosis) for Jamal Hossain and Rahim Uddin.', $renewal->logs()->value('remarks'));
        // The results don't change when FOMEMA started
        $show()->assertSee('Result '.today()->format('d M Y').' · Tuberculosis')->assertSeeInOrder($started);
        // Only the unfit can appeal
        $this->fomemaPage($renewal, 'appealed')->assertSet($ticks, [(string) $appealLine->id, (string) $unfitLine->id])
            ->assertSee('Result '.today()->format('d M Y').' · Tuberculosis')
            ->set($ticks, [(string) $fitLine->id])->call('submit')->assertHasErrors("{$ticks}.0")
            ->set($ticks, [(string) $appealLine->id])->call('submit')->assertHasNoErrors();
        $this->assertSame('Tuberculosis', $appealLine->fresh()->fomema_unfit_reason, 'Kept through the appeal.');
        $this->fomemaPage($renewal, 'unfit')->set($ticks, [(string) $appealLine->id])->set('unfitReason', 'Hepatitis B')->call('submit')->assertHasNoErrors();
        $this->assertSame('Hepatitis B', $appealLine->fresh()->fomema_unfit_reason);
        // Put right as suitable: the reason goes
        $this->fomemaPage($renewal, 'suitable')->set($ticks, [(string) $unfitLine->id])->call('submit')->assertHasNoErrors();
        $this->assertNull($unfitLine->fresh()->fomema_unfit_reason);
        $this->fomemaPage($renewal, 'unfit')->set($ticks, [(string) $unfitLine->id])->set('unfitReason', 'Tuberculosis')->call('submit')->assertHasNoErrors();

        // Unfit again after an appeal: no second appeal
        $this->assertSame('Unfit after appeal', $appealLine->fresh()->fomemaLabel());
        $this->fomemaPage($renewal, 'appealed')->assertSet($ticks, [(string) $unfitLine->id]);

        // Sent home: COM is processed in e-CLAB; the worker leaves the renewal, Com-Unfit offered first
        $page = $show();
        $page->call('confirmRemove', $fitLine->id, true)->assertStatus(400);
        $page = Livewire::actingAs($this->staff())->test(Show::class, ['renewal' => $renewal->fresh()])
            ->call('confirmRemove', $unfitLine->id, true)
            ->assertSet('substatusAfter', OutsourceRenewal::COM_SUBSTATUS)->assertSet('statusAfter', 'inactive')
            ->call('sendHome')->assertHasNoErrors();
        $this->assertSame(['com', 'completed'], [$unfitLine->fresh()->outcome, $unfitLine->fresh()->stage]);
        $this->assertSame(['inactive', 'Com-Unfit'], [$unfit->fresh()->status, $unfit->fresh()->substatus]);
        $this->assertStringContainsString('Rahim Uddin (BD', $renewal->logs()->first()->remarks);
        $this->assertSame(2, $renewal->fresh()->workers()->whereNull('outcome')->count());
    }

    public function test_a_processed_renewal_goes_for_approval_with_fomema_results_still_to_come_and_its_last_approval_sends_each_worker_on_to_fwcms(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $suitable = $this->worker($contractor, 'Abdul Karim', 40);
        $waiting = $this->worker($contractor, 'Rahim Uddin', 40, ['status' => 'inactive', 'substatus' => 'Leave With Notice']);
        $renewal = $this->renewal([$suitable, $waiting]);
        $this->line($renewal, $suitable)->update(['fomema_status' => 'suitable']);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $hou = $this->holding('hou_operation', 'Lim Siew Peng');
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $page = fn (User $user) => Livewire::actingAs($user)->test(Show::class, ['renewal' => $renewal->fresh()]);

        $page($this->staff())->assertSee('Aida Kamaruddin can mark it as processed.')->call('startProcess')->assertForbidden();
        $page($operation)->call('startProcess')->call('markProcessed')->assertHasNoErrors();
        // Whoever processed it is its person in charge, and its workers are Renewal In-Progress, Active or Inactive as they were
        $this->assertSame(['in_approval', 'Pending Finance', 'Aida Kamaruddin', 'Aida Kamaruddin'], [$renewal->fresh()->status, $renewal->fresh()->stageLabel(), $renewal->fresh()->processed_by, $renewal->fresh()->person_in_charge]);
        $this->assertSame([PermitRenewal::IN_PROGRESS_SUBSTATUS, 'active'], [$suitable->fresh()->substatus, $suitable->fresh()->status]);
        $this->assertSame([PermitRenewal::IN_PROGRESS_SUBSTATUS, 'inactive'], [$waiting->fresh()->substatus, $waiting->fresh()->status]);

        $request = $renewal->approvalRequest()->sole();
        $this->assertSame([true, false], [$request->canBeDecidedBy($finance), $request->canBeDecidedBy($hou)]);
        $this->approves($finance, $renewal);
        $this->approves($hou, $renewal);

        $this->assertSame('Pending CEO', $renewal->fresh()->stageLabel());
        Livewire::actingAs($ceo)->test(Notifications::class)
            ->call('showRequest', $request->id)->assertSee($renewal->workorder_no)
            ->assertSeeInOrder(['Approval chain', 'Aida Kamaruddin', 'Requester', 'Chong Mei Ling', 'Finance', 'Lim Siew Peng', 'HOU Operation', 'Datuk Hamid', 'CEO', 'waiting'])
            ->call('approve')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame('approved', $renewal->status);
        // Each worker goes on alone, the one still waiting for FOMEMA too: they follow once their result is in. Each
        // worker's move is in the Activity Logs, by the CEO
        $this->assertSame(['approved', 'approved'], $renewal->workers()->pluck('stage')->all());
        $this->assertSame(2, ActivityLog::where('subject_type', $renewal->workers()->first()->getMorphClass())->where('user_id', $ceo->id)
            ->where('action', 'updated')->get()->filter(fn (ActivityLog $log) => ($log->fields['stage'] ?? null) === [null, 'approved'])->count());
        $this->assertSame([], $renewal->pendingSteps()[0]['held']->all());
        $this->assertSame(['Rahim Uddin'], $renewal->pendingSteps()[0]['waiting']->pluck('name')->all());
        // Who processed it hears it once, from the request
        $this->assertSame($request->id, $operation->unreadNotifications()->sole()->data['approval_request_id']);
    }

    public function test_processing_a_renewal_leaves_out_the_workers_sent_home_and_one_with_none_left_is_only_returned(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $going = $this->worker($contractor, 'Abdul Karim', 40);
        $home = $this->worker($contractor, 'Rahim Uddin', 40, ['status' => 'inactive', 'substatus' => 'Com-Unfit']);
        $renewal = $this->renewal([$going, $home], 'fomema');
        $renewal->workers()->update(['fomema_status' => 'unfit', 'fomema_registered_at' => today()]);
        $this->line($renewal, $home)->update(['outcome' => 'com', 'stage' => 'completed']);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');

        $this->assertNull($renewal->markProcessed($operation));
        $this->assertSame([PermitRenewal::IN_PROGRESS_SUBSTATUS, 'Com-Unfit'], [$going->fresh()->substatus, $home->fresh()->substatus]);

        // Its last worker sent home while in approval: nothing is left to approve
        $this->line($renewal, $going)->update(['outcome' => 'com', 'stage' => 'completed']);
        $request = $renewal->fresh()->approvalRequest;
        $this->assertSame("Can't approve: The renewal has no workers to renew.", $request->approve($finance));
        $this->assertSame('in_approval', $renewal->fresh()->status);
        $this->assertNull($request->returnForCorrection($finance, 'Every worker is unfit.'));
        $this->assertSame('fomema', $renewal->fresh()->status);
        $this->assertSame('The renewal has no workers to renew.', $renewal->fresh()->markProcessed($operation));
        $this->assertSame(0, OutsourceRenewal::waitingFor($operation)->count());
    }

    public function test_only_workers_fomema_found_suitable_go_to_fwcms_and_the_others_wait_or_are_put_on_hold_and_followed_up(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $ready = $this->worker($contractor, 'Abdul Karim', 40);
        $waiting = $this->worker($contractor, 'Rahim Uddin', 40);
        $held = $this->worker($contractor, 'Jamal Hossain', 40);
        $renewal = $this->renewal([$ready, $waiting, $held], 'approved');
        [$readyLine, $waitingLine, $heldLine] = [$this->line($renewal, $ready), $this->line($renewal, $waiting), $this->line($renewal, $held)];
        $waitingLine->update(['fomema_status' => 'registered']);
        $staff = $this->staff();
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()]);

        $page->call('startProgress', 'approved')
            ->assertSet('fwcmsChoices', [$readyLine->id => 'submit', $heldLine->id => 'submit', $waitingLine->id => 'wait'])
            ->set("fwcmsChoices.{$waitingLine->id}", 'submit')->call('submitToFwcms')->assertHasErrors('fwcmsChoices');
        $this->assertSame([null], $renewal->workers()->distinct()->pluck('fwcms_submitted_at')->all());

        $page->set("fwcmsChoices.{$waitingLine->id}", 'wait')->set("fwcmsChoices.{$heldLine->id}", 'details_to_correct')
            ->call('submitToFwcms')->assertHasNoErrors();
        $this->assertSame(['submitted', 'approved', 'approved'], [$readyLine->fresh()->stage, $waitingLine->fresh()->stage, $heldLine->fresh()->stage]);
        $this->assertSame(['Details to amend', null], [$heldLine->fresh()->holdLabel(), $waitingLine->fresh()->hold_reason]);
        $this->assertSame('approved', $renewal->fresh()->status);

        $this->travel(OutsourceRenewal::HOLD_DAYS + 1)->days();
        $this->assertTrue(OutsourceRenewal::followUp('held')->whereKey($renewal->id)->exists());
        $this->assertTrue(OutsourceRenewal::followUp('fomema')->whereKey($renewal->id)->exists());

        // Its result in, the worker who waited goes; the one on hold stays until let go
        $this->fomemaPage($renewal, 'suitable')->set("ticks.c{$contractor->id}", [(string) $waitingLine->id])->call('submit')->assertHasNoErrors();
        $this->actingAs($staff);
        $page->call('startProgress', 'approved')
            ->assertSet('fwcmsChoices', [$waitingLine->id => 'submit', $heldLine->id => 'details_to_correct'])
            ->call('submitToFwcms')->assertHasNoErrors();
        $this->assertSame('submitted', $waitingLine->fresh()->stage);
        $this->assertFalse(OutsourceRenewal::followUp('fomema')->whereKey($renewal->id)->exists());
        // The renewal is at its least advanced worker's stage, the one on hold left out, until they are let go
        $this->assertSame('submitted', $renewal->fresh()->status);

        $page->call('releaseHold', $heldLine->id);
        $this->assertSame([null, null], [$heldLine->fresh()->hold_reason, $heldLine->fresh()->held_at]);
        $this->assertSame('approved', $renewal->fresh()->status);
    }

    public function test_the_lanjutan_payment_is_split_so_no_request_is_over_rm_50000_and_goes_through_operation_finance_hou_and_the_ceo(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $workers = collect(range(1, 49))->map(fn (int $i) => $this->worker($contractor, sprintf('Worker %02d', $i), 40));
        $renewal = $this->renewal($workers->all(), 'submitted');
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $hou = $this->holding('hou_operation', 'Lim Siew Peng');
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $page = fn (User $user) => Livewire::actingAs($user)->test(Show::class, ['renewal' => $renewal->fresh()]);

        // The renewal's next step opens a new payment request, for Lanjutan with every worker ticked
        $page($this->staff())->assertSee($renewal->paymentPage('lanjutan'));
        $staffPage = $this->paymentPage($renewal)->assertSet('purpose', 'lanjutan')->assertSet('amount', '2055.00');
        $this->assertCount(49, $staffPage->get('ticks')["c{$contractor->id}"]);
        $this->assertSame([24, 24, 1], array_column($staffPage->instance()->plan, 'count'));

        $staffPage->set('amount', '2080.50')->call('submit')->assertHasNoErrors()
            ->assertRedirect(route('payment-requests.index'));
        $requests = PaymentRequest::orderBy('id')->get();
        $this->assertSame([24, 24, 1], $requests->pluck('workers_count')->all());
        $this->assertSame(['49932.00', '49932.00', '2080.50'], $requests->pluck('total_amount')->all());
        // Each is sent for approval as it is asked for, in the name of who asked
        $this->assertSame([['in_approval', 'payment_lanjutan', 'pending', 'Nurul Nadia']],
            $requests->map(fn (PaymentRequest $request) => [$request->status, $request->approvalRequest->flow_type, $request->approvalRequest->status, $request->approvalRequest->requested_by_name])->unique()->values()->all());
        $this->assertSame(3, $requests->pluck('reference_no')->unique()->count());
        // The amount is offered again next time; a worker is never on two Lanjutan requests
        $this->assertSame(2080.5, PaymentRequest::defaultAmount('lanjutan'));
        $this->paymentPage($renewal, 'lanjutan')->assertSet('ticks', [])->call('submit')->assertHasErrors('ticks');

        $small = $requests->last();
        $this->assertFalse($small->approvalRequest->canBeDecidedBy($finance));
        foreach ([[$operation, 'Pending Operation Officer'], [$finance, 'Pending Finance'], [$hou, 'Pending HOU Operation'], [$ceo, 'Pending CEO']] as [$approver, $stage]) {
            $this->assertSame($stage, $small->fresh()->stageLabel());
            $this->assertTrue(PaymentRequest::waitingForDecisionBy($approver)->whereKey($small->id)->exists());
            $this->approves($approver, $small);
        }
        $this->assertSame('approved', $small->fresh()->status);
        // Those on the Mark as paid list are told
        $this->assertSame("Payment request {$small->reference_no} approved, to pay", $finance->unreadNotifications()->sole()->data['title']);

        // Finance pay it and mark it paid: its worker waits for the ePass, the others don't move
        $this->requestPage($small, $operation)->call('startPaid')->assertForbidden();
        $this->requestPage($small, $finance)->call('startPaid')->set('paymentRef', 'FPX2612001')->call('markPaid')->assertHasNoErrors();
        $this->assertSame(['paid', 'FPX2612001'], [$small->fresh()->status, $small->fresh()->payment_ref]);
        $this->assertSame(['paid'], $small->workers()->pluck('stage')->all());
        $this->assertSame(48, $renewal->workers()->where('stage', 'submitted')->count());
        $this->assertSame('submitted', $renewal->fresh()->status);
    }

    public function test_a_fomema_checkup_is_rm_223_56_a_worker_with_a_rm_3_fee_a_request_approved_by_finance_in_notifications_and_marked_paid_by_the_mark_as_paid_list(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal([$karim = $this->worker($contractor, 'Abdul Karim', 40), $rahim = $this->worker($contractor, 'Rahim Uddin', 40)]);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $offTheList = User::factory()->create(['name' => 'Wong Ah Kow', 'role' => User::ROLE_STAFF]);
        $group = "c{$contractor->id}";

        // Only once FOMEMA started: a worker registered on it
        $this->paymentPage($renewal, 'fomema')->assertSet('ticks', [])->assertSee('Start FOMEMA first');
        $registered = ['fomema_status' => 'registered', 'fomema_registered_at' => today(), 'fomema_registered_by' => 'Nurul Nadia'];
        $this->line($renewal, $karim)->update($registered);
        $this->paymentPage($renewal, 'fomema')->assertSet('ticks', [$group => [(string) $this->line($renewal, $karim)->id]])
            ->assertSee('1 worker not registered on FOMEMA yet is left out')
            ->set("ticks.{$group}", [(string) $this->line($renewal, $rahim)->id])->call('submit')->assertHasErrors("ticks.{$group}.0");
        $this->line($renewal, $rahim)->update($registered);

        // The amount is set, with the fee once a request, counted towards the RM 50,000
        $this->paymentPage($renewal, 'fomema')->assertSee('RM 223.56 a worker, with a RM 3.00 convenience fee on each request')
            ->set('amount', '190')->call('submit')->assertHasNoErrors();
        $request = PaymentRequest::sole();
        $this->assertSame(['fomema', 'Pending Finance', '223.56', '3.00', '450.12'],
            [$request->purpose, $request->stageLabel(), $request->amount_per_worker, $request->fee, $request->total_amount]);
        $this->assertSame([223.56, 223.56], $request->workers->map(fn ($line) => (float) $line->pivot->amount)->all());
        $this->assertSame('RM 223.56 each + RM 3.00 fee', $request->amountDetail());
        $this->assertSame([[0, 1]], PaymentRequest::split([25000, 24997], 3.0));
        $this->assertSame([[0], [1]], PaymentRequest::split([25000, 24998], 3.0));

        // Finance have it in their notifications, and its own page opens it there
        $this->assertSame("Payment request {$request->reference_no} needs your approval", $finance->unreadNotifications()->sole()->data['title']);
        $this->assertSame([true, false], [$request->approvalRequest->canBeDecidedBy($finance), $request->approvalRequest->canBeDecidedBy($operation)]);
        $link = route('notifications', ['request' => $request->approvalRequest->id]);
        $this->requestPage($request, $finance)->assertSeeHtml($link);
        $this->requestPage($request, $operation)->assertDontSeeHtml($link);
        $this->approves($finance, $request);
        $this->assertSame('approved', $request->fresh()->status);
        $this->assertSame("Payment request {$request->reference_no} approved, to pay", $finance->unreadNotifications()->sole()->data['title']);

        // Paid by the Mark as paid list's members, not by everyone in Finance
        $this->assertSame(0, $offTheList->unreadNotifications()->count());
        $this->requestPage($request, $offTheList)->assertDontSeeHtml('wire:click="startPaid')->call('startPaid')->assertForbidden();
        $this->requestPage($request, $finance)->call('startPaid')->call('markPaid')->assertHasNoErrors();
        $this->assertSame('paid', $request->fresh()->status);
        // FOMEMA paid moves no worker on: the renewal still waits for its approval
        $this->assertSame([null], $renewal->workers()->distinct()->pluck('stage')->all());
    }

    public function test_a_payment_request_returned_for_correction_is_sent_again_as_it_is_or_cancelled_and_is_never_taken_back(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal([$worker = $this->worker($contractor, 'Abdul Karim', 40)]);
        $this->line($renewal, $worker)->update(['fomema_status' => 'registered', 'fomema_registered_at' => today()]);
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $staff = $this->staff();
        $this->paymentPage($renewal, 'fomema', $staff)->call('submit')->assertHasNoErrors();
        $request = PaymentRequest::sole();
        $this->assertFalse($request->approvalRequest->canBeTakenBackBy($staff), 'It is cancelled instead.');

        $this->assertNull($request->approvalRequest->returnForCorrection($finance, 'The clinic is wrong.'));
        $this->assertSame(['draft', 'Returned'], [$request->fresh()->status, $request->fresh()->stageLabel()]);
        Livewire::actingAs($staff)->withQueryParams(['tab' => 'payments'])->test(Show::class, ['renewal' => $renewal->fresh()])->assertSee('Chong Mei Ling: The clinic is wrong.');
        $page = $this->requestPage($request, $staff)->call('sendAgain')->assertHasNoErrors();
        $this->assertSame(['in_approval', 2, 'pending'], [$request->fresh()->status, $request->fresh()->approvalRequest->round, $request->fresh()->approvalRequest->status]);
        $page->call('sendAgain')->assertForbidden();
        $this->assertSame(2, $request->approvalRequests()->count(), 'Sent once, however often it is clicked.');

        // Cancelled while it waits: its request is withdrawn, and no longer waits for Finance
        $this->requestPage($request, $staff)->call('startCancel')->call('cancel')->assertHasErrors('cancelReason')
            ->set('cancelReason', 'Another clinic.')->call('cancel')->assertHasNoErrors();
        $this->assertSame(['cancelled', 'withdrawn', 0], [$request->fresh()->status, $request->fresh()->approvalRequest->status, $finance->unreadNotifications()->count()]);
        $this->assertStringContainsString('withdrawn', (string) $request->fresh()->approvalRequest->approve($finance));
        $this->assertSame('cancelled', $request->fresh()->status);
    }

    public function test_a_rejected_payment_request_ends_like_a_cancelled_one_and_its_workers_go_on_another(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal([$worker = $this->worker($contractor, 'Abdul Karim', 40), $other = $this->worker($contractor, 'Rahim Uddin', 40)]);
        $renewal->workers()->update(['fomema_status' => 'registered', 'fomema_registered_at' => today()]);
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $staff = $this->staff();
        $this->paymentPage($renewal, 'fomema', $staff)->call('submit')->assertHasNoErrors();
        $request = PaymentRequest::sole();
        $rejects = fn (string $note) => Livewire::actingAs($finance)->test(Notifications::class)
            ->call('showRequest', $request->approvalRequest->id)->set('decisionNote', $note)->call('reject');

        // Until a Super Admin switches Reject on for this kind of payment, Finance can only return it
        $rejects('Not needed.')->assertForbidden();
        $this->assertSame('in_approval', $request->fresh()->status);
        Livewire::actingAs(User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]))->test(ApprovalSteps::class)
            ->set('rejects.'.ApprovalFlow::ofType('payment_fomema')->id, true)->assertHasNoErrors();
        $rejects('Paid by the contractor.')->assertHasNoErrors();

        // It ends there, with the reason on the Payments tab and to whoever asked: nothing to pay, send again or cancel
        $request->refresh();
        $this->assertSame(['rejected', 'Rejected', false], [$request->status, $request->stageLabel(), $request->canCancel($staff)]);
        $this->assertSame('Rejected by Chong Mei Ling: Paid by the contractor. Its workers can go on another request, in Renewal > Payment Requests.',
            $staff->unreadNotifications()->sole()->data['text']);
        $this->assertFalse(PaymentRequest::toPayBy($finance)->exists());
        $this->assertFalse(OutsourceRenewal::followUp('unpaid')->exists());
        $page = fn () => Livewire::actingAs($staff)->withQueryParams(['tab' => 'payments'])->test(Show::class, ['renewal' => $renewal->fresh()]);
        $page()->assertSee('Chong Mei Ling: Paid by the contractor.');
        $this->requestPage($request, $staff)->assertDontSeeHtml('wire:click="sendAgain')->assertDontSeeHtml('wire:click="startCancel')
            ->call('startCancel')->assertForbidden();
        $this->assertStringContainsString('is “Rejected” now', (string) $request->fresh()->sendForApproval($staff));

        // Its workers can leave the draft, or go on another request
        $page()->call('confirmRemove', $this->line($renewal, $other)->id)->call('removeWorker')->assertHasNoErrors();
        $this->paymentPage($renewal, 'fomema', $staff)->assertSee('Abdul Karim')->call('submit')->assertHasNoErrors();
        $this->assertSame(['rejected', 'in_approval'], $renewal->paymentRequests()->reorder('id')->pluck('status')->all());
        $this->assertSame(1, OutsourceRenewal::followUp('unpaid')->count());
        $page()->call('confirmRemove', $this->line($renewal, $worker)->id)->call('removeWorker')->assertStatus(400);
    }

    public function test_the_workers_of_a_rejected_lanjutan_request_need_their_payment_asked_for_again(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal([$worker = $this->worker($contractor, 'Abdul Karim', 40)], 'submitted');
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        ApprovalFlow::ofType('payment_lanjutan')->update(['can_reject' => true]);
        $this->paymentPage($renewal, 'lanjutan', $operation)->call('submit')->assertHasNoErrors();
        $request = PaymentRequest::sole();
        $this->assertNull($request->approvalRequest->approve($operation));
        $this->assertSame('Lanjutan payment in approval', $this->line($renewal, $worker)->progressLabel());

        $this->assertNull($request->fresh()->approvalRequest->reject($finance, 'Wrong amount.'));

        $line = $this->line($renewal, $worker);
        $this->assertSame(['submitted', 'To request Lanjutan payment', true], [$line->stage, $line->progressLabel(), $line->canBeInPaymentFor('lanjutan')]);
        $this->assertSame('submitted', $renewal->fresh()->status);
        $this->assertStringContainsString('Wrong amount.', $renewal->logs()->reorder('id', 'desc')->first()->remarks);
    }

    public function test_a_payment_request_over_the_limit_is_not_approved_at_any_step(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal([$this->worker($contractor, 'Abdul Karim', 40)], 'submitted');
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $this->paymentPage($renewal, 'lanjutan', $operation)->call('submit')->assertHasNoErrors();
        $request = PaymentRequest::sole();
        $request->update(['total_amount' => PaymentRequest::LIMIT + 1]);

        $this->assertStringContainsString('RM 50,000', $request->fresh()->approvalRequest->approve($operation));
        $this->assertSame(['in_approval', 'Pending Operation Officer'], [$request->fresh()->status, $request->fresh()->stageLabel()]);
    }

    public function test_the_switch_over_puts_each_earlier_renewal_and_payment_request_where_it_was_with_its_rounds(): void
    {
        $this->withOldApprovalColumns();
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $holding = fn (string $position, string $name): User => User::factory()->create(['name' => $name, 'position' => $position]);
        [$operation, $finance, $hou] = [$this->onStatusList($holding('operation', 'Aida Kamaruddin'), 'renewal.processed', 'outsource.processed'), $holding('finance', 'Chong Mei Ling'), $holding('hou_operation', 'Lim Siew Peng')];
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        ApprovalFlowStep::query()->update(['approver_id' => null]);
        $people = ['received' => $operation, 'processed' => $operation, 'checked' => $operation, 'finance_approved' => $finance, 'finance_verified' => $finance, 'hou_verified' => $hou, 'ceo_approved' => $ceo];
        $at = fn (int $hours): string => now()->startOfDay()->subDays(5)->addHours($hours)->toDateTimeString();

        // As they were before: steps on the record by round (null: waiting there), with a request from 22 Dec 2026 on; a
        // FOMEMA payment never had one. A PLKS renewal was received first, before 'received' went
        $chains = ['plks' => ['received', 'processed', 'finance_verified', 'hou_verified', 'ceo_approved'], 'renewal' => ['processed', 'finance_verified', 'hou_verified', 'ceo_approved'], 'lanjutan' => ['checked', 'finance_verified', 'hou_verified', 'ceo_approved'], 'fomema' => ['finance_approved']];
        $before = [
            'PLKS at Processed' => ['plks', 'in_approval', [[null, 'processed']], ['in_progress']],
            'PLKS at Finance, rejected by the CEO once' => ['plks', 'in_approval', [['returned', 'ceo_approved'], [null, 'finance_verified']], ['rejected', 'in_progress']],
            'PLKS returned when received' => ['plks', 'draft', [['returned', 'received']], ['returned']],
            'PLKS approved before there were requests' => ['plks', 'submitted', [['done', 'ceo_approved']], []],
            'at Processed' => ['outsource', 'in_approval', [[null, 'processed']], ['in_progress']],
            'at Processed, FOMEMA started' => ['outsource', 'in_approval', [[null, 'processed']], ['in_progress']],
            'at the CEO' => ['outsource', 'in_approval', [[null, 'ceo_approved']], ['pending']],
            'returned by Finance' => ['outsource', 'draft', [['returned', 'finance_verified']], ['returned']],
            'approved' => ['outsource', 'submitted', [['done', 'ceo_approved']], ['approved']],
            'never sent' => ['outsource', 'draft', [], []],
            'Lanjutan to check' => ['lanjutan', 'in_approval', [[null, 'checked']], ['in_progress']],
            'Lanjutan at HOU Operation' => ['lanjutan', 'in_approval', [[null, 'hou_verified']], ['in_progress']],
            'Lanjutan returned by the CEO' => ['lanjutan', 'draft', [['returned', 'ceo_approved']], ['rejected']],
            'FOMEMA at Finance, returned once' => ['fomema', 'in_approval', [['returned', 'finance_approved'], [null, 'finance_approved']], []],
            'FOMEMA paid' => ['fomema', 'paid', [['done', 'finance_approved']], []],
        ];
        $home = $this->renewal([$this->worker($contractor, 'Home', 40)], 'submitted');
        $records = collect($before)->map(function (array $was, string $which) use ($contractor, $home, $chains, $people, $at, $operation) {
            [$kind, $status, $rounds, $requests] = $was;
            $columns = ['status' => $status, 'approval_step' => ($last = end($rounds)) && $last[0] === null ? $last[1] : null, 'approval_round' => count($rounds), 'sent_by_id' => $rounds ? $operation->id : null];
            $record = match ($kind) {
                'plks' => PermitRenewal::create($columns + ['workorder_no' => PermitRenewal::nextWorkorderNo(today()), 'contractor_id' => $contractor->id, 'branch' => 'KL',
                    'submitted_at' => today(), 'created_by' => 'Nurul Nadia', 'sender_name' => 'Encik Izzat', 'sender_phone' => '+60123456789', 'eclab_no' => 'eCLAB-1', 'receipt_no' => 'OR-1']),
                'outsource' => $this->renewal([$this->worker($contractor, $which, 40)], $status, $columns),
                default => $home->paymentRequests()->create($columns + ['reference_no' => PaymentRequest::nextReferenceNo(), 'purpose' => $kind, 'amount_per_worker' => 2055, 'workers_count' => 1,
                    'total_amount' => 2055, 'requested_by' => 'Nurul Nadia', 'requested_user_id' => $operation->id]),
            };
            $chain = $chains[$kind] ?? $chains['renewal'];
            foreach ($rounds as $n => [$outcome, $stop]) {
                foreach (array_slice($chain, 0, array_search($stop, $chain, true) + ($outcome === null ? 0 : 1)) as $i => $key) {
                    DB::table("{$record->getMorphClass()}_approval_steps")->insert(["{$record->getMorphClass()}_id" => $record->id, 'round' => $n + 1, 'step' => $key, 'outcome' => $key === $stop ? $outcome : 'done', 'user_id' => $people[$key]->id, 'by_name' => $people[$key]->name,
                        'comment' => $key === $stop && $outcome === 'returned' ? 'Not complete.' : null, 'acted_at' => $at($n * 10 + $i + 1)]);
                }
            }
            foreach ($requests as $n => $requestStatus) {
                $by = in_array($requestStatus, ['approved', 'rejected', 'returned'], true) ? $people[$rounds[$n][1]] : null;
                DB::table('approval_requests')->insert(['subject_type' => $record->getMorphClass(), 'subject_id' => $record->id, 'round' => $n + 1, 'requested_by' => $operation->id, 'requested_by_name' => $operation->name,
                    'requested_at' => $at($n * 10), 'reached_ceo_at' => in_array($requestStatus, ['pending', 'approved', 'rejected'], true) ? $at($n * 10 + 3) : null, 'status' => $requestStatus,
                    'decided_by' => $by?->id, 'decided_by_name' => $by?->name, 'decided_at' => $by ? $at($n * 10 + 4) : null]);
            }

            return $record;
        });
        $records['at Processed, FOMEMA started']->workers()->update(['fomema_status' => 'registered', 'fomema_registered_at' => today()]);
        $migration = include database_path('migrations/2026_12_24_195628_switch_renewals_and_payments_to_approval_rounds.php');
        $standing = fn (): array => $records->map(function (PermitRenewal|OutsourceRenewal|PaymentRequest $record): array {
            $record = $record->fresh();

            return [$record->stageLabel(), $record->processed_by, $record->approvalRequests->map(fn (ApprovalRequest $request) => $request->status.': '
                .$request->steps->map(fn (ApprovalRequestStep $step) => $request->standingOf($step)[0])->implode(', '))->all()];
        })->all();

        $migration->up();
        $migration->up(); // again: nothing more

        $this->assertSame([
            'PLKS at Processed' => ['Draft', null, ['taken_back: Not reached, Not reached, Not reached']],
            'PLKS at Finance, rejected by the CEO once' => ['Pending Finance', 'Aida Kamaruddin', ['returned: Approved, Approved, Returned', 'pending: Waiting, Not reached, Not reached']],
            'PLKS returned when received' => ['Draft', null, ['returned: Not reached, Not reached, Not reached']],
            'PLKS approved before there were requests' => ['Submitted to FWCMS/JIM', 'Aida Kamaruddin', ['approved: Approved, Approved, Approved']],
            'at Processed' => ['Draft', null, ['taken_back: Not reached, Not reached, Not reached']],
            'at Processed, FOMEMA started' => ['FOMEMA started', null, ['taken_back: Not reached, Not reached, Not reached']],
            'at the CEO' => ['Pending CEO', 'Aida Kamaruddin', ['pending: Approved, Approved, Waiting']],
            'returned by Finance' => ['Draft', null, ['returned: Returned, Not reached, Not reached']],
            'approved' => ['Submitted to FWCMS/JIM', 'Aida Kamaruddin', ['approved: Approved, Approved, Approved']],
            'never sent' => ['Draft', null, []],
            'Lanjutan to check' => ['Pending Operation Officer', null, ['pending: Waiting, Not reached, Not reached, Not reached']],
            'Lanjutan at HOU Operation' => ['Pending HOU Operation', null, ['pending: Approved, Approved, Waiting, Not reached']],
            'Lanjutan returned by the CEO' => ['Returned', null, ['returned: Approved, Approved, Approved, Returned']],
            'FOMEMA at Finance, returned once' => ['Pending Finance', null, ['returned: Returned', 'pending: Waiting']],
            'FOMEMA paid' => ['Paid', null, ['approved: Approved']],
        ], $standing());

        // Each step's approver is who did it; they have what waits for them, and those who tick Processed what to process
        $this->assertSame([$operation->id, $finance->id, $hou->id, $ceo->id], ApprovalFlow::ofType('payment_lanjutan')->steps->pluck('approver_id')->all());
        $told = fn (User $user): int => $user->unreadNotifications()->where('type', ApprovalRequested::class)->count();
        $this->assertSame([1, 2, 1, 1], array_map($told, [$operation, $finance, $hou, $ceo]));
        $alert = $operation->unreadNotifications()->where('type', SystemAlert::class)->sole()->data['text'];
        $this->assertStringContainsString("PLKS renewals to process (drafts again): {$records['PLKS at Processed']->workorder_no}. Outsource renewals to process (drafts again): "
            ."{$records['at Processed']->workorder_no}, {$records['at Processed, FOMEMA started']->workorder_no}.", $alert);

        // And back: each waits where it did, with its history as it was, and FOMEMA payments with no request (a renewal keeps the one made for it)
        $rows = fn (): array => array_map(fn (string $table) => DB::table($table)->count(), ['permit_renewal_approval_steps', 'outsource_renewal_approval_steps', 'payment_request_approval_steps']);
        $kept = $rows();
        $migration->down();
        $this->assertSame(collect($before)->map(fn (array $was) => [$was[1], ($last = end($was[2])) && $last[0] === null ? $last[1] : null])->all(),
            $records->map(fn ($record) => [$record->fresh()->status, $record->fresh()->approval_step])->all());
        $this->assertSame([$kept, 0], [$rows(), ApprovalRequestStep::count()]);
        $this->assertSame(collect($before)->map(fn (array $was) => $was[3])->put('PLKS approved before there were requests', ['approved'])->all(), $records->map(fn ($record) => $record->approvalRequests()->pluck('status')->all())->all());

        // Forward once more, and what waits carries on from there
        $migration->up();
        $this->approves($hou, $records['Lanjutan at HOU Operation']);
        $this->approves($finance, $records['FOMEMA at Finance, returned once']);
        $this->assertNull($records['at Processed']->fresh()->markProcessed($operation));
        $this->assertSame(['Pending CEO', 'Approved, to pay', 'Pending Finance', 2], [$records['Lanjutan at HOU Operation']->fresh()->stageLabel(), $records['FOMEMA at Finance, returned once']->fresh()->stageLabel(),
            $records['at Processed']->fresh()->stageLabel(), $records['at Processed']->fresh()->approvalRequest->round]);
    }

    public function test_a_passport_changed_in_labour_before_the_epass_result_becomes_the_renewals_new_passport_and_is_not_moved_again(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $karim = $this->worker($contractor, 'Abdul Karim', 10, ['passport_expires_at' => '2027-01-31']);
        $rahim = $this->worker($contractor, 'Rahim Uddin', 10);
        $renewal = $this->renewal([$karim, $rahim], 'paid', workerAttributes: ['paid_at' => today()->subDays(3)]);
        $renewal->workers->each->markInProgress($renewal->approvalName(), 'Aida Kamaruddin');
        [$karimLine, $rahimLine] = [$this->line($renewal, $karim), $this->line($renewal, $rahim)];
        $rahimLine->update(['new_passport_no' => 'MP900001', 'new_passport_expires_at' => '2031-05-01']);
        $staff = $this->staff();
        $this->actingAs($staff);

        // A mistake put right in Labour corrects the renewal's copy of the passport no.: no new passport, none kept
        $typo = $karim->passport_no;
        Worker::correcting(fn () => $karim->update(['passport_no' => 'BD900001']));
        $this->assertSame(['BD900001', null, 0], [$karimLine->fresh()->passport_no, $karimLine->fresh()->new_passport_no, $karim->pastPassports()->count()]);
        $this->assertSame("Passport no. of Abdul Karim corrected from {$typo} to BD900001 in Labour.", $renewal->logs()->value('remarks'));
        [$first, $rahimFirst] = [$karim->passport_no, $rahim->passport_no];

        // A new passport in Labour becomes the renewal's new passport, noted in its tracking log
        $karim->update(['passport_no' => 'E3100200', 'old_passport_no' => $first, 'passport_expires_at' => '2036-03-01']);
        $this->assertSame(['E3100200', '2036-03-01'], [$karimLine->fresh()->new_passport_no, $karimLine->fresh()->new_passport_expires_at->toDateString()]);
        $this->assertSame('New passport E3100200 (expires 01 Mar 2036) for Abdul Karim, from their record in Labour.', $renewal->logs()->value('remarks'));
        // Its expiry put right follows; a new passport keyed in on the renewal stays
        $karim->update(['passport_expires_at' => '2036-03-02']);
        $this->assertSame('2036-03-02', $karimLine->fresh()->new_passport_expires_at->toDateString());
        $rahim->update(['passport_no' => 'X1234567', 'old_passport_no' => $rahimFirst]);
        $this->assertSame('MP900001', $rahimLine->fresh()->new_passport_no);
        // Back to the passport the renewal began with: no new passport
        $karim->update(['passport_no' => $first]);
        $this->assertNull($karimLine->fresh()->new_passport_no);
        $this->assertSame("Abdul Karim's passport is {$first} again in Labour: no new passport.", $renewal->logs()->value('remarks'));
        $karim->update(['passport_no' => 'E3100200', 'old_passport_no' => $first]);
        $passportsKept = $karim->pastPassports()->count();

        // The ePass result: a passport already on the record moves nothing, so Old passport no. keeps the one before it
        Livewire::actingAs($staff)->test(RecordEpassResult::class, ['renewal' => $renewal->fresh()])->call('submit')->assertHasNoErrors();
        $karim->refresh();
        $this->assertSame(['E3100200', $first, $passportsKept], [$karim->passport_no, $karim->old_passport_no, $karim->pastPassports()->count()]);
        $this->assertSame(['MP900001', 'X1234567'], [$rahim->fresh()->passport_no, $rahim->fresh()->old_passport_no]);

        // After the result, a change in Labour leaves the renewal as it is
        $karim->update(['passport_no' => 'E4000000']);
        $this->assertSame('E3100200', $karimLine->fresh()->new_passport_no);
    }

    public function test_the_epass_result_renews_the_permit_on_the_workers_record_and_each_worker_is_done_once_uploaded_to_eclab_or_kept_by_clab(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewed = $this->worker($contractor, 'Abdul Karim', 10);
        $notRenewed = $this->worker($contractor, 'Rahim Uddin', 10);
        $later = $this->worker($contractor, 'Jamal Hossain', 10);
        $atClab = $this->worker(Contractor::clab(), 'Nur Islam', 10);
        $renewal = $this->renewal([$renewed, $notRenewed, $later, $atClab], 'paid', workerAttributes: ['paid_at' => today()->subDays(3)]);
        $renewal->workers->each->markInProgress($renewal->approvalName(), 'Aida Kamaruddin');
        [$renewedLine, $notRenewedLine, $laterLine, $clabLine] = array_map(fn (Worker $w) => $this->line($renewal, $w), [$renewed, $notRenewed, $later, $atClab]);
        $staff = $this->staff();
        $newPermit = $renewed->permit_expires_at->copy()->addYearNoOverflow();

        Livewire::actingAs($staff)->test(RecordEpassResult::class, ['renewal' => $renewal])
            ->assertSet("permitExpiry.{$renewedLine->id}", $newPermit->toDateString())
            ->set("outcomes.{$notRenewedLine->id}", 'not_renewed')
            ->set("outcomes.{$laterLine->id}", 'pending')
            ->call('submit')->assertHasErrors(["outcomeNotes.{$notRenewedLine->id}" => 'required'])
            ->set("outcomeNotes.{$notRenewedLine->id}", 'Rejected by Immigration.')->set("substatusAfter.{$notRenewedLine->id}", 'Cancel Permit')
            ->call('submit')->assertHasNoErrors()->assertRedirect(route('outsource-renewals.show', $renewal));

        // Renewed: the new permit date on the worker's record, Hired again
        $this->assertSame([$newPermit->toDateString(), 'Hired'], [$renewed->fresh()->permit_expires_at->toDateString(), $renewed->fresh()->substatus]);
        $this->assertSame(['epass_received', 'renewed'], [$renewedLine->fresh()->stage, $renewedLine->fresh()->outcome]);
        // Not renewed: done, with the status chosen
        $this->assertSame(['completed', 'not_renewed'], [$notRenewedLine->fresh()->stage, $notRenewedLine->fresh()->outcome]);
        $this->assertSame('Cancel Permit', $notRenewed->fresh()->substatus);
        // Not in yet: still waiting
        $this->assertSame(['paid', PermitRenewal::IN_PROGRESS_SUBSTATUS], [$laterLine->fresh()->stage, $later->fresh()->substatus]);

        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()]);
        // The green card first, here paid by the employers, so with no payment request: then the TP
        $page->call('startProgress', 'epass_received')->assertSet('progressIds', [(string) $renewedLine->id, (string) $clabLine->id])
            ->set('proformaInvoice', 'PFHQP26120001234')->call('processGreenCards')->assertHasNoErrors();
        $this->assertSame(['gc_processed', 'PFHQP26120001234 · Paid by the employer', 'To record TP CIDB'],
            [$renewedLine->fresh()->stage, $renewedLine->fresh()->greenCardDetail(), $renewedLine->fresh()->progressLabel()]);
        $page->call('startProgress', 'gc_processed')->assertSet('progressIds', [(string) $renewedLine->id, (string) $clabLine->id])
            ->call('recordTp')->assertHasErrors(['cardValidUntil' => 'required'])
            ->set('cardValidUntil', '2027-12-15')->call('recordTp')->assertHasNoErrors();
        // The date on the TP is their green card's on their record in Labour
        $this->assertSame(['2027-12-15', '2027-12-15'], [$renewedLine->labourWorker->fresh()->green_card_expires_at->toDateString(), $clabLine->labourWorker->fresh()->green_card_expires_at->toDateString()]);
        $page->call('startProgress', 'tp_received')->call('complete')->assertHasNoErrors();
        // Uploaded to e-CLAB for the contractor; kept by CLAB for a worker back with CLAB
        $this->assertSame(['eclab', 'clab'], [$renewedLine->fresh()->completed_via, $clabLine->fresh()->completed_via]);
        $this->assertSame('paid', $renewal->fresh()->status);

        Livewire::actingAs($staff)->test(RecordEpassResult::class, ['renewal' => $renewal->fresh()])->call('submit')->assertHasNoErrors();
        $page = Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()]);
        $page->call('startProgress', 'epass_received')->call('processGreenCards');
        $page->call('startProgress', 'gc_processed')->set('cardValidUntil', today()->addYear()->toDateString())->call('recordTp');
        $page->call('startProgress', 'tp_received')->call('complete')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame(['completed', 3], [$renewal->status, $renewal->renewed_count]);
        $this->assertTrue($renewal->isDone());
    }

    public function test_the_money_for_the_green_cards_of_several_outsource_renewals_is_asked_for_together(): void
    {
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $jaya = $this->contractor('Jaya Teknik Sdn. Bhd.');
        $received = ['outcome' => 'renewed', 'epass_received_at' => today()->subDay(), 'epass_received_by' => 'Nurul Nadia'];
        $first = $this->renewal([$this->worker($mega, 'Abdul Karim', 10), $this->worker($jaya, 'Jamal Hossain', 10)], 'epass_received', workerAttributes: $received);
        $second = $this->renewal([$rahim = $this->worker($mega, 'Rahim Uddin', 10)], 'epass_received', workerAttributes: $received);
        $staff = $this->staff();
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $second])->assertSee('Next: Request green card payment')->assertSee('Paid by the employer');

        $page = $this->paymentPage($second, 'green_card', $staff)->assertSee($first->workorder_no)->assertSee('Jamal Hossain');
        $this->assertSame([(string) $this->line($second, $rahim)->id], $page->instance()->picked());
        $page->set('ticks', array_map(fn (array $group) => $group['workers']->map(fn ($line) => (string) $line->id)->all(), $page->instance()->groups))
            ->call('submit')->assertHasNoErrors();

        $request = PaymentRequest::sole();
        $this->assertSame([null, null, '105.00', "outsource renewals {$first->workorder_no} and {$second->workorder_no}"],
            [$request->outsource_renewal_id, $request->contractor_id, $request->total_amount, $request->forLabel()]);
        // Listed on both renewals, which wait for the money, and with its workorders where it is approved
        foreach ([$first, $second] as $renewal) {
            Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])->assertDontSee('Next: Request green card payment')
                ->set('tab', 'payments')->assertSee($request->reference_no);
        }
        $this->assertStringContainsString($second->workorder_no, implode(' ', $request->approvalRequest->brief()));

        $request->update(['status' => 'paid', 'paid_at' => today()]);
        $this->requestPage($request, $staff)->assertSee('Transfer to')->call('startProof')->set('proformaInvoice', 'PFHQP26120001234')->call('saveProof')->assertHasNoErrors();
        $this->assertSame(['gc_processed', 'gc_processed'], [$first->fresh()->status, $second->fresh()->status]);
        $this->assertSame(['PFHQP26120001234'], OutsourceRenewalWorker::pluck('proforma_invoice')->unique()->values()->all());
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $second->fresh()])->assertSee('Next: Record CIDB temporary pass');
    }

    public function test_uploading_to_eclab_asks_the_contractors_of_the_workers_ticked_about_their_runaway_workers(): void
    {
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $jaya = $this->contractor('Jaya Teknik Sdn. Bhd.');
        $runaway = ['status' => 'inactive', 'substatus' => 'Runaway'];
        $rafiq = $this->worker($mega, 'Rafiq Ahmed', -90, $runaway);
        $sohel = $this->worker($jaya, 'Sohel Rana', -90, $runaway);
        $this->worker(Contractor::clab(), 'Habib Khan', -90, $runaway);
        $workers = [$this->worker($mega, 'Abdul Karim', 10), $this->worker($jaya, 'Jamal Hossain', 10), $this->worker(Contractor::clab(), 'Nur Islam', 10)];
        $renewal = $this->renewal($workers, 'tp_received', workerAttributes: ['tp_received_at' => today()->subDay()]);
        [$megaLine, $jayaLine, $clabLine] = array_map(fn (Worker $w) => $this->line($renewal, $w), $workers);
        $staff = $this->staff();
        $asked = fn () => RunawayCheck::where('outsource_renewal_id', $renewal->id)->orderBy('worker_id')->pluck('answer', 'worker_id')->all();

        // Every worker ticked: the runaway workers of their contractors, each with its contractor; CLAB isn't asked
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal])
            ->call('startProgress', 'tp_received')
            ->assertSet('runawayAnswers', [$rafiq->id => '', $sohel->id => ''])
            ->assertSee(['Mega Bina Sdn. Bhd. · '.$rafiq->passport_no, 'Jaya Teknik Sdn. Bhd. · '.$sohel->passport_no], false)
            ->assertDontSee('Habib Khan')
            // Jamal Hossain unticked waits: Jaya Teknik isn't asked yet, the answer chosen for its worker goes
            ->set("runawayAnswers.{$sohel->id}", 'left_contractor')->set("runawayAnswers.{$rafiq->id}", 'with_contractor')
            ->set('progressIds', [(string) $megaLine->id, (string) $clabLine->id])
            ->assertSet('runawayAnswers', [$rafiq->id => 'with_contractor'])
            ->call('complete')->assertHasNoErrors();

        $this->assertSame([$rafiq->id => 'with_contractor'], $asked());
        $this->assertSame(['active', 'Hired', "Mega Bina Sdn. Bhd. said the worker is still with them (Outsource renewal {$renewal->workorder_no})."],
            [$rafiq->fresh()->status, $rafiq->fresh()->substatus, $rafiq->statusChanges()->value('reason')]);
        $this->assertContains("Asked Mega Bina Sdn. Bhd. about its runaway workers: Rafiq Ahmed ({$rafiq->passport_no}). Still with their contractor, set back to Hired: Rafiq Ahmed ({$rafiq->passport_no}).",
            $renewal->logs()->pluck('remarks')->all());

        // Jamal Hossain's turn: Jaya Teknik is asked, the answer to come
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->call('startProgress', 'tp_received')->assertSet('progressIds', [(string) $jayaLine->id])->assertSet('runawayAnswers', [$sohel->id => ''])
            ->call('complete')->assertHasNoErrors();
        $this->assertSame([$rafiq->id => 'with_contractor', $sohel->id => null], $asked());
        $this->assertSame('completed', $renewal->fresh()->status);

        // The answer comes after the renewal is complete
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->assertSee('Awaiting Jaya Teknik Sdn. Bhd.')
            ->assertSeeInOrder(['Runaway workers', 'Contractor', 'Sohel Rana', 'Jaya Teknik Sdn. Bhd.', 'Awaiting answer', 'Rafiq Ahmed', 'Mega Bina Sdn. Bhd.', 'Still with them'])
            ->call('startRunawayAnswers')->assertSet('runawayAnswers', [$sohel->id => ''])
            ->set("runawayAnswers.{$sohel->id}", 'left_contractor')->call('saveRunawayAnswers')->assertHasNoErrors();
        $this->assertSame([$rafiq->id => 'with_contractor', $sohel->id => 'left_contractor'], $asked());
        $this->assertSame(['Runaway', "No longer with their contractor: Sohel Rana ({$sohel->passport_no}). Cancel Permit due once the police report and fee are in."],
            [$sohel->fresh()->substatus, $renewal->logs()->value('remarks')]);
    }

    public function test_documents_uploaded_to_the_renewal_are_for_it_only_or_go_on_the_workers_records_too(): void
    {
        Storage::fake();
        $pdf = fn (string $name) => UploadedFile::fake()->create($name, 200, 'application/pdf');
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $abdul = $this->worker($mega, 'Abdul Karim', 10);
        $rahim = $this->worker($mega, 'Rahim Uddin', 10);
        $renewal = $this->renewal([$abdul, $rahim]);
        $staff = $this->staff();

        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal])
            ->set('incoming', [$pdf("FOMEMA {$abdul->passport_no}.pdf"), $pdf('Levy receipt.pdf')])
            ->assertSet('fileWorkers', [[(string) $this->line($renewal, $abdul)->id], []])
            ->set('fileFor.0', 'workers')->call('uploadDocuments')->assertHasNoErrors();

        $fomema = $renewal->documents()->where('file_name', "FOMEMA {$abdul->passport_no}.pdf")->sole();
        $onRecord = $abdul->documents()->sole();
        $this->assertSame(['medical', $fomema->path, $fomema->id, "From Outsource renewal {$renewal->workorder_no}"],
            [$onRecord->type, $onRecord->path, $onRecord->renewal_document_id, $onRecord->description]);
        $this->assertSame(0, $rahim->documents()->count());
        $this->assertSame("2 documents uploaded: FOMEMA {$abdul->passport_no}.pdf (on the record of Abdul Karim, as Medical (FOMEMA)), Levy receipt.pdf.", $renewal->logs()->value('remarks'));
        $this->actingAs($staff)->get(route('outsource-renewals.show', ['renewal' => $renewal, 'tab' => 'documents']))
            ->assertSeeInOrder(['Renewal documents', 'Levy receipt.pdf', 'This renewal', "FOMEMA {$abdul->passport_no}.pdf", 'Abdul Karim', 'On their records as Medical (FOMEMA)']);
    }

    public function test_fomema_is_registered_and_paid_for_one_contractors_workers_at_a_time_each_on_its_own_request(): void
    {
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $jaya = $this->contractor('Jaya Teknik Sdn. Bhd.');
        $seri = $this->contractor('Seri Bina Enterprise');
        $renewal = $this->renewal([$karim = $this->worker($mega, 'Abdul Karim', 40), $rahim = $this->worker($mega, 'Rahim Uddin', 40),
            $jamal = $this->worker($jaya, 'Jamal Hossain', 40), $sohel = $this->worker($seri, 'Sohel Rana', 40)]);
        $id = fn (Worker $worker) => (string) $this->line($renewal, $worker)->id;
        $none = ["c{$jaya->id}" => [], "c{$mega->id}" => [], "c{$seri->id}" => []];
        $inOrder = ['Jaya Teknik Sdn. Bhd.', 'Jamal Hossain', 'Mega Bina Sdn. Bhd.', 'Abdul Karim', 'Rahim Uddin', 'Seri Bina Enterprise', 'Sohel Rana'];

        // Registered on FOMEMA for one contractor's workers: the workers are a list a contractor, none ticked while there are more than one
        $this->fomemaPage($renewal)->assertSet('ticks', $none)->assertSeeInOrder($inOrder)
            ->call('submit')->assertHasErrors('ticks')
            ->set("ticks.c{$jaya->id}", [$id($jamal)])->call('submit')->assertHasNoErrors();
        $this->assertSame(['registered', null, null], [$this->line($renewal, $jamal)->fomema_status, $this->line($renewal, $karim)->fomema_status, $this->line($renewal, $sohel)->fomema_status]);
        $this->fomemaPage($renewal)->assertSet('ticks', $none)
            ->set("ticks.c{$mega->id}", [$id($karim), $id($rahim)])->set("ticks.c{$seri->id}", [$id($sohel)])->call('submit')->assertHasNoErrors();

        // The payment request lists the workers a contractor, none ticked while there are more than one: one contractor's is its own request
        $this->paymentPage($renewal, 'fomema')->assertSet('ticks', $none)->assertSeeInOrder($inOrder)
            ->call('submit')->assertHasErrors('ticks')
            ->set("ticks.c{$jaya->id}", [$id($jamal)])->call('submit')->assertHasNoErrors();
        $jayaRequest = PaymentRequest::sole();
        $this->assertSame([$jaya->id, 'Jaya Teknik Sdn. Bhd.', '226.56'], [$jayaRequest->contractor_id, $jayaRequest->contractorName(), $jayaRequest->total_amount]);
        $this->assertContains("Payment request {$jayaRequest->reference_no}: FOMEMA checkup, RM 226.56 for Jamal Hossain (Jaya Teknik Sdn. Bhd.).", $renewal->logs()->pluck('remarks')->all());
        $this->assertStringContainsString('for 1 worker of Jaya Teknik Sdn. Bhd. (outsource renewal', $jayaRequest->summaryLine());

        // FOMEMA's fees changed in Configuration since: the next request is at the new ones, the one asked for keeps its own
        Livewire::actingAs(User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]))->test(FomemaFees::class)->set('checkupFee', '230')->set('convenienceFee', '3.5')->call('save');

        // The other contractors' ticked together are one request, of no one contractor
        $this->paymentPage($renewal, 'fomema')->assertSet('ticks', ["c{$mega->id}" => [], "c{$seri->id}" => []])
            ->set("ticks.c{$mega->id}", [$id($karim), $id($rahim)])->set("ticks.c{$seri->id}", [$id($sohel)])
            ->assertSet('plan', [['contractors' => ['Mega Bina Sdn. Bhd.' => 2, 'Seri Bina Enterprise' => 1], 'count' => 3, 'fee' => 3.5, 'total' => 693.5]])
            ->call('submit')->assertHasNoErrors();
        $this->assertSame([null, '230.00', '3.50', '693.50'], array_values(PaymentRequest::latest('id')->first()->only('contractor_id', 'amount_per_worker', 'fee', 'total_amount')));
        $this->assertSame('226.56', $jayaRequest->fresh()->total_amount);
        Livewire::actingAs($this->staff())->withQueryParams(['tab' => 'payments'])->test(Show::class, ['renewal' => $renewal->fresh()])
            ->assertSeeInOrder([$jayaRequest->reference_no, 'FOMEMA checkup', 'Jaya Teknik Sdn. Bhd.']);
    }

    public function test_a_fomema_appeal_is_for_workers_found_unfit_each_at_the_amount_keyed_in_for_them(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal([$karim = $this->worker($contractor, 'Abdul Karim', 40), $rahim = $this->worker($contractor, 'Rahim Uddin', 40),
            $sohel = $this->worker($contractor, 'Sohel Rana', 40)]);
        $this->line($renewal, $karim)->update(['fomema_status' => 'unfit', 'fomema_registered_at' => today(), 'fomema_result_at' => today(), 'fomema_unfit_reason' => 'Tuberculosis']);
        $this->line($renewal, $rahim)->update(['fomema_status' => 'appealed', 'fomema_registered_at' => today(), 'fomema_appealed_at' => today(), 'fomema_unfit_reason' => 'Hepatitis B']);
        $this->line($renewal, $sohel)->update(['fomema_status' => 'suitable', 'fomema_registered_at' => today(), 'fomema_result_at' => today()]);
        [$karimId, $rahimId] = [(string) $this->line($renewal, $karim)->id, (string) $this->line($renewal, $rahim)->id];
        $day = today()->format('d M Y');

        // Unfit, appealed or not yet: each worker's amount is keyed in, as it depends on the appeal tests
        $this->paymentPage($renewal, 'fomema')->assertSeeInOrder(['FOMEMA checkup', 'FOMEMA appeal'])->assertDontSee('Amount a worker (RM)')
            ->set('purpose', 'fomema_appeal')->assertSet('ticks', ["c{$contractor->id}" => [$karimId, $rahimId]])
            ->assertSee("Result {$day} · Tuberculosis")->assertSee("Appealed {$day} · Hepatitis B")
            ->call('submit')->assertHasErrors(["workerAmounts.{$karimId}" => 'required', "workerAmounts.{$rahimId}" => 'required'])
            ->set("workerAmounts.{$karimId}", '150')->set("workerAmounts.{$rahimId}", '0')->call('submit')->assertHasErrors(["workerAmounts.{$rahimId}" => 'gt'])
            ->set("workerAmounts.{$rahimId}", '320.50')->assertSet('plan', [['contractors' => ['Mega Bina Sdn. Bhd.' => 2], 'count' => 2, 'fee' => 0.0, 'total' => 470.5]])
            ->call('submit')->assertHasNoErrors();
        Livewire::actingAs($this->staff())->withQueryParams(['tab' => 'payments'])->test(Show::class, ['renewal' => $renewal->fresh()])
            ->assertSee('RM 470.50')->assertSee("Each worker's own amount");
        $request = PaymentRequest::sole();
        $this->assertSame(['fomema_appeal', 'payment_fomema_appeal', null, '0.00', '470.50'],
            [$request->purpose, $request->approvalRequest->flow_type, $request->amount_per_worker, $request->fee, $request->total_amount]);
        $this->assertSame(['Abdul Karim' => 150.0, 'Rahim Uddin' => 320.5], $request->workers->mapWithKeys(fn ($line) => [$line->name => (float) $line->pivot->amount])->all());
        // Who the request pays for, and how much each, is in the Activity Logs
        $workerEntries = ActivityLog::where('subject_type', (new PaymentRequestWorker)->getMorphClass())->where('action', 'created')->get();
        $this->assertEqualsCanonicalizing([150.0, 320.5], $workerEntries->map(fn (ActivityLog $log) => (float) $log->fields['amount'][1])->all());
        // Each under the request's number, and with the request linked to its page
        $this->assertEqualsCanonicalizing(
            ["Payment request {$request->reference_no} · Abdul Karim ({$karim->passport_no})", "Payment request {$request->reference_no} · Rahim Uddin ({$rahim->passport_no})"],
            $workerEntries->pluck('subject_name')->all());
        $this->assertArrayNotHasKey('payment_request_id', $workerEntries->first()->fields);
        $entries = ActivityLog::where('subject_type', 'payment_request')->orWhere('parent_type', 'payment_request')->get();
        $this->assertSame(array_fill(0, $entries->count(), route('payment-requests.show', $request)),
            array_values(ActivityLog::pagesFor($entries)));

        // Never twice
        $this->paymentPage($renewal, 'fomema_appeal')->assertSet('ticks', [])->assertSee('No worker FOMEMA found unfit is waiting for an appeal request.');
    }

    public function test_closing_a_renewal_before_fwcms_cancels_its_open_payment_requests_and_frees_its_workers(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $worker = $this->worker($contractor, 'Abdul Karim', 40);
        $renewal = $this->renewal([$worker]);
        $this->line($renewal, $worker)->update(['fomema_status' => 'registered', 'fomema_registered_at' => today()]);
        $staff = $this->staff();
        $this->paymentPage($renewal, 'fomema', $staff)->call('submit')->assertHasNoErrors();
        $this->assertNotContains($worker->id, OutsourceRenewal::eligibleWorkers()->pluck('workers.id')->all());

        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->call('startClose')->call('closeRenewal')->assertHasErrors('actionReason')
            ->set('actionReason', 'The contractor ended the contract.')->call('closeRenewal')->assertHasNoErrors();

        $renewal->refresh();
        $this->assertSame(['closed', true], [$renewal->status, $renewal->isDone()]);
        $this->assertSame('cancelled', PaymentRequest::sole()->status);
        $this->assertContains($worker->id, OutsourceRenewal::eligibleWorkers()->pluck('workers.id')->all());
        // Closed, its FOMEMA page sends you back to it, and no payment can be asked for
        $this->fomemaPage($renewal, 'registered', $staff)->assertRedirect(route('outsource-renewals.show', $renewal));
        $this->paymentPage($renewal, 'fomema', $staff)->assertSet('renewalId', '')->assertSee('Choose the renewal to see its workers.')->call('submit')->assertHasErrors('renewalId');

        // Once a worker is submitted on FWCMS it can't be closed
        $submitted = $this->renewal([$this->worker($contractor, 'Rahim Uddin', 40)], 'submitted');
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $submitted])->call('startClose')->assertStatus(400);
    }

    public function test_closing_a_processed_renewal_puts_each_workers_status_back_only_when_asked(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $hired = $this->worker($contractor, 'Abdul Karim', 40);
        $expired = $this->worker($contractor, 'Rahim Uddin', -5, ['substatus' => 'Permit Expired']);
        $sentHome = $this->worker($contractor, 'Jamal Mia', 40);
        $state = fn (Worker $worker) => $worker->fresh()->substatus;
        $returned = function (array $workers) use ($operation, $finance): OutsourceRenewal {
            $renewal = $this->renewal($workers);
            $this->assertNull($renewal->markProcessed($operation));
            $this->assertNull($renewal->approvalRequest->returnForCorrection($finance, 'The contractor withdrew it.'));

            return $renewal->fresh();
        };
        $page = fn (OutsourceRenewal $renewal) => Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->call('startClose')->set('actionReason', 'The contractor ended the contract.');

        // Not asked for: they stay Renewal In-Progress
        $renewal = $returned([$hired]);
        $page($renewal)->assertSet('putStatusBack', false)->assertSee('Abdul Karim is still Renewal In-Progress')->call('closeRenewal')->assertHasNoErrors();
        $this->assertSame(['closed', 'Renewal In-Progress'], [$renewal->fresh()->status, $state($hired)]);

        // Asked for: back as they were. One sent home from it, in another renewal since, is left to that one
        $renewal = $returned([$expired, $sentHome]);
        $this->line($renewal, $sentHome)->update(['outcome' => 'com']);
        $page($renewal)->assertSee('Rahim Uddin is still Renewal In-Progress')->set('putStatusBack', true)->call('closeRenewal')->assertHasNoErrors();
        $this->assertSame(['closed', true], [$renewal->fresh()->status, $renewal->fresh()->isDone()]);
        $this->assertSame(['Permit Expired', 'Renewal In-Progress'], [$state($expired), $state($sentHome)]);
        $this->assertSame("Outsource renewal {$renewal->workorder_no} closed: The contractor ended the contract.", $expired->statusChanges()->reorder('id', 'desc')->first()->reason);

        // In-Progress before the renewal, so with no earlier status kept: said so, with nothing to tick
        $this->assertSame('Renewal In-Progress', $state($hired));
        $renewal = $returned([$hired]);
        $page($renewal)->assertDontSeeHtml('wire:model="putStatusBack"')->assertSee('Abdul Karim was Renewal In-Progress before this renewal');
    }

    /** @return array{0: OutsourceRenewal, 1: User, 2: User} a renewal of $workers rejected in approval, whoever sent it, and Finance, who rejected it */
    private function rejected(array $workers, ?callable $before = null): array
    {
        ApprovalFlow::ofType('outsource_renewal')->update(['can_reject' => true]);
        $operation = $this->holding('operation', 'Aida Kamaruddin');
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $renewal = $this->renewal($workers);
        if ($before) {
            $before($renewal, $operation, $finance);
        }
        $this->assertNull($renewal->fresh()->markProcessed($operation));
        $this->assertNull($renewal->fresh()->approvalRequest->reject($finance, 'The contractor withdrew it.'));

        return [$renewal->fresh(), $operation, $finance];
    }

    public function test_a_rejected_renewal_waits_with_nothing_more_to_record_until_it_is_closed_off_with_its_open_payments_cancelled(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $hired = $this->worker($contractor, 'Abdul Karim', 40);
        $changed = $this->worker($contractor, 'Rahim Uddin', 40);
        [$renewal, $operation, $finance] = $this->rejected([$hired, $changed], function (OutsourceRenewal $renewal, User $operation, User $finance): void {
            $renewal->recordFomema($operation, today(), 'registered', $renewal->workers->modelKeys());
            [$first, $second] = $renewal->fresh()->workers->modelKeys();
            $renewal->fresh()->requestPayment($operation, 'fomema', [$first => null]);
            $this->assertNull(PaymentRequest::sole()->approvalRequest->approve($finance));
            $renewal->fresh()->requestPayment($operation, 'fomema', [$second => null]);
        });
        $changed->fresh()->changeSubstatus('Permit Expired', 'Permit ended.', 'Aida Kamaruddin');
        [$approved, $waiting] = PaymentRequest::orderBy('id')->get()->all();
        $this->assertSame(['approved', 'in_approval'], [$approved->status, $waiting->status]);

        // Waiting to be closed off: nothing more is recorded on it, and its workers can't be in another renewal
        $this->assertSame(['approval_rejected', 'Rejected: to close off', false], [$renewal->status, $renewal->stageLabel(), $renewal->canClose()]);
        $this->assertSame(2, OutsourceRenewal::journeyCounts()['rejected']);
        $this->assertSame(0, OutsourceRenewal::followUp('fomema')->count());
        $this->assertNotContains($hired->id, OutsourceRenewal::eligibleWorkers()->pluck('workers.id')->all());
        $this->fomemaPage($renewal, 'suitable', $operation)->assertRedirect(route('outsource-renewals.show', $renewal));
        $this->paymentPage($renewal, 'fomema', $operation)->assertSet('renewalId', '');
        Livewire::actingAs($operation)->test(Index::class)->assertSee("Rejected, to close off: {$renewal->workorder_no}.");
        Livewire::actingAs($operation)->withQueryParams(['tab' => 'outsource'])->test(RenewalDashboard::class)->assertSee('Rejected, to close off');

        Livewire::actingAs($operation)->test(Show::class, ['renewal' => $renewal])->assertDontSee('Record FOMEMA')
            ->call('startCloseOff')->assertSet('undo', ['statuses', 'payments'])
            ->assertSee(['Abdul Karim is still Renewal In-Progress', "{$approved->reference_no} is approved, to pay. Check with Finance that it isn't paid already.", $waiting->reference_no])
            ->call('closeOffRejection')->assertHasNoErrors()->assertSee('Rejected in approval by Chong Mei Ling');

        $renewal->refresh();
        $this->assertSame(['rejected', true, 'Aida Kamaruddin'], [$renewal->status, $renewal->isDone(), $renewal->done_by]);
        $this->assertSame(['cancelled', 'cancelled'], [$approved->fresh()->status, $waiting->fresh()->status]);
        $this->assertSame(['Hired', 'Permit Expired'], [$hired->fresh()->substatus, $changed->fresh()->substatus]);
        $this->assertContains($hired->id, OutsourceRenewal::eligibleWorkers()->pluck('workers.id')->all());
        $this->assertSame(0, OutsourceRenewal::journeyCounts()['rejected']);
    }

    public function test_payment_requests_left_open_as_a_rejected_renewal_is_closed_off_can_still_be_paid_or_cancelled(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $worker = $this->worker($contractor, 'Abdul Karim', 40);
        $other = $this->worker($contractor, 'Rahim Uddin', 40);
        [$renewal, $operation, $finance] = $this->rejected([$worker, $other], function (OutsourceRenewal $renewal, User $operation): void {
            $renewal->recordFomema($operation, today(), 'registered', $renewal->workers->modelKeys());
            foreach ($renewal->fresh()->workers->modelKeys() as $id) {
                $renewal->fresh()->requestPayment($operation, 'fomema', [$id => null]);
            }
        });
        [$toPay, $toCancel] = PaymentRequest::orderBy('id')->get()->all();

        $this->assertNull($renewal->closeOffRejection($operation, []));
        $this->assertSame(['rejected', true], [$renewal->status, $renewal->isDone()]);
        $this->assertSame('Renewal In-Progress', $worker->fresh()->substatus);
        $this->assertSame('Closed off after its rejection in approval. Its workers stay Renewal In-Progress. Its payment requests not paid yet go on: they can still be approved, paid or cancelled.', $renewal->done_note);
        $this->assertSame([$renewal->id], OutsourceRenewal::followUp('unpaid')->pluck('id')->all());

        $this->approves($finance, $toPay);
        $this->requestPage($toPay, $finance)->call('startPaid')->set('paymentRef', 'FPX 123')->call('markPaid')->assertHasNoErrors();
        $this->requestPage($toCancel, $operation)->call('startCancel')->set('cancelReason', 'Not done after all.')->call('cancel')->assertHasNoErrors();
        $this->assertSame(['paid', 'cancelled'], [$toPay->fresh()->status, $toCancel->fresh()->status]);
    }

    public function test_a_rejected_renewal_is_undone_whole_or_not_at_all(): void
    {
        $worker = $this->worker($this->contractor('Mega Bina Sdn. Bhd.'), 'Abdul Karim', 40);
        [$renewal, $operation] = $this->rejected([$worker], function (OutsourceRenewal $renewal, User $operation): void {
            $renewal->recordFomema($operation, today(), 'registered', $renewal->workers->modelKeys());
            $renewal->fresh()->requestPayment($operation, 'fomema', [$renewal->workers->sole()->id => null]);
        });
        DoneMark::creating(fn () => throw new RuntimeException('The database went away.'));

        try {
            $renewal->closeOffRejection($operation, ['statuses', 'payments']);
            $this->fail('It should have stopped at the last step.');
        } catch (RuntimeException) {
            // Nothing was undone, so it still waits
        }

        $this->assertSame(['approval_rejected', null], [$renewal->fresh()->status, $renewal->fresh()->done_at]);
        $this->assertSame(['in_approval', 'Renewal In-Progress'], [PaymentRequest::sole()->status, $worker->fresh()->substatus]);
    }

    public function test_the_list_gear_menu_picks_columns_and_exports_the_filtered_list(): void
    {
        Queue::fake();
        Storage::fake();
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $this->renewal([$this->worker($contractor, 'Abdul Karim', 40)], attributes: ['arrival_batch_no' => 1]);
        $second = $this->renewal([$this->worker($contractor, 'Rahim Uddin', 40, ['entered_at' => '2026-03-01'])], 'submitted', ['arrival_batch_no' => 2, 'entered_on' => '2026-03-01']);
        $staff = $this->staff();
        $headings = fn () => preg_split('/\s*\n\s*/', trim(strip_tags(Str::after(Str::between(
            $this->actingAs($staff)->get(route('outsource-renewals.index'))->getContent(), '<thead', '</thead>'), '>'))));

        Livewire::actingAs($staff)->test(Index::class)
            ->call('startArrange')->set('picked', [...OutsourceRenewalList::DEFAULT_COLUMNS, 'person_in_charge', 'days_open'])->call('saveColumns');
        $this->assertSame(['Workorder no.', 'Arrival batch', 'Nationality', 'Workers', 'Renewed', 'Permits end', 'Stage', 'Opened', 'Person in charge', 'Days open', 'Export', 'Edit columns'], $headings());

        // Searched for the second batch: the bell says which
        Livewire::actingAs($staff)->test(Index::class)->set('search', 'Batch 2')->call('export');
        Queue::pushed(ExportList::class)->sole()->handle();

        $notice = $staff->notifications()->sole();
        $this->assertSame('1 renewal (search “Batch 2”). The file is kept for 7 days.', $notice->data['text']);
        $csv = $this->get($notice->data['url'])->assertOk()->streamedContent();
        $this->assertSame([
            ['Workorder no.', 'Arrival batch', 'Nationality', 'Workers', 'Renewed', 'Permits end', 'Stage', 'Opened', 'Person in charge', 'Days open'],
            [$second->workorder_no, 'Batch 2 · 2026-03-01', 'Bangladesh', '1', '', today()->addDays(40)->toDateString(), 'Submitted to FWCMS/JIM', today()->subDays(30)->toDateString(), '', '30'],
        ], array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\n", trim(Str::after($csv, "\xEF\xBB\xBF")))));
    }

    public function test_the_lists_find_renewals_by_batch_or_worker_and_show_the_renewals_and_the_payment_requests_waiting_for_you(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $mine = $this->renewal([$worker = $this->worker($contractor, 'Abdul Karim', 40)], 'fomema', ['arrival_batch_no' => 1]);
        $this->line($mine, $worker)->update(['fomema_status' => 'registered', 'fomema_registered_at' => today()]);
        $other = $this->renewal([$this->worker($contractor, 'Rahim Uddin', 40, ['entered_at' => '2026-03-01'])], 'submitted', ['arrival_batch_no' => 2]);
        $other->paymentRequests()->create(['reference_no' => 'PR-2612-00001', 'purpose' => 'lanjutan', 'amount_per_worker' => 2055, 'workers_count' => 1,
            'total_amount' => 2055, 'status' => 'approved', 'requested_by' => 'Nurul Nadia']);

        // To process, FOMEMA started; what to pay is on the Payment Requests list
        $finance = $this->holding('finance', 'Chong Mei Ling');
        $operation = $this->onStatusList($this->holding('operation', 'Aida Kamaruddin'), 'payment.mark_paid');
        Livewire::actingAs($operation)->test(Index::class)
            ->assertSee('1 renewal waiting for you')->assertSee("To be processed: {$mine->workorder_no}.")
            ->call('showWaiting')->assertSee($mine->workorder_no)->assertDontSee($other->workorder_no);

        // To pay; and what waits for a decision, in Notifications
        $this->paymentPage($mine, 'fomema')->call('submit')->assertHasNoErrors();
        $this->assertNull($mine->markProcessed($operation));
        $asked = PaymentRequest::latest('id')->first();
        Livewire::actingAs($finance)->test(PaymentRequestIndex::class)
            ->assertSee('1 request to pay')->assertSee('PR-2612-00001. Pay it, then mark it as paid.')
            ->assertSee('1 request waiting for your decision')->assertSee($asked->reference_no)
            ->call('showOnly', 'approved')->assertSee('PR-2612-00001')->assertSet('status', 'approved');
        Livewire::actingAs($finance)->test(Index::class)->assertSee('1 request waiting for your decision')->assertSee("{$mine->workorder_no}. You decide it");

        Livewire::actingAs($this->staff())->test(Index::class)
            ->assertDontSee('waiting for you')
            ->set('search', 'Batch 2')->assertSee($other->workorder_no)->assertDontSee($mine->workorder_no)
            ->set('search', 'Abdul Karim')->assertSee($mine->workorder_no)->assertDontSee($other->workorder_no)
            ->set('search', '')->set('stage', 'submitted')->assertSee($other->workorder_no)->assertDontSee($mine->workorder_no);
    }

    public function test_the_renewal_dashboards_outsource_tab_shows_arrival_batches_due_outside_a_renewal(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $this->worker($contractor, 'Abdul Karim', 40);
        $this->worker($contractor, 'Rahim Uddin', -3);
        $this->renewal([$this->worker($contractor, 'Jamal Hossain', 40, ['entered_at' => '2026-01-20'])]);
        $this->worker($contractor, 'Nur Islam', 300, ['entered_at' => '2026-03-01']);
        $this->renewal([$this->worker($contractor, 'Sohel Rana', 40)], 'in_approval');
        $atEpass = $this->renewal([$this->worker($contractor, 'Karim Mia', 40), $this->worker($contractor, 'Ram Bahadur', 40)], 'epass_received');
        $atEpass->workers()->update(['outcome' => 'renewed', 'epass_received_at' => today()]);
        $atEpass->workers()->where('name', 'Ram Bahadur')->update(['epass_received_at' => today()->startOfMonth()->subDay()]);
        foreach ([['approved', 49932], ['in_approval', 2055], ['draft', 2055], ['paid', 2055], ['cancelled', 2055]] as $i => [$status, $total]) {
            $atEpass->paymentRequests()->create(['reference_no' => sprintf('PR-2612-%05d', $i + 1), 'purpose' => 'lanjutan', 'amount_per_worker' => 2055,
                'workers_count' => 1, 'total_amount' => $total, 'status' => $status, 'requested_by' => 'Nurul Nadia']);
        }

        $batches = OutsourceRenewal::dueBatches();
        $this->assertSame([[1, 2]], $batches->map(fn (array $batch) => [$batch['no'], $batch['due']])->all());

        // On the dashboard's Outsource renewal tab, whose header opens the outsource list and a new outsource renewal
        Livewire::actingAs($this->staff())->withQueryParams(['tab' => 'outsource'])->test(RenewalDashboard::class)
            ->assertSet('tab', 'outsource')
            // Payment requests not paid yet: in approval, returned or approved (to pay); permits renewed: this month's ePass results
            ->assertSee('RM 54,042 · 1 approved')->assertSee('Not in a renewal · 1 expired')
            ->assertSee('Batch 1')->assertSee('2 workers due')->assertDontSee('Batch 2')->assertDontSee('Batch 3')
            ->assertSeeHtml(route('outsource-renewals.create', ['batch' => 1]))
            ->assertSeeHtml('href="'.route('outsource-renewals.create').'"')->assertDontSeeHtml('href="'.route('renewals.create').'"');
        $this->assertSame(['due' => 2, 'expired' => 1, 'in_approval' => 1, 'payments' => 3, 'to_pay' => 1, 'payment_total' => 54042.0, 'renewed' => 1],
            Livewire::actingAs($this->staff())->test(RenewalDashboard::class)->instance()->outsourceStats);
        // A tab the dashboard doesn't have shows the PLKS renewal
        Livewire::actingAs($this->staff())->withQueryParams(['tab' => 'green-card'])->test(RenewalDashboard::class)
            ->assertSet('tab', 'plks')->assertSeeHtml('href="'.route('renewals.create').'"');
    }

    public function test_the_outsource_tab_lists_workorders_whose_fomema_lanjutan_or_green_card_payment_is_not_asked_for(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $workers = array_map(fn (string $name) => $this->worker($contractor, $name, 40), ['Abdul Karim', 'Rahim Uddin', 'Nur Islam', 'Sohel Rana', 'Babul Akter', 'Jamal Hossain']);
        $checkup = $this->renewal([$workers[0], $workers[1]]);
        $this->line($checkup, $workers[0])->update(['fomema_status' => 'registered', 'fomema_registered_at' => '2026-12-01']);
        $unfit = $this->renewal([$workers[2]], 'approved', [], ['fomema_registered_at' => '2026-11-01', 'fomema_status' => 'unfit']);
        $lanjutan = $this->renewal([$workers[3]], 'submitted', [], ['fwcms_submitted_at' => '2026-12-05']);
        $card = $this->renewal([$workers[4]], 'epass_received', [], ['outcome' => 'renewed', 'epass_received_at' => '2026-12-06']);
        $this->renewal([$workers[5]], 'approval_rejected')->workers()->update(['fomema_registered_at' => '2026-12-01', 'fomema_status' => 'registered']);
        $rows = fn (string $list) => array_map(fn (array $row) => [$row['workorder_no'], $row['note'], $row['workers'], $row['since']->toDateString()], PaymentsToRequest::of('outsource')[$list]['rows']);

        $this->assertSame([[$unfit->workorder_no, null, 1, '2026-11-01'], [$checkup->workorder_no, null, 1, '2026-12-01']], $rows('fomema'));
        $this->assertSame([[$lanjutan->workorder_no, null, 1, '2026-12-05']], $rows('lanjutan'));
        $this->assertSame([[$card->workorder_no, null, 1, '2026-12-06']], $rows('green_card'));

        // An appeal is asked for on its own, once it is recorded
        $unfit->requestPayment($this->staff(), 'fomema', [$unfit->workers->sole()->id => null]);
        $this->assertSame([$checkup->workorder_no], array_column($rows('fomema'), 0));
        $unfit->workers()->update(['fomema_status' => 'appealed', 'fomema_appealed_at' => '2026-12-08']);
        $this->assertSame([[$checkup->workorder_no, null, 1, '2026-12-01'], [$unfit->workorder_no, 'Appeal', 1, '2026-12-08']], $rows('fomema'));

        Livewire::actingAs($this->staff())->withQueryParams(['tab' => 'outsource'])->test(RenewalDashboard::class)
            ->assertSeeHtml(e($unfit->paymentPage('fomema_appeal')))->assertSeeHtml(e($lanjutan->paymentPage('lanjutan')))->assertSeeHtml(e($card->paymentPage('green_card')));
    }

    public function test_the_outsource_tab_follows_every_worker_from_due_to_a_new_contract_and_lists_those_closest_to_their_permit_end(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10'));
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $at = fn (string $status, string $name, array $workerAttributes = []) => $this->renewal([$this->worker($contractor, $name, 40)], $status, [], $workerAttributes);
        $this->worker($contractor, 'Abdul Karim', 10);
        $this->worker($contractor, 'Rahim Uddin', -3);
        $this->worker($contractor, 'Jamal Hossain', 200);
        $at('draft', 'Sohel Rana');
        $at('in_approval', 'Karim Mia');
        $approved = $this->renewal([$waiting = $this->worker($contractor, 'Nur Islam', 40), $held = $this->worker($contractor, 'Ram Bahadur', 40), $this->worker($contractor, 'Babul Akter', 40)], 'approved');
        $this->line($approved, $waiting)->update(['fomema_status' => 'registered']);
        $this->line($approved, $held)->update(['hold_reason' => 'special_pass', 'held_at' => today()]);
        $at('submitted', 'Shahin Alam');
        $at('paid', 'Milon Hossain');
        $at('epass_received', 'Rafiq Islam', ['outcome' => 'renewed']);
        $at('gc_processed', 'Selim Reza', ['outcome' => 'renewed']);
        // Past the green card when SKIM began to keep it
        $at('epass_received', 'Tarek Aziz', ['outcome' => 'renewed', 'without_gc' => true]);
        $at('tp_received', 'Kamal Uddin', ['outcome' => 'renewed']);
        // Renewed and done: the new permit is on their record
        $done = function (Worker $worker): Worker {
            $this->renewal([$worker], 'completed', [], ['outcome' => 'renewed', 'epass_received_at' => today()->subDays(5)]);
            $worker->update(['permit_expires_at' => $worker->permit_expires_at->copy()->addYearNoOverflow()]);

            return $worker;
        };
        $done($this->worker($contractor, 'Hasan Ali', 40));
        $withContract = $done($this->worker($contractor, 'Monir Hossain', 40));
        WorkerContract::create(['contractor_id' => $contractor->id, 'worker_id' => $withContract->id,
            'period_months' => 12, 'starts_at' => today(), 'ends_at' => today()->addYear()->subDay()]);
        $done($this->worker(Contractor::clab(), 'Faruk Ahmed', 40));

        // A contract made since the ePass, or a worker back with CLAB, needs no new one
        $this->assertSame([
            'due' => 2, 'draft' => 1, 'fomema_started' => 0, 'in_approval' => 1, 'rejected' => 0, 'fomema' => 1, 'held' => 1, 'fwcms' => 1,
            'lanjutan' => 1, 'epass' => 1, 'green_card' => 1, 'tp' => 2, 'eclab' => 1, 'contract' => 1,
        ], OutsourceRenewal::journeyCounts());

        $page = Livewire::actingAs($this->staff())->withQueryParams(['tab' => 'outsource'])->test(RenewalDashboard::class)
            ->assertSee('Renewed, new contract to make')
            // Not renewed yet, ending within 60 days or ended: the soonest first
            ->assertSee('the 8 soonest of 9')
            ->assertSeeInOrder(['Closest to their permit end', 'Rahim Uddin', 'Due, not in a renewal yet', 'Abdul Karim']);

        // Each month's permits, by where their workers are; the one ending in June 2027 is past the chart
        $this->assertSame([
            ['Ended', 1, 0, 0], ['Dec', 1, 0, 0], ['Jan', 0, 7, 7], ['Feb', 0, 0, 0], ['Mar', 0, 0, 0], ['Apr', 0, 0, 0], ['May', 0, 0, 0],
        ], array_map(fn (array $month) => [$month['label'], $month['waiting'], $month['renewing'], $month['renewed']], $page->instance()->permitMonths));
    }

    /**
     * A renewal done with these workers renewed: the ePass came 5 days ago and the new permit is on their record.
     *
     * @param  list<Worker>  $workers
     */
    private function renewed(array $workers): OutsourceRenewal
    {
        $renewal = $this->renewal($workers, 'completed', ['completed_at' => today()->subDays(2)], [
            'outcome' => 'renewed', 'epass_received_at' => today()->subDays(5), 'completed_at' => today()->subDays(2), 'completed_via' => 'eclab',
        ]);
        foreach ($renewal->workers as $line) {
            $line->labourWorker->update(['permit_expires_at' => $line->new_permit_expires_at]);
        }

        return $renewal;
    }

    public function test_renewed_workers_get_a_new_contract_one_for_each_contractor_and_the_one_they_were_on_ends_that_day(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20'));
        $megaBina = $this->contractor('Mega Bina Sdn. Bhd.');
        $teguhJaya = $this->contractor('Teguh Jaya Sdn. Bhd.');
        $karim = $this->worker($megaBina, 'Abdul Karim', 20, ['contract_expires_at' => '2027-01-04']);
        $rahim = $this->worker($megaBina, 'Rahim Uddin', 20);
        $jamal = $this->worker($teguhJaya, 'Jamal Hossain', 20);
        $atClab = $this->worker(Contractor::clab(), 'Nur Islam', 20);
        $old = WorkerContract::create(['contractor_id' => $megaBina->id, 'worker_id' => $karim->id,
            'period_months' => 12, 'starts_at' => '2026-01-05', 'ends_at' => '2027-01-04', 'created_at' => '2026-01-05']);
        $renewal = $this->renewed([$karim, $rahim, $jamal, $atClab]);
        $staff = $this->staff();

        // On top of the callouts: before where the renewal stands
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal])
            ->assertSeeInOrder(['New contracts to make for Abdul Karim, Jamal Hossain and Rahim Uddin', 'Completed on'])
            ->assertSee(route('labour.contracts', ['tab' => 'renewed', 'search' => $renewal->workorder_no]));
        // Told, with no button, where they may not change Labour: contracts are made there
        Livewire::actingAs(User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['labour']]))->test(Show::class, ['renewal' => $renewal])
            ->assertSee('New contracts to make')->assertDontSee('Make contracts');

        // The link lists its renewed workers with a contractor, not another renewal's; one back with CLAB needs no contract
        $this->renewed([$this->worker($megaBina, 'Sohel Rana', 20)]);
        $page = Livewire::actingAs($staff)->withQueryParams(['tab' => 'renewed', 'search' => $renewal->workorder_no])->test(OutsourceContracts::class)
            ->assertSee('Abdul Karim')->assertDontSee(['Nur Islam', 'Sohel Rana'])
            // The contract Abdul Karim is on: when it ends
            ->assertSee('04 Jan 2027');
        $lines = array_map(fn (Worker $w) => "renewed-{$this->line($renewal, $w)->id}", [$karim, $rahim, $jamal]);
        $page->call('pickAll')->call('startMaking');
        $this->assertEqualsCanonicalizing($lines, $page->get('picked'));

        // Not before the ePass came
        $page->set('startsOn', today()->subDays(6)->toDateString())->call('make')->assertHasErrors('startsOn');
        $this->assertSame(0, WorkerContract::whereNotNull('outsource_renewal_id')->count());

        $page->set('startsOn', today()->toDateString())->set('months', '12')->call('make')->assertHasNoErrors();

        // One contract for each contractor, a year from today
        $made = WorkerContract::whereNotNull('outsource_renewal_id')->get()->keyBy('worker_id');
        $this->assertEqualsCanonicalizing([['Mega Bina Sdn. Bhd.', 2], ['Teguh Jaya Sdn. Bhd.', 1]],
            array_map(fn (array $contract) => [$contract['contractor'], $contract['workers']], $page->get('made')));
        $this->assertSame([$teguhJaya->id, '2026-12-20', '2027-12-19', $renewal->id], [$made[$jamal->id]->contractor_id,
            $made[$jamal->id]->starts_at->toDateString(), $made[$jamal->id]->ends_at->toDateString(), $made[$jamal->id]->outsource_renewal_id]);
        $this->assertSame('2027-12-19', $karim->fresh()->contract_expires_at->toDateString());
        // The contract Abdul Karim was on ends early today
        $this->assertSame(['2026-12-20', 'Renewed: new contract from 20 Dec 2026.'], [$old->fresh()->ended_at->toDateString(), $old->fresh()->end_reason]);
        $this->assertSame(1, OutsourceRenewal::journeyCounts()['contract']);
        $this->assertSame(2, $renewal->logs()->where('remarks', 'like', 'New contract %')->count());

        // Made already: a stale page can't make it twice
        $page->set('picked', [$lines[0]])->call('make')->assertHasErrors('picked');
        $this->assertSame(3, WorkerContract::whereNotNull('outsource_renewal_id')->count());

        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $renewal->fresh()])
            ->assertDontSee('New contracts to make')
            ->assertSee(route('outsource-renewals.contract', $made[$jamal->id]));

        // Printed by any of its workers' contracts; not for a contract a renewal didn't make
        $this->actingAs($staff)->get(route('outsource-renewals.contract', $old))->assertNotFound();
        $this->actingAs($staff)->get(route('outsource-renewals.contract', $made[$rahim->id]))->assertOk()->assertDontSee('Contract no.')
            ->assertSee('Mega Bina Sdn. Bhd.')->assertSee('Abdul Karim')->assertSee('Rahim Uddin')->assertDontSee('Jamal Hossain')
            ->assertSee('20 December 2026')->assertSee('19 December 2027');
        $this->assertSame([[$made[$rahim->id]->outsource_renewal_id, 'Contract with Mega Bina Sdn. Bhd. (to print)']], ActivityLog::where('action', 'viewed')->get()->map(fn (ActivityLog $entry) => [$entry->subject_id, $entry->description])->all());
    }

    public function test_a_new_contract_running_past_a_workers_13_year_limit_is_refused_until_it_is_shortened(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20'));
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        // In Malaysia since 21 June 2014: may work until 20 June 2027
        $worker = $this->worker($contractor, 'Abdul Karim', 20, ['entered_at' => '2014-06-21']);
        $renewal = $this->renewed([$worker]);

        $page = Livewire::actingAs($this->staff())->withQueryParams(['tab' => 'renewed'])->test(OutsourceContracts::class)
            ->assertSee('13-year limit 20 Jun 2027')
            ->call('pickAll')->call('startMaking')->call('make')->assertHasErrors('months');
        $this->assertSame(0, WorkerContract::count());

        $page->set('months', '6')->call('make')->assertHasNoErrors();
        $this->assertSame([6, '2027-06-19'], [WorkerContract::sole()->period_months, WorkerContract::sole()->ends_at->toDateString()]);
        $this->assertSame($renewal->id, WorkerContract::sole()->outsource_renewal_id);
    }

    public function test_the_workers_tab_is_searched_sorted_and_exported_even_view_only_and_opens_in_a_page_of_its_own(): void
    {
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $alam = $this->contractor('Alam Jaya Sdn. Bhd.');
        $renewal = $this->renewal([
            $this->worker($mega, 'Bravo Rahman', 40, ['passport_no' => 'A1000000']),
            $this->worker($alam, 'Charlie Islam', 50, ['passport_no' => 'C3000000']),
            $this->worker($mega, 'Alpha Hossain', 60, ['passport_no' => 'B2000000']),
        ]);
        $viewOnly = User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['renewal']]);
        $page = Livewire::actingAs($viewOnly)->test(Show::class, ['renewal' => $renewal])
            ->assertSee('Export')
            ->assertSee(route('outsource-renewals.workers', $renewal));
        $shown = fn () => $page->instance()->shownWorkers()->pluck('name')->all();

        $this->assertSame(['Alpha Hossain', 'Bravo Rahman', 'Charlie Islam'], $shown());
        $page->call('sortWorkers', 'passport_no');
        $this->assertSame(['Bravo Rahman', 'Alpha Hossain', 'Charlie Islam'], $shown());
        $page->call('sortWorkers', 'passport_no');
        $this->assertSame(['Charlie Islam', 'Alpha Hossain', 'Bravo Rahman'], $shown());
        // Alam Jaya first, then Mega Bina's workers by name.
        $page->call('sortWorkers', 'contractor');
        $this->assertSame(['Charlie Islam', 'Alpha Hossain', 'Bravo Rahman'], $shown());

        $page->set('workerSearch', 'mega bina');
        $this->assertSame(['Alpha Hossain', 'Bravo Rahman'], $shown());
        $page->set('workerSearch', 'C3000');
        $this->assertSame(['Charlie Islam'], $shown());
        $page->set('workerSearch', 'nobody')->assertSee('No workers match');

        $page->set('workerSearch', 'mega')->call('sortWorkers', 'name')->call('sortWorkers', 'name')
            ->call('exportWorkers')
            ->assertFileDownloaded('outsource-renewal-'.str_replace('/', '-', $renewal->workorder_no).'-workers-'.today()->format('Y-m-d').'.csv');
        ob_start();
        $page->instance()->exportWorkers()->sendContent();
        $lines = array_values(array_filter(explode("\n", ob_get_clean())));
        $this->assertStringStartsWith("\xEF\xBB\xBFNo.,Worker,\"Passport no.\",\"New passport no.\",\"Date of birth\",Contractor,Progress", $lines[0]);
        $this->assertCount(3, $lines);
        $this->assertStringStartsWith('1,"Bravo Rahman",A1000000', $lines[1]);
        $this->assertStringStartsWith('2,"Alpha Hossain",B2000000', $lines[2]);

        // The page of its own lists them all, with nothing to change there: no row actions even for staff on a draft.
        $this->actingAs($this->staff())->get(route('outsource-renewals.workers', $renewal))->assertOk()
            ->assertSee(['Alpha Hossain', 'Bravo Rahman', 'Charlie Islam', 'Export'])
            ->assertDontSee('Open in new tab')
            ->assertDontSee('Actions for Alpha Hossain');
    }

    public function test_each_workers_row_actions_are_in_one_menu_holding_only_what_can_be_done_to_them(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $staff = $this->staff();
        $draft = $this->renewal([$this->worker($contractor, 'Abdul Karim', 40)]);
        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $draft])
            ->assertSee(['Actions for Abdul Karim', 'Change details', 'Take out of the renewal'])
            ->assertDontSee('Leave out: not submitted to FWCMS/JIM');

        $approved = $this->renewal([
            $this->worker($contractor, 'Rahim Uddin', 40),
            $held = $this->worker($contractor, 'Jamal Hossain', 40),
            $unfit = $this->worker($contractor, 'Kamal Mia', 40),
            $submitted = $this->worker($contractor, 'Sohel Rana', 40),
        ], 'approved');
        $this->line($approved, $held)->update(['hold_reason' => array_key_first(OutsourceRenewal::HOLD_REASONS), 'held_at' => today()]);
        $this->line($approved, $unfit)->update(['fomema_status' => 'unfit', 'fomema_unfit_reason' => 'Tuberculosis']);
        $this->line($approved, $submitted)->update(['stage' => 'submitted', 'fwcms_submitted_at' => today()]);

        Livewire::actingAs($staff)->test(Show::class, ['renewal' => $approved->fresh()])
            ->assertSee(['Actions for Rahim Uddin', 'Actions for Jamal Hossain', 'Lift the hold', 'Actions for Kamal Mia', 'Unfit: send home (COM)', 'Leave out: not submitted to FWCMS/JIM'])
            ->assertDontSee(['Actions for Sohel Rana', 'Change details', 'Take out of the renewal']);
    }

    public function test_management_cannot_open_the_outsource_renewal_pages_and_staff_with_view_only_cannot_change_one(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->renewal([$this->worker($contractor, 'Abdul Karim', 40)]);
        $management = User::factory()->create(['role' => User::ROLE_MANAGEMENT]);

        $changes = [route('outsource-renewals.create'), route('outsource-renewals.fomema', $renewal), route('payment-requests.create')];

        foreach ([route('outsource-renewals.index'), route('outsource-renewals.show', $renewal), route('outsource-renewals.workers', $renewal), ...$changes] as $url) {
            $this->actingAs($management)->get($url)->assertForbidden();
        }
        $this->actingAs($this->staff())->get(route('outsource-renewals.show', $renewal))->assertOk()->assertSee($renewal->workorder_no);
        $this->actingAs($this->staff())->get(route('outsource-renewals.fomema', $renewal))->assertOk()->assertSee('Record FOMEMA');
        $this->actingAs($this->staff())->get($renewal->paymentPage('fomema'))->assertOk()->assertSee('New Payment Request')->assertSee($renewal->workorder_no);

        $viewOnly = User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['renewal']]);
        $this->actingAs($viewOnly)->get(route('outsource-renewals.show', $renewal))->assertOk();
        $this->actingAs($viewOnly)->get(route('outsource-renewals.workers', $renewal))->assertOk()->assertSee('Abdul Karim');
        foreach ($changes as $url) {
            $this->actingAs($viewOnly)->get($url)->assertForbidden();
        }
        Livewire::actingAs($viewOnly)->test(Show::class, ['renewal' => $renewal])->call('markProcessed')->assertForbidden();
        $this->assertSame('draft', $renewal->fresh()->status);
    }
}
