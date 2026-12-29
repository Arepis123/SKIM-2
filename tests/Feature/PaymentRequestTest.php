<?php

namespace Tests\Feature;

use App\Livewire\Notifications\Index as Notifications;
use App\Livewire\PaymentRequests\Create;
use App\Livewire\PaymentRequests\Index;
use App\Livewire\PaymentRequests\Show;
use App\Livewire\Renewals\Show as RenewalShow;
use App\Models\Contractor;
use App\Models\PaymentRequest;
use App\Models\PermitRenewal;
use App\Models\Receipt;
use App\Models\Setting;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** Renewal > Payment Requests, for PLKS renewals above all: the outsource ones are in OutsourceRenewalTest. */
class PaymentRequestTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function contractor(string $name): Contractor
    {
        $n = ++$this->n;

        return Contractor::create([
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => $name, 'ssm_no' => "S{$n}",
            'cidb_grade' => 'G4', 'cidb_expires_at' => today()->addYear(), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'Encik Izzat', 'phone' => '+60123456789', 'email' => 'office@example.com', 'workers' => 0, 'status' => 'active',
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01',
        ]);
    }

    private function staff(string $name = 'Nurul Nadia'): User
    {
        return User::factory()->create(['name' => $name, 'role' => User::ROLE_STAFF]);
    }

    /** Whoever approves Finance's step of every payment request and marks them paid. */
    private function finance(): User
    {
        $finance = $this->onStatusList($this->staff('Chong Mei Ling'), 'payment.mark_paid');
        foreach (['fomema', 'fomema_appeal', 'green_card'] as $purpose) {
            $this->nameApprover("payment_{$purpose}", $finance, 'finance_approved');
        }

        return $finance;
    }

    /** An active Normal worker, whose permit ends in 20 days and is renewed for the $year-th year. */
    private function worker(Contractor $contractor, string $name, string $nationality = 'Myanmar', int $year = 8): Worker
    {
        return $contractor->workerRecords()->create([
            'name' => $name, 'passport_no' => 'P'.++$this->n, 'nationality' => $nationality, 'type' => 'normal', 'status' => 'active', 'substatus' => 'Hired',
            'permit_expires_at' => today()->addDays(20), 'entered_at' => today()->addDays(20)->subYears($year - 1),
        ]);
    }

    /**
     * A PLKS renewal of these workers, each of them at $stage (PermitRenewal::WORKER_STAGES).
     *
     * @param  list<Worker>  $workers
     * @param  array<string, mixed>  $workerColumns
     */
    private function renewal(Contractor $contractor, array $workers, string $stage, array $workerColumns = []): PermitRenewal
    {
        $renewal = PermitRenewal::create([
            'workorder_no' => PermitRenewal::nextWorkorderNo(today()), 'contractor_id' => $contractor->id, 'branch' => 'KL', 'status' => $stage,
            'submitted_at' => today()->subDays(30), 'attending_officer' => 'Nurul Nadia', 'created_by' => 'Nurul Nadia', 'sender_name' => 'Encik Izzat',
            'sender_phone' => '+60123456789', 'receipt_no' => 'OR900001-KL',
        ]);
        $renewal->addWorkers($workers);
        $renewal->workers()->update(['stage' => $stage, 'jim_submitted_at' => today()->subDays(20)] + $workerColumns);

        return $renewal->refresh();
    }

    /** A receipt of $contractor for the FOMEMA of $workers workers, with other fees on it. */
    private function fomemaReceipt(Contractor $contractor, int $workers): Receipt
    {
        return Receipt::factory()->paying(['fomema_medical' => [207 * $workers, 16.56 * $workers], 'fomema_processing' => [50]])
            ->create(['payment_type' => 'fomema', 'contractor_id' => $contractor->id, 'received_from' => $contractor->name, 'workers_count' => $workers]);
    }

    /** @param  array<string, mixed>  $query  type, for, renewal, contractor */
    private function newRequest(User $user, array $query): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($query)->test(Create::class);
    }

    private function fomemaPage(User $user, Contractor $contractor, string $for = 'fomema'): Testable
    {
        return $this->newRequest($user, ['type' => 'plks', 'for' => $for, 'contractor' => $contractor->id]);
    }

    /**
     * @param  list<Worker>  $workers
     * @return list<string>
     */
    private function ids(Worker ...$workers): array
    {
        return array_map(fn (Worker $worker) => (string) $worker->id, $workers);
    }

    /** Approved at the step it waits at, in $user's notifications, and marked paid. */
    private function approveAndPay(PaymentRequest $request, User $user): void
    {
        Livewire::actingAs($user)->test(Notifications::class)->call('showRequest', $request->fresh()->approvalRequest->id)->call('approve')->assertHasNoErrors();
        Livewire::actingAs($user)->test(Show::class, ['paymentRequest' => $request->fresh()])->call('startPaid')->call('markPaid')->assertHasNoErrors();
    }

    // ----- FOMEMA, before a PLKS renewal: the contractor pays first -----

    public function test_a_plks_fomema_request_needs_the_contractors_receipt_and_is_for_no_more_workers_than_it_covers(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        [$aung, $kyaw, $thura, $zaw] = array_map(fn (string $name) => $this->worker($contractor, $name), ['Aung Min', 'Kyaw Zin', 'Thura Oo', 'Zaw Lin']);
        $staff = $this->staff();
        $finance = $this->finance();

        // Nothing it paid is for FOMEMA: another fee, another contractor's, a cancelled one, one of over a year ago
        Receipt::factory()->paying(['jim_plks' => [60]])->create(['payment_type' => 'renewal_permit', 'contractor_id' => $contractor->id, 'workers_count' => 4]);
        $othersReceipt = $this->fomemaReceipt($this->contractor('Seri Padu Bhd.'), 5);
        $this->fomemaReceipt($contractor, 4)->update(['cancelled_at' => now(), 'cancelled_by' => 'Chong Mei Ling', 'cancel_reason' => 'Issued twice']);
        $this->fomemaReceipt($contractor, 4)->update(['received_on' => today()->subMonths(13)]);
        $this->fomemaPage($staff, $contractor)->assertSee('No receipt to use')
            ->set('workerIds', $this->ids($aung))->call('submit')->assertHasErrors('receiptId')
            ->set('receiptId', (string) $othersReceipt->id)->call('submit')->assertHasErrors('receiptId');
        $this->assertSame(0, PaymentRequest::count());

        // One for 3 workers: not 4 on one request…
        $receipt = $this->fomemaReceipt($contractor, 3);
        $this->fomemaPage($staff, $contractor)->assertSee("{$receipt->receipt_no} · ".today()->format('d M Y').' · 3 workers left')
            ->set('receiptId', (string) $receipt->id)
            ->set('workerIds', $this->ids($aung, $kyaw, $thura, $zaw))->call('submit')
            ->assertHasErrors('receiptId')->assertSee("{$receipt->receipt_no} has 3 workers left, and you ask for 4 workers. The contractor pays first.")
            ->set('workerIds', $this->ids($aung, $kyaw))->call('submit')->assertHasNoErrors();
        $request = PaymentRequest::sole();
        $this->assertSame(['plks', 'fomema', 'in_approval', $contractor->id, $receipt->id, 2, '450.12'],
            [$request->kind, $request->purpose, $request->status, $request->contractor_id, $request->receipt_id, $request->workers_count, $request->total_amount]);
        $this->assertSame([['Aung Min', $aung->id, 223.56], ['Kyaw Zin', $kyaw->id, 223.56]],
            $request->lines->map(fn ($line) => [$line->name, $line->worker_id, (float) $line->amount])->all());

        // …nor over two, and no worker twice
        $this->fomemaPage($staff, $contractor)->assertSee('1 worker left')->assertSee("On {$request->reference_no}")
            ->set('receiptId', (string) $receipt->id)
            ->set('workerIds', $this->ids($thura, $zaw))->call('submit')->assertHasErrors('receiptId')
            ->set('workerIds', $this->ids($aung))->call('submit')->assertHasErrors('workerIds')
            ->set('workerIds', $this->ids($thura))->call('submit')->assertHasNoErrors();
        $this->assertSame(2, PaymentRequest::count());
        $this->fomemaPage($staff, $contractor)->assertSee('No receipt to use');

        // Cancelled, what it took of the receipt is free again; paid, it isn't, and the worker is only marked
        Livewire::actingAs($staff)->test(Show::class, ['paymentRequest' => PaymentRequest::latest('id')->first()])
            ->call('startCancel')->set('cancelReason', 'Wrong worker')->call('cancel')->assertHasNoErrors();
        $this->approveAndPay($request, $finance);
        $this->fomemaPage($staff, $contractor)->assertSee('1 worker left')
            ->assertSee('Paid '.today()->format('d M Y').", {$request->reference_no}")
            ->set('receiptId', (string) $receipt->id)->set('workerIds', $this->ids($aung))->call('submit')->assertHasNoErrors();
        $this->assertSame([$aung->id], PaymentRequest::latest('id')->first()->lines->pluck('worker_id')->all());
    }

    public function test_an_appeal_is_covered_by_the_amount_on_the_receipt(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        [$aung, $kyaw] = [$this->worker($contractor, 'Aung Min'), $this->worker($contractor, 'Kyaw Zin')];
        $receipt = Receipt::factory()->paying(['fomema_appeal' => [200]])->create(['payment_type' => 'appeal_fomema', 'contractor_id' => $contractor->id]);

        $this->fomemaPage($this->staff(), $contractor, 'fomema_appeal')->assertSee('RM 200.00 left')
            ->set('receiptId', (string) $receipt->id)->set('workerIds', $this->ids($aung, $kyaw))
            ->set("workerAmounts.{$aung->id}", '150')->call('submit')->assertHasErrors('workerAmounts')->assertSee('Key in the amount of Kyaw Zin.')
            ->set("workerAmounts.{$kyaw->id}", '50.01')->call('submit')->assertHasErrors('receiptId')
            ->assertSee("{$receipt->receipt_no} has RM 200.00 left, and you ask for RM 200.01. The contractor pays first.")
            ->set("workerAmounts.{$kyaw->id}", '50')->call('submit')->assertHasNoErrors();

        $this->assertSame(['200.00', null, '0.00'], [PaymentRequest::sole()->total_amount, PaymentRequest::sole()->amount_per_worker, PaymentRequest::sole()->fee]);
    }

    public function test_a_contractor_who_paid_in_e_clab_needs_its_receipt_no_and_one_used_before_is_only_pointed_out(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        [$aung, $kyaw] = [$this->worker($contractor, 'Aung Min'), $this->worker($contractor, 'Kyaw Zin')];
        $staff = $this->staff();

        $this->fomemaPage($staff, $contractor)->set('paidThrough', 'eclab')->set('workerIds', $this->ids($aung))
            ->call('submit')->assertHasErrors(['eclabReceiptNo' => 'required'])
            ->set('eclabReceiptNo', 'EC-2612-77')->assertDontSee('Already on')->call('submit')->assertHasNoErrors();
        $request = PaymentRequest::sole();
        $this->assertSame([null, 'EC-2612-77', 'in_approval'], [$request->receipt_id, $request->eclab_receipt_no, $request->status]);
        Livewire::actingAs($staff)->test(Show::class, ['paymentRequest' => $request])->assertSee('EC-2612-77');

        $this->fomemaPage($staff, $contractor)->set('paidThrough', 'eclab')->set('eclabReceiptNo', 'EC-2612-77')
            ->assertSee("Already on {$request->reference_no} (1 worker): check that it covers these workers too.")
            ->set('workerIds', $this->ids($kyaw))->call('submit')->assertHasNoErrors();
        $this->assertSame(2, PaymentRequest::count());
    }

    public function test_a_request_whose_receipt_is_cancelled_since_can_be_neither_approved_nor_paid(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $finance = $this->finance();
        $receipt = $this->fomemaReceipt($contractor, 2);
        $ask = fn (Worker $worker) => PaymentRequest::askForFomema($finance, 'fomema', $contractor, [$worker->id => null], $receipt)->sole();
        [$waiting, $toPay] = [$ask($this->worker($contractor, 'Aung Min')), $ask($this->worker($contractor, 'Kyaw Zin'))];
        $this->assertNull($toPay->approvalRequest->approve($finance));

        $receipt->update(['cancelled_at' => now(), 'cancelled_by' => 'Chong Mei Ling', 'cancel_reason' => 'Payment bounced']);

        $this->assertStringContainsString("Receipt {$receipt->receipt_no} was cancelled", (string) $waiting->fresh()->approvalRequest->approve($finance));
        $this->assertSame(['in_approval', 'approved'], [$waiting->fresh()->status, $toPay->fresh()->status]);
        Livewire::actingAs($finance)->test(Show::class, ['paymentRequest' => $toPay->fresh()])->assertSee("Receipt {$receipt->receipt_no} was cancelled")
            ->call('startPaid')->assertForbidden();
    }

    // ----- Lanjutan and green cards of PLKS renewals -----

    public function test_a_lanjutan_request_takes_workers_of_several_renewals_at_what_immigration_charge_each(): void
    {
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $seri = $this->contractor('Seri Padu Bhd.');
        $first = $this->renewal($mega, [$this->worker($mega, 'Abdul Karim', 'Bangladesh'), $this->worker($mega, 'Rafiqul Islam', 'Bangladesh', 11)], 'submitted');
        $second = $this->renewal($seri, [$this->worker($seri, 'Selim Reza', 'Bangladesh')], 'submitted');
        // Not waiting for it: approved only, or submitted before SKIM asked for it
        $this->renewal($seri, [$this->worker($seri, 'Aung Min')], 'approved');
        $this->renewal($seri, [$this->worker($seri, 'Kyaw Zin')], 'submitted', ['without_lanjutan' => true]);
        $staff = $this->staff();
        [$karim, $rafiqul, $selim] = [...$first->workers->modelKeys(), ...$second->workers->modelKeys()];

        $this->newRequest($staff, ['type' => 'plks', 'for' => 'lanjutan', 'renewal' => $second->id])->assertSee('Selim Reza')->assertDontSee('Abdul Karim');
        $page = $this->newRequest($staff, ['type' => 'plks', 'for' => 'lanjutan'])
            ->assertSee('Abdul Karim')->assertSee('Selim Reza')->assertDontSee('Aung Min')->assertDontSee('Kyaw Zin')
            // PLKS 60, processing 125, visa 20 and levy 1,850, or 6,000 from year 11
            ->assertSet('workerAmounts', [$karim => '2055.00', $rafiqul => '6205.00', $selim => '2055.00'])
            ->set("workerAmounts.{$selim}", '')
            ->set('ticks', ["c{$mega->id}" => [(string) $karim, (string) $rafiqul], "c{$seri->id}" => [(string) $selim]])
            ->call('submit')->assertHasErrors("workerAmounts.{$selim}")
            ->set("workerAmounts.{$selim}", '2100')->call('submit')->assertHasNoErrors();

        $request = PaymentRequest::sole();
        $page->assertRedirect(route('payment-requests.show', $request));
        $this->assertSame([null, 3, '10360.00', 'in_approval'], [$request->contractor_id, $request->workers_count, $request->total_amount, $request->status]);
        $this->assertStringEndsWith('Lanjutan, RM 10,360.00 for 3 workers of 2 renewals, 2 of them here.', $first->logs()->where('remarks', 'like', '%Lanjutan, %')->sole()->remarks);
        Livewire::actingAs($staff)->test(RenewalShow::class, ['renewal' => $second])->assertSee($request->reference_no);

        // Paid, the workers of both renewals wait for JIM's result
        $request->update(['status' => 'approved']);
        $finance = $this->finance();
        Livewire::actingAs($finance)->test(Show::class, ['paymentRequest' => $request])->call('startPaid')->set('paymentRef', 'FPX2612001')->call('markPaid')->assertHasNoErrors();
        $this->assertSame(['paid', 'paid'], [$first->fresh()->status, $second->fresh()->status]);
        $this->assertSame([today()->toDateString()], $first->workers()->get()->map(fn ($worker) => $worker->paid_at->toDateString())->unique()->all());
        $this->assertSame("Lanjutan paid ({$request->reference_no}). Waiting for JIM's result.", $second->logs()->value('remarks'));
    }

    public function test_lanjutan_on_a_special_pass_renewal_has_the_pass_at_the_configured_fee(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $specialPass = $this->renewal($contractor, [$this->worker($contractor, 'Abdul Karim', 'Bangladesh'), $this->worker($contractor, 'Rafiqul Islam', 'Bangladesh', 11)], 'submitted');
        $specialPass->update(['workorder_type' => 'special_pass']);
        $normal = $this->renewal($contractor, [$this->worker($contractor, 'Selim Reza', 'Bangladesh')], 'submitted');
        [$karim, $rafiqul, $selim] = [...$specialPass->workers->modelKeys(), ...$normal->workers->modelKeys()];
        $page = fn () => $this->newRequest($this->staff(), ['type' => 'plks', 'for' => 'lanjutan']);

        // The same nationality and year, with and without the pass
        $page()->assertSet('workerAmounts', [$karim => '2075.00', $rafiqul => '6225.00', $selim => '2055.00']);

        Setting::put('receipt_fee.jim_special_pass', 100);
        $page()->assertSet('workerAmounts', [$karim => '2155.00', $rafiqul => '6305.00', $selim => '2055.00']);
    }

    public function test_a_green_card_request_pays_several_proforma_invoices_at_the_configured_fee_and_only_finance_approve_it(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $processed = fn (string $invoice) => ['proforma_invoice' => $invoice, 'gc_processed_at' => today()];
        $first = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min')], 'gc_processed', $processed('PFHQP26120000001'));
        $second = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin')], 'gc_processed', $processed('PFHQP26120000002'));
        // Not to pay for: the employer does, or it was not asked for then
        $this->renewal($contractor, [$this->worker($contractor, 'Thura Oo')], 'gc_processed', ['gc_by_employer' => true, 'gc_processed_at' => today()]);
        $this->renewal($contractor, [$this->worker($contractor, 'Zaw Lin')], 'jim_received', ['without_gc' => true]);
        $staff = $this->staff();
        $finance = $this->finance();

        $this->newRequest($staff, ['type' => 'plks', 'for' => 'green_card'])->assertSee('RM 35.00 a worker')
            ->assertSee('PFHQP26120000001')->assertSee('PFHQP26120000002')->assertDontSee('Thura Oo')->assertDontSee('Zaw Lin')
            ->set('ticks', ["c{$contractor->id}" => [(string) $first->workers->first()->id, (string) $second->workers->first()->id]])
            ->call('submit')->assertHasNoErrors();
        $request = PaymentRequest::sole();
        $this->assertSame(['70.00', '35.00', $contractor->id], [$request->total_amount, $request->amount_per_worker, $request->contractor_id]);
        $this->assertSame(['Chong Mei Ling'], $request->approvalRequest->steps->map(fn ($step) => $step->approver()?->name)->all());

        $this->approveAndPay($request, $finance);
        $this->assertSame('paid', $request->fresh()->status);
        foreach ([$first, $second] as $renewal) {
            // Paid is no stage of its own: the temporary pass is what comes next
            $this->assertSame(['gc_processed', 'gc_paid'], [$renewal->fresh()->status, $renewal->workers()->sole()->nextStep()]);
            Livewire::actingAs($staff)->test(RenewalShow::class, ['renewal' => $renewal->fresh()])->assertSee('Next: Record CIDB temporary pass');
        }

        // A new fee is for new requests: this one keeps its own
        Setting::put(Setting::GREEN_CARD_FEE, 60);
        $this->newRequest($staff, ['type' => 'plks', 'for' => 'green_card'])->assertSee('RM 60.00 a worker');
        $this->assertSame('70.00', $request->fresh()->total_amount);
    }

    public function test_workers_past_a_step_when_payments_were_brought_in_go_on_without_it(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $withJim = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min')], 'submitted');
        $back = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin')], 'jim_received');
        $approved = $this->renewal($contractor, [$this->worker($contractor, 'Thura Oo')], 'approved');

        $migration = include database_path('migrations/2026_12_29_230007_open_payment_requests_to_plks_renewals.php');
        $migration->down();
        $migration->up();

        $worker = fn (PermitRenewal $renewal) => $renewal->workers()->sole();
        $this->assertSame([[true, false], [true, true], [false, false]],
            array_map(fn (PermitRenewal $renewal) => [(bool) $worker($renewal)->without_lanjutan, (bool) $worker($renewal)->without_gc], [$withJim, $back, $approved]));
        $staff = $this->staff();
        Livewire::actingAs($staff)->test(RenewalShow::class, ['renewal' => $withJim->fresh()])->assertSee('Next: Record JIM result');
        Livewire::actingAs($staff)->test(RenewalShow::class, ['renewal' => $back->fresh()])->assertSee('Next: Record CIDB temporary pass');
    }

    // ----- The list -----

    public function test_the_list_has_every_request_and_filters_them(): void
    {
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $seri = $this->contractor('Seri Padu Bhd.');
        $by = $this->finance();
        $receipt = $this->fomemaReceipt($mega, 1);
        $fomema = PaymentRequest::askForFomema($by, 'fomema', $mega, [$this->worker($mega, 'Aung Min')->id => null], $receipt)->sole();
        $renewal = $this->renewal($seri, [$this->worker($seri, 'Kyaw Zin')], 'gc_processed', ['proforma_invoice' => 'PFHQP26120000001', 'gc_processed_at' => today()]);
        $greenCard = PermitRenewal::requestPayment($by, 'green_card', [$renewal->workers->first()->id => null])->sole();
        $this->assertNull($greenCard->approvalRequest->approve($by));
        $shown = fn (array $filters) => Livewire::actingAs($by)->withQueryParams($filters)->test(Index::class)->instance()->requests->pluck('id')->all();

        $this->assertSame([$greenCard->id, $fomema->id], $shown([]));
        $this->assertSame([$fomema->id], $shown(['for' => 'fomema']));
        $this->assertSame([], $shown(['type' => 'outsource']));
        $this->assertSame([$greenCard->id], $shown(['status' => 'approved']));
        $this->assertSame([$greenCard->id, $fomema->id], $shown(['status' => 'open']));
        $this->assertSame([$greenCard->id], $shown(['contractor' => (string) $seri->id]));
        foreach (['PFHQP26120000001' => $greenCard, $renewal->workorder_no => $greenCard, $receipt->receipt_no => $fomema, 'Aung' => $fomema] as $search => $request) {
            $this->assertSame([$request->id], $shown(['search' => (string) $search]), "Searching {$search}");
        }

        // What waits for this user: one to pay, one to decide
        Livewire::actingAs($by)->test(Index::class)->assertSee('1 request to pay')->assertSee('1 request waiting for your decision')
            ->call('showToPay')->assertSet('status', 'approved');
        Livewire::actingAs($this->staff())->test(Index::class)->assertDontSee('request to pay')->assertDontSee('waiting for your decision');
    }

    public function test_only_staff_who_can_change_renewals_ask_for_payments_or_cancel_them(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $request = PaymentRequest::askForFomema($this->finance(), 'fomema', $contractor, [$this->worker($contractor, 'Aung Min')->id => null], null, 'EC-1')->sole();
        $viewer = User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['renewal']]);
        $outsider = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['labour']]);

        $this->actingAs($viewer)->get(route('payment-requests.index'))->assertOk()->assertSee($request->reference_no)->assertDontSee('New payment request');
        $this->get(route('payment-requests.create'))->assertForbidden();
        Livewire::actingAs($viewer)->test(Show::class, ['paymentRequest' => $request])->assertDontSee('Cancel request')->call('startCancel')->assertForbidden();
        $this->actingAs($outsider)->get(route('payment-requests.index'))->assertForbidden();
        $this->get(route('payment-requests.show', $request))->assertForbidden();
    }
}
