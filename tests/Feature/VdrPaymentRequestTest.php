<?php

namespace Tests\Feature;

use App\Livewire\Notifications\Index as Notifications;
use App\Livewire\PaymentRequests\Create;
use App\Livewire\PaymentRequests\Index;
use App\Livewire\PaymentRequests\Show;
use App\Livewire\Vdr\Batches\RecordStage;
use App\Livewire\Vdr\Batches\Show as BatchShow;
use App\Livewire\Vdr\Dashboard;
use App\Models\ApprovalFlow;
use App\Models\Contractor;
use App\Models\PaymentRequest;
use App\Models\Recruiter;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use App\Models\VdrWorkorder;
use App\Support\MenuAlerts;
use App\Support\PaymentsToRequest;
use App\Support\StatusLists;
use App\Support\WorkToDo;
use Database\Seeders\VdrPaymentRequestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** VDR > Payment Requests: FOMEMA, the first PLKS and the green card of new workers. Renewal's are in PaymentRequestTest. */
class VdrPaymentRequestTest extends TestCase
{
    use RefreshDatabase;

    /** What a worker has by the time they are at each stage. */
    private const DATES = [
        'arrived' => ['cv_receipt_no' => '26CV001', 'cv_printed_at' => '2026-10-10', 'entry_date' => '2026-10-30'],
        'handed_over' => ['handed_over_at' => '2026-11-01'],
        'jim_submitted' => ['jim_submitted_at' => '2026-11-03'],
        'jim_received' => ['plks_paid_at' => '2026-11-05', 'plks_printed_at' => '2026-11-10'],
    ];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-30 10:00');
    }

    private function staff(string $name = 'Nurul Nadia'): User
    {
        return User::factory()->create(['name' => $name, 'role' => User::ROLE_STAFF]);
    }

    /** Whoever approves every step of a payment request and marks VDR's as paid. */
    private function finance(): User
    {
        $finance = $this->onStatusList($this->staff('Chong Mei Ling'), 'vdr_payment.mark_paid');
        foreach (array_keys(PaymentRequest::PURPOSES) as $purpose) {
            ApprovalFlow::ofType("payment_{$purpose}")->steps()->update(['approver_id' => $finance->id]);
        }

        return $finance;
    }

    private function workorder(string $contractor, string $workerType = 'normal'): VdrWorkorder
    {
        $n = ++$this->n;
        $contractor = Contractor::firstWhere('name', $contractor) ?? Contractor::create([
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => $contractor, 'ssm_no' => "S{$n}", 'cidb_grade' => 'G4',
            'cidb_expires_at' => today()->addYear(), 'state' => 'Selangor', 'hq_city' => 'Shah Alam', 'pic_name' => 'Encik Izzat', 'phone' => '+60123456789',
            'email' => 'office@example.com', 'workers' => 0, 'status' => 'active', 'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01',
        ]);
        $workorder = VdrWorkorder::create(['contractor_id' => $contractor->id, 'worker_type' => $workerType, 'workorder_no' => VdrWorkorder::nextWorkorderNo(today()), 'submitted_at' => today()->subMonths(3)]);
        $workorder->quota()->create(['approval_no' => "KDN.{$n}", 'approved_count' => 20, 'approved_at' => today()->subMonths(3), 'expires_at' => today()->addMonths(6)]);

        return $workorder;
    }

    /**
     * A batch whose workers, by name and nationality, are all at $stage (VdrBatchWorker::STAGES).
     *
     * @param  array<string, string>  $workers
     */
    private function batch(string $stage, array $workers, string $contractor = 'Mega Bina Sdn. Bhd.', string $workerType = 'normal'): VdrBatch
    {
        $workorder = $this->workorder($contractor, $workerType);
        $batch = $workorder->batches()->create([
            'batch_no' => VdrBatch::nextBatchNo(), 'status' => $stage, 'country' => reset($workers), 'branch' => 'KL', 'submitted_at' => '2026-09-01',
            'attending_officer' => 'Nurul Nadia', 'sender_name' => 'Encik Izzat', 'sender_phone' => '+60123456789', 'fwcms_submitted_at' => '2026-10-01', 'visa_approved_at' => '2026-10-10',
        ]);
        $upTo = array_slice(self::DATES, 0, array_search($stage, array_keys(self::DATES), true) + 1);
        foreach ($workers as $name => $nationality) {
            $labour = $workorder->contractor->workerRecords()->create(['name' => $name, 'passport_no' => 'P'.++$this->n, 'nationality' => $nationality, 'type' => $workerType, 'status' => 'active', 'substatus' => 'Hired']);
            $batch->workers()->create(['biodata_type' => 'clab', 'recruiter_id' => Recruiter::named('PT Cahaya', 'Indonesia')->id, 'name' => $name, 'passport_no' => $labour->passport_no, 'nationality' => $nationality, 'worker_id' => $labour->id, ...array_merge(...array_values($upTo))]);
        }

        return $batch->fresh();
    }

    private function worker(string $name): VdrBatchWorker
    {
        return VdrBatchWorker::firstWhere('name', $name);
    }

    /** @param  array<string, mixed>  $query  for, batch */
    private function newRequest(User $user, array $query): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Create::class, ['module' => 'vdr']);
    }

    private function ask(User $user, string $purpose, string ...$names): PaymentRequest
    {
        $ids = VdrBatchWorker::whereIn('name', $names)->pluck('id')->all();

        return PaymentRequest::askForVdr($user, $purpose, $ids, $purpose === 'lanjutan' ? array_fill_keys($ids, 205) : [])->sole();
    }

    private function requestPage(User $user, PaymentRequest $request): Testable
    {
        return Livewire::actingAs($user)->test(Show::class, ['paymentRequest' => $request->fresh(), 'module' => 'vdr']);
    }

    private function batchPage(User $user, VdrBatch $batch): Testable
    {
        return Livewire::actingAs($user)->test(BatchShow::class, ['batch' => $batch->fresh()]);
    }

    /** Approved at every step, in $user's notifications. */
    private function approve(PaymentRequest $request, User $user): void
    {
        while ($request->fresh()->isInApproval()) {
            Livewire::actingAs($user)->test(Notifications::class)->call('showRequest', $request->fresh()->approvalRequest->id)->call('approve')->assertHasNoErrors();
        }
    }

    private function approveAndPay(PaymentRequest $request, User $user): void
    {
        $this->approve($request, $user);
        $this->requestPage($user, $request)->call('startPaid')->call('markPaid')->assertHasNoErrors();
    }

    // ----- FOMEMA -----

    public function test_fomema_is_asked_for_new_workers_from_their_arrival_until_their_plks_and_holds_nothing_back(): void
    {
        $arrived = $this->batch('arrived', ['Agus Salim' => 'Indonesia', 'Budi Santoso' => 'Indonesia']);
        $atJim = $this->batch('jim_submitted', ['Aung Min' => 'Myanmar'], 'Seri Padu Bhd.', 'outsource');
        $this->batch('jim_received', ['Kyaw Zin' => 'Myanmar']);
        $staff = $this->staff();
        $finance = $this->finance();

        // From the batch, its own are ticked; the others who can be asked for are there too, whatever their workorder
        $page = $this->newRequest($staff, ['for' => 'fomema', 'batch' => $arrived->id])
            ->assertSee('Agus Salim')->assertSee('Aung Min')->assertDontSee('Kyaw Zin')
            ->assertSee($arrived->batch_no)->assertSee('No official receipt yet');
        $this->assertSame([(string) $this->worker('Agus Salim')->id, (string) $this->worker('Budi Santoso')->id], $page->instance()->picked());
        $page->set("ticks.r{$atJim->id}", [(string) $this->worker('Aung Min')->id])->call('submit')->assertHasNoErrors();

        $request = PaymentRequest::sole();
        $page->assertRedirect(route('vdr.payment-requests.show', $request));
        $this->assertSame(['vdr', 'fomema', 3, '3.00', '673.68', null], [$request->kind, $request->purpose, $request->workers_count, $request->fee, $request->total_amount, $request->contractor_id]);
        $this->assertSame("FOMEMA checkup, RM 673.68 for 3 workers of 2 contractors (VDR batches {$arrived->batch_no} and {$atJim->batch_no}).", $request->summaryLine());

        // The next step goes on meanwhile, and once it is paid nobody moves
        $this->batchPage($staff, $arrived)->call('startProgress', 'handover')->assertStatus(200);
        $this->approveAndPay($request, $finance);
        $this->assertSame(['arrived', 'jim_submitted'], [$this->worker('Agus Salim')->stage(), $this->worker('Aung Min')->stage()]);
        $this->newRequest($staff, ['for' => 'fomema'])->assertDontSee('Agus Salim');

        // An appeal is a payment of its own, at each worker's own amount, for those chosen
        $page = $this->newRequest($staff, ['for' => 'fomema_appeal', 'batch' => $arrived->id])->assertSee('Agus Salim');
        $this->assertSame([], $page->instance()->picked());
        $agus = $this->worker('Agus Salim')->id;
        $page->set("ticks.r{$arrived->id}", [(string) $agus])->call('submit')->assertHasErrors("workerAmounts.{$agus}")
            ->set("workerAmounts.{$agus}", '150')->call('submit')->assertHasNoErrors();
        $this->assertSame('150.00', PaymentRequest::latest('id')->first()->total_amount);
    }

    // ----- The first PLKS -----

    public function test_the_first_plks_is_asked_for_once_submitted_to_jim_at_what_immigration_charge_each_nationality(): void
    {
        $mega = $this->batch('jim_submitted', ['Abdul Karim' => 'Bangladesh', 'Agus Salim' => 'Indonesia']);
        $seri = $this->batch('jim_submitted', ['Budi Santoso' => 'Indonesia'], 'Seri Padu Bhd.');
        $this->batch('handed_over', ['Aung Min' => 'Myanmar']);
        [$karim, $agus, $budi] = array_map(fn (string $name) => $this->worker($name)->id, ['Abdul Karim', 'Agus Salim', 'Budi Santoso']);

        $page = $this->newRequest($this->staff(), ['for' => 'lanjutan'])->assertSee('PLKS')->assertDontSee('Lanjutan')->assertDontSee('Aung Min');
        $amounts = array_map(floatval(...), $page->get('workerAmounts'));
        $this->assertEqualsCanonicalizing([$karim, $agus, $budi], array_keys($amounts));
        $this->assertSame([2055.0, $amounts[$budi]], [$amounts[$karim], $amounts[$agus]]);
        $this->assertLessThan(500, $amounts[$agus]);

        $page->set('ticks', ["r{$mega->id}" => [(string) $karim, (string) $agus], "r{$seri->id}" => [(string) $budi]])->set("workerAmounts.{$agus}", '')
            ->call('submit')->assertHasErrors("workerAmounts.{$agus}")
            ->set("workerAmounts.{$agus}", '300')->call('submit')->assertHasNoErrors();

        $request = PaymentRequest::sole();
        $this->assertSame([3, number_format(2355 + $amounts[$budi], 2, '.', '')], [$request->workers_count, $request->total_amount]);
        $this->assertStringStartsWith('PLKS, RM ', $request->summaryLine());
        $this->assertStringEndsWith('for 3 workers of 2 batches, 2 of them here.', $mega->logs()->where('remarks', 'like', '%PLKS, %')->sole()->remarks);
        $this->requestPage($this->staff(), $request)->assertSee('Mega Bina Sdn. Bhd.')->assertSee('Seri Padu Bhd.')->assertSee($mega->batch_no)->assertDontSee('Lanjutan');
    }

    public function test_a_plks_is_recorded_only_once_it_is_paid_and_not_before(): void
    {
        $batch = $this->batch('jim_submitted', ['Agus Salim' => 'Indonesia', 'Budi Santoso' => 'Indonesia']);
        $staff = $this->staff();
        $finance = $this->finance();
        $record = fn () => Livewire::actingAs($staff)->test(RecordStage::class, ['batch' => $batch->fresh(), 'stage' => 'plks']);

        $this->batchPage($staff, $batch)->assertSee('Next: Request PLKS payment')->assertSee('To request PLKS payment')->assertDontSee('Next: Record PLKS');
        $record()->assertRedirect(route('vdr.batches.show', $batch));

        $request = $this->ask($staff, 'lanjutan', 'Agus Salim');
        $this->batchPage($staff, $batch)->assertSee('PLKS payment in approval')->assertSee('Next: Request PLKS payment · Budi Santoso');
        $this->approveAndPay($request, $finance);

        $this->assertSame(['2026-11-30', null], [$this->worker('Agus Salim')->plks_paid_at?->toDateString(), $this->worker('Budi Santoso')->plks_paid_at]);
        $this->assertSame('jim_submitted', $this->worker('Agus Salim')->stage());
        $this->batchPage($staff, $batch)->assertSee('Next: Record PLKS · Agus Salim')->assertSee('PLKS paid');

        $agus = $this->worker('Agus Salim')->id;
        $this->travelTo('2026-12-03 10:00');
        $record()->assertSee('Agus Salim')->assertDontSee('Budi Santoso')
            ->set("entries.{$agus}", 'EP900516228180525F01')->set("permitExpiry.{$agus}", '2027-11-29')->set('actionDate', '2026-11-20')->call('submit')
            ->assertHasErrors('actionDate')->assertSee('before the PLKS was paid (30 Nov 2026)')
            ->set('actionDate', '2026-12-02')->call('submit')->assertHasNoErrors();
        $this->assertSame('jim_received', $this->worker('Agus Salim')->stage());
    }

    // ----- The green card -----

    public function test_the_money_for_green_cards_of_several_batches_is_transferred_and_the_invoice_marks_them_processed(): void
    {
        Storage::fake();
        $mega = $this->batch('jim_received', ['Agus Salim' => 'Indonesia']);
        $seri = $this->batch('jim_received', ['Aung Min' => 'Myanmar'], 'Seri Padu Bhd.');
        $staff = $this->staff();
        $finance = $this->finance();

        $page = $this->newRequest($staff, ['for' => 'green_card'])->assertSee('RM 35.00 a worker, transferred to you once approved.');
        $page->set('ticks', array_map(fn (array $group) => [(string) $group['workers']->sole()->id], $page->instance()->groups))->call('submit')->assertHasNoErrors();
        $request = PaymentRequest::sole();
        $this->assertSame(['70.00', '35.00'], [$request->total_amount, $request->amount_per_worker]);

        $this->batchPage($staff, $mega)->assertSee('GC payment in approval')->assertDontSee('Next:')->call('startProgress', 'green-card')->assertStatus(400);
        $this->approveAndPay($request, $finance);
        $this->assertSame('Receipt to come', $request->fresh()->stageLabel());
        $this->assertContains('RM 70.00 transferred to you', $staff->unreadNotifications->pluck('data.title')->all());

        // One batch from its own page, not before the money came; the request then takes its invoice number from there
        $this->travelTo('2026-12-03 10:00');
        $agus = $this->worker('Agus Salim')->id;
        $this->batchPage($staff, $mega)->assertSee('To process GC/TP')->call('startProgress', 'green-card')->assertSet('greenCardStep', 'processed')
            ->set('progressIds', [(string) $agus])->set('proformaInvoice', 'PFHQP26120000001')->set('actionDate', '2026-11-20')->call('recordGreenCards')
            ->assertHasErrors('actionDate')->assertSee('before the money was transferred (30 Nov 2026)')
            ->set('actionDate', '2026-12-01')->call('recordGreenCards')->assertHasNoErrors();
        $this->assertSame(['2026-12-01', false], [$this->worker('Agus Salim')->green_card_processed_at->toDateString(), (bool) $this->worker('Agus Salim')->green_card_by_employer]);

        // The other from the request, with the receipt: nothing is to come any more
        $this->requestPage($staff, $request)->assertSee('the proforma invoice of 1 worker and the receipt')
            ->call('startProof')->assertCount('proofFor', 1)->assertSee("Batch {$seri->batch_no} · Seri Padu Bhd.")->set('proformaInvoice', 'PFHQP26120000002')->set('processedOn', '2026-12-02')
            ->set('incoming', [UploadedFile::fake()->create('CIDB receipt.pdf', 120, 'application/pdf')])
            ->call('saveProof')->assertHasNoErrors();
        $this->assertSame(['2026-12-02', 'PFHQP26120000002'], [$this->worker('Aung Min')->green_card_processed_at->toDateString(), $this->worker('Aung Min')->proforma_invoice]);
        $this->assertSame('Completed', $request->fresh()->stageLabel());
        $this->assertSame(['Agus Salim' => 'PFHQP26120000001', 'Aung Min' => 'PFHQP26120000002'],
            $request->fresh()->lines->mapWithKeys(fn ($line) => [$line->name => $line->proformaInvoice()])->all());

        // Received, as before: the batch is complete
        $this->batchPage($staff, $seri)->call('startProgress', 'green-card')->assertSet('greenCardStep', 'received')
            ->set('progressIds', [(string) $this->worker('Aung Min')->id])->call('recordGreenCards')->assertHasNoErrors();
        $this->assertSame('completed', $seri->fresh()->status);
    }

    public function test_a_green_card_the_employer_pays_for_needs_no_request(): void
    {
        $batch = $this->batch('jim_received', ['Agus Salim' => 'Indonesia', 'Budi Santoso' => 'Indonesia']);
        $staff = $this->staff();
        $this->ask($staff, 'green_card', 'Budi Santoso');

        // Only for those nobody asked the money for
        $agus = $this->worker('Agus Salim')->id;
        $this->batchPage($staff, $batch)->assertSee('Next: Request green card payment · Agus Salim')->assertSee('Paid by the employer')
            ->call('startProgress', 'green-card-payment')->assertSet('greenCardStep', 'employer')
            ->set('progressIds', [(string) $agus, (string) $this->worker('Budi Santoso')->id])->call('recordGreenCards')->assertHasErrors()
            ->set('progressIds', [(string) $agus])->call('recordGreenCards')->assertHasNoErrors();

        $this->assertTrue($this->worker('Agus Salim')->green_card_by_employer);
        $this->assertNull($this->worker('Budi Santoso')->green_card_processed_at);
        $this->assertStringEndsWith('Paid by the employer.', $batch->logs()->value('remarks'));
        $this->newRequest($staff, ['for' => 'green_card'])->assertSee('No worker waits for a green card payment.');
    }

    // ----- One request at a time, and workers who leave -----

    public function test_a_worker_is_on_one_request_for_a_payment_unless_it_was_dropped(): void
    {
        $this->batch('jim_submitted', ['Agus Salim' => 'Indonesia']);
        $staff = $this->staff();
        $page = $this->newRequest($staff, ['for' => 'lanjutan']);
        $first = $this->ask($staff, 'lanjutan', 'Agus Salim');

        // Asked for by someone else since the page was opened
        $page->set('ticks', ["r{$this->worker('Agus Salim')->vdr_batch_id}" => [(string) $this->worker('Agus Salim')->id]])->call('submit')->assertHasErrors();
        try {
            $this->ask($staff, 'lanjutan', 'Agus Salim');
            $this->fail('Asked for twice.');
        } catch (HttpException) {
            $this->assertSame(1, PaymentRequest::count());
        }

        $this->requestPage($staff, $first)->call('startCancel')->set('cancelReason', 'Wrong amount')->call('cancel')->assertHasNoErrors();
        $this->assertNotSame($first->id, $this->ask($staff, 'lanjutan', 'Agus Salim')->id);
    }

    public function test_a_worker_on_a_request_not_paid_yet_is_not_taken_out_of_what_it_pays_for(): void
    {
        $atJim = $this->batch('jim_submitted', ['Agus Salim' => 'Indonesia']);
        $received = $this->batch('jim_received', ['Budi Santoso' => 'Indonesia']);
        $arrived = $this->batch('arrived', ['Aung Min' => 'Myanmar']);
        $staff = $this->staff();
        $requests = [$this->ask($staff, 'lanjutan', 'Agus Salim'), $this->ask($staff, 'green_card', 'Budi Santoso'), $this->ask($staff, 'fomema', 'Aung Min')];
        [$agus, $budi] = array_map(fn (string $name) => $this->worker($name)->id, ['Agus Salim', 'Budi Santoso']);

        $this->batchPage($staff, $atJim)->call('startNone', $agus, 'plks')->assertSet('noneId', null);
        $this->batchPage($staff, $received)->call('startNone', $budi, 'green_card')->assertSet('noneId', null);
        foreach ([
            fn () => $atJim->fresh()->recordNone($staff, $this->worker('Agus Salim'), 'plks', 'Ran away', today()),
            fn () => $arrived->fresh()->undoArrival($staff, $this->worker('Aung Min')),
        ] as $refused) {
            try {
                $refused();
                $this->fail('Taken out while a request would still pay for them.');
            } catch (HttpException $e) {
                $this->assertSame(400, $e->getStatusCode());
            }
        }

        // Cancelled, they can be
        foreach ($requests as $request) {
            $request->update(['status' => 'cancelled']);
        }
        $this->batchPage($staff, $atJim)->call('startNone', $agus, 'plks')->assertSet('noneId', $agus);
        $this->batchPage($staff, $received)->call('startNone', $budi, 'green_card')->assertSet('noneId', $budi);
    }

    // ----- Whose they are -----

    public function test_vdrs_requests_and_renewals_are_kept_apart(): void
    {
        $this->batch('arrived', ['Agus Salim' => 'Indonesia']);
        $staff = $this->staff();
        $request = $this->ask($staff, 'fomema', 'Agus Salim');

        $this->actingAs($staff)->get(route('vdr.payment-requests.index'))->assertOk()->assertSee($request->reference_no);
        $this->get(route('payment-requests.index'))->assertOk()->assertDontSee($request->reference_no);
        $this->get(route('vdr.payment-requests.show', $request))->assertOk()->assertSee($request->reference_no);
        $this->get(route('payment-requests.show', $request))->assertNotFound();
        $this->assertSame(route('vdr.payment-requests.show', $request), $request->page());
    }

    public function test_only_staff_who_can_change_vdr_ask_for_its_payments_or_cancel_them(): void
    {
        $batch = $this->batch('arrived', ['Agus Salim' => 'Indonesia']);
        $request = $this->ask($this->staff(), 'fomema', 'Agus Salim');
        $viewer = User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['vdr']]);
        $renewalOnly = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['renewal']]);

        $this->actingAs($viewer)->get(route('vdr.payment-requests.index'))->assertOk()->assertSee($request->reference_no)->assertDontSee('New payment request');
        $this->get(route('vdr.payment-requests.create'))->assertForbidden();
        $this->requestPage($viewer, $request)->assertDontSee('Cancel request')->call('startCancel')->assertForbidden();
        $this->batchPage($viewer, $batch)->set('tab', 'payments')->assertSee($request->reference_no);
        $this->actingAs($renewalOnly)->get(route('vdr.payment-requests.index'))->assertForbidden();
        $this->get(route('vdr.payment-requests.show', $request))->assertForbidden();
    }

    public function test_who_marks_vdrs_payments_as_paid_is_a_list_of_its_own(): void
    {
        $this->batch('arrived', ['Agus Salim' => 'Indonesia']);
        $renewals = $this->onStatusList($this->staff('Farid Hakim'), 'payment.mark_paid');
        $finance = $this->finance();
        $request = $this->ask($this->staff(), 'fomema', 'Agus Salim');
        $this->approve($request, $finance);

        $this->assertSame(['Chong Mei Ling'], StatusLists::members('vdr_payment.mark_paid')->pluck('name')->all());
        $this->requestPage($renewals, $request)->call('startPaid')->assertForbidden();

        // It waits for them on the home page and in the menu, by module
        $alerts = fn (User $user) => array_column(MenuAlerts::summary($user), 'url', 'label');
        $this->assertSame(route('vdr.payment-requests.index', ['status' => 'approved']), $alerts($finance)['1 VDR payment to pay']);
        $this->assertArrayNotHasKey('1 VDR payment to pay', $alerts($renewals));
        $this->assertCount(1, WorkToDo::waitingFor($finance)['items']);
        $this->assertCount(0, WorkToDo::waitingFor($renewals)['items']);
    }

    // ----- The lists -----

    public function test_the_list_finds_a_request_by_batch_workorder_worker_and_contractor(): void
    {
        $mega = $this->batch('arrived', ['Agus Salim' => 'Indonesia']);
        $seri = $this->batch('jim_received', ['Aung Min' => 'Myanmar'], 'Seri Padu Bhd.');
        $staff = $this->staff();
        [$fomema, $greenCard] = [$this->ask($staff, 'fomema', 'Agus Salim'), $this->ask($staff, 'green_card', 'Aung Min')];
        $shown = fn (array $filters) => Livewire::actingAs($staff)->withQueryParams($filters)->test(Index::class, ['module' => 'vdr'])->instance()->requests->pluck('id')->all();

        $this->assertSame([$greenCard->id, $fomema->id], $shown([]));
        $this->assertSame([$fomema->id], $shown(['for' => 'fomema']));
        $this->assertSame([$greenCard->id], $shown(['contractor' => (string) $seri->workorder->contractor_id]));
        foreach ([$mega->batch_no => $fomema, $seri->workorder->workorder_no => $greenCard, $this->worker('Aung Min')->passport_no => $greenCard, 'Agus' => $fomema] as $search => $request) {
            $this->assertSame([$request->id], $shown(['search' => (string) $search]), "Searching {$search}");
        }
    }

    public function test_the_dashboard_lists_batches_with_a_payment_not_asked_for(): void
    {
        $arrived = $this->batch('arrived', ['Agus Salim' => 'Indonesia', 'Budi Santoso' => 'Indonesia']);
        $atJim = $this->batch('jim_submitted', ['Aung Min' => 'Myanmar']);
        $received = $this->batch('jim_received', ['Kyaw Zin' => 'Myanmar']);
        $staff = $this->staff();
        $rows = fn (string $list) => array_map(fn (array $row) => [$row['workers'], $row['since']->toDateString(), $row['request_url']], PaymentsToRequest::of('vdr')[$list]['rows']);

        // FOMEMA is not pointed out any more once they are with JIM
        $this->assertSame([[2, '2026-10-30', $arrived->paymentPage('fomema')]], $rows('fomema'));
        $this->assertSame([[1, '2026-11-03', $atJim->paymentPage('lanjutan')]], $rows('lanjutan'));
        $this->assertSame([[1, '2026-11-10', $received->paymentPage('green_card')]], $rows('green_card'));
        Livewire::actingAs($staff)->test(Dashboard::class)->set('tab', 'overview')
            ->assertSeeInOrder(['Payments to request', 'FOMEMA', $arrived->batch_no, 'PLKS', $atJim->batch_no, 'Green card', $received->batch_no]);

        $this->ask($staff, 'fomema', 'Agus Salim');
        $request = $this->ask($staff, 'green_card', 'Kyaw Zin');
        $this->assertSame([1, []], [$rows('fomema')[0][0], $rows('green_card')]);
        $request->update(['status' => 'cancelled']);
        $this->assertCount(1, $rows('green_card'));
    }

    public function test_the_demo_seeder_only_adds_requests_where_vdr_has_none(): void
    {
        foreach (['arrived', 'arrived', 'jim_submitted', 'jim_submitted', 'jim_received', 'jim_received', 'jim_received'] as $i => $stage) {
            $this->batch($stage, ["Worker {$i}" => 'Indonesia']);
        }
        $this->staff();
        $this->finance();
        User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);

        $this->seed(VdrPaymentRequestSeeder::class);
        $added = PaymentRequest::orderBy('id')->get()->map(fn (PaymentRequest $request) => "{$request->purpose} {$request->status}")->all();
        $this->seed(VdrPaymentRequestSeeder::class);

        $this->assertSame(['fomema paid', 'fomema in_approval', 'lanjutan paid', 'lanjutan approved', 'green_card paid', 'green_card in_approval'], $added);
        $this->assertSame(6, PaymentRequest::count());
        // The clock it moved back for them goes on as usual
        $this->assertFalse(Carbon::hasTestNow());
    }
}
