<?php

namespace Tests\Feature;

use App\Livewire\Notifications\Index as Notifications;
use App\Livewire\PaymentRequests\Create;
use App\Livewire\PaymentRequests\Index;
use App\Livewire\PaymentRequests\Show;
use App\Livewire\Renewals\Show as RenewalShow;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\PaymentRequest;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalWorker;
use App\Models\Setting;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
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

    /** What is asked for a contractor's workers on a PLKS FOMEMA request (PaymentRequest::askForFomema()), on its payment in e-CLAB. */
    private function asked(Contractor $contractor, string $eclabPaymentRef, Worker ...$workers): array
    {
        return ['contractor' => $contractor, 'amounts' => array_fill_keys(array_column($workers, 'id'), null), 'eclab_payment_ref' => $eclabPaymentRef];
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

    // ----- FOMEMA, before a PLKS renewal: the contractor pays first, in e-CLAB -----

    public function test_a_plks_fomema_request_needs_the_contractors_e_clab_payment(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        [$aung, $kyaw] = [$this->worker($contractor, 'Aung Min'), $this->worker($contractor, 'Kyaw Zin')];
        $staff = $this->staff();
        [$ticks, $ref] = ["ticks.c{$contractor->id}", "paymentRefs.c{$contractor->id}"];

        $this->fomemaPage($staff, $contractor)->set($ticks, $this->ids($aung))
            ->call('submit')->assertHasErrors([$ref => 'required'])
            ->set($ref, ' OR-L-123456-1234 ')->assertDontSee('Already on')->call('submit')->assertHasNoErrors();
        $request = PaymentRequest::sole();
        $this->assertSame(['plks', 'fomema', 'in_approval', $contractor->id, '226.56'],
            [$request->kind, $request->purpose, $request->status, $request->contractor_id, $request->total_amount]);
        $this->assertSame([['Aung Min', $aung->id, 223.56, $contractor->id, 'OR-L-123456-1234']],
            $request->lines->map(fn ($line) => [$line->name, $line->worker_id, (float) $line->amount, $line->contractor_id, $line->eclab_payment_ref])->all());
        $this->assertSame('FOMEMA checkup, RM 226.56 for 1 worker of Mega Bina Sdn. Bhd. (e-CLAB payment OR-L-123456-1234).', $request->summaryLine());
        Livewire::actingAs($staff)->test(Show::class, ['paymentRequest' => $request])->assertSee('OR-L-123456-1234');

        // Used again, it is only pointed out: SKIM can't tell how many workers it is for
        $this->fomemaPage($staff, $contractor)->set($ref, 'OR-L-123456-1234')
            ->assertSee("Already on {$request->reference_no} (1 worker): check that it covers these workers too.")
            ->set($ticks, $this->ids($kyaw))->call('submit')->assertHasNoErrors();
        $this->assertSame(2, PaymentRequest::count());
    }

    public function test_a_worker_is_on_one_open_fomema_request_at_a_time_and_only_marked_once_it_is_paid(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        [$aung, $kyaw] = [$this->worker($contractor, 'Aung Min'), $this->worker($contractor, 'Kyaw Zin')];
        $staff = $this->staff();
        $finance = $this->finance();
        [$ticks, $ref] = ["ticks.c{$contractor->id}", "paymentRefs.c{$contractor->id}"];
        [$paid, $cancelled] = array_map(fn (Worker $worker) => PaymentRequest::askForFomema($staff, 'fomema', [$this->asked($contractor, 'EC-1', $worker)])->sole(), [$aung, $kyaw]);

        $this->fomemaPage($staff, $contractor)->assertSee("On {$paid->reference_no}")->set($ref, 'EC-2')
            ->set($ticks, $this->ids($aung))->call('submit')->assertHasErrors($ticks);

        Livewire::actingAs($staff)->test(Show::class, ['paymentRequest' => $cancelled])
            ->call('startCancel')->set('cancelReason', 'Wrong worker')->call('cancel')->assertHasNoErrors();
        $this->approveAndPay($paid, $finance);
        $this->fomemaPage($staff, $contractor)->assertSee('Paid '.today()->format('d M Y').", {$paid->reference_no}")
            ->set($ref, 'EC-2')->set($ticks, $this->ids($aung, $kyaw))->call('submit')->assertHasNoErrors();
        $this->assertSame([$aung->id, $kyaw->id], PaymentRequest::latest('id')->first()->lines->pluck('worker_id')->all());
    }

    public function test_an_appeal_is_each_workers_own_amount(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        [$aung, $kyaw] = [$this->worker($contractor, 'Aung Min'), $this->worker($contractor, 'Kyaw Zin')];

        $this->fomemaPage($this->staff(), $contractor, 'fomema_appeal')->set("paymentRefs.c{$contractor->id}", 'EC-1')
            ->set("ticks.c{$contractor->id}", $this->ids($aung, $kyaw))
            ->set("workerAmounts.{$aung->id}", '150')->assertSee('RM 49,850.00 left.')
            ->call('submit')->assertHasErrors("ticks.c{$contractor->id}")->assertSee('Key in the amount of Kyaw Zin.')
            ->set("workerAmounts.{$kyaw->id}", '50')->call('submit')->assertHasNoErrors();

        $this->assertSame(['200.00', null, '0.00'], [PaymentRequest::sole()->total_amount, PaymentRequest::sole()->amount_per_worker, PaymentRequest::sole()->fee]);
    }

    public function test_one_fomema_request_takes_workers_of_several_contractors_each_on_its_own_payment(): void
    {
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $seri = $this->contractor('Seri Padu Bhd.');
        $jaya = $this->contractor('Jaya Teknik Sdn. Bhd.');
        [$aung, $kyaw, $thura, $zaw] = [$this->worker($mega, 'Aung Min'), $this->worker($mega, 'Kyaw Zin'), $this->worker($seri, 'Thura Oo'), $this->worker($jaya, 'Zaw Lin')];
        $staff = $this->staff();

        $page = $this->newRequest($staff, ['type' => 'plks', 'for' => 'fomema'])->assertSee('Add the contractors')
            ->call('submit')->assertHasErrors(['contractorIds' => 'required'])
            ->set('contractorId', (string) $mega->id)->assertSet('contractorId', '')->assertSee('Aung Min')
            ->set('contractorId', (string) $seri->id)->assertSee('Aung Min')->assertSee('Thura Oo')
            ->set('contractorId', (string) $jaya->id)->set('contractorId', (string) $mega->id)->assertSet('contractorIds', [$jaya->id, $seri->id, $mega->id]);
        $this->assertSame([], $page->instance()->contractorOptions->pluck('name')->all());

        // Jaya has no payment keyed in: it holds the request back while its worker is ticked, not once it is only added
        $page->set("paymentRefs.c{$mega->id}", 'EC-1')->set("paymentRefs.c{$seri->id}", 'EC-2')->call('submit')->assertHasErrors('ticks')
            ->set("ticks.c{$mega->id}", $this->ids($aung, $kyaw))->set("ticks.c{$seri->id}", $this->ids($thura))->set("ticks.c{$jaya->id}", $this->ids($zaw))
            ->assertSet('plan', [['contractors' => ['Jaya Teknik Sdn. Bhd.' => 1, 'Seri Padu Bhd.' => 1, 'Mega Bina Sdn. Bhd.' => 2], 'count' => 4, 'fee' => 3.0, 'total' => 897.24]])
            ->assertSee('room for 219 more workers')
            ->call('submit')->assertHasErrors("paymentRefs.c{$jaya->id}")->assertHasNoErrors(["paymentRefs.c{$mega->id}", "paymentRefs.c{$seri->id}"])
            ->assertSee('Not sent yet: see Jaya Teknik Sdn. Bhd. above.')
            ->set("ticks.c{$jaya->id}", [])->call('submit')->assertHasNoErrors();

        $request = PaymentRequest::sole();
        $this->assertSame([null, 3, '3.00', '673.68'], [$request->contractor_id, $request->workers_count, $request->fee, $request->total_amount]);
        $this->assertSame([['Aung Min', $mega->id, 'EC-1'], ['Kyaw Zin', $mega->id, 'EC-1'], ['Thura Oo', $seri->id, 'EC-2']],
            $request->lines->map(fn ($line) => [$line->name, $line->contractor_id, $line->eclab_payment_ref])->all());
        $this->assertSame('FOMEMA checkup, RM 673.68 for 3 workers of 2 contractors (e-CLAB payments EC-1 and EC-2).', $request->summaryLine());

        // Who is whose, on its page and to its approver; and it is found by each contractor
        Livewire::actingAs($staff)->test(Show::class, ['paymentRequest' => $request])->assertSeeInOrder(['Aung Min', 'Mega Bina Sdn. Bhd.', 'EC-1', 'Thura Oo', 'Seri Padu Bhd.', 'EC-2']);
        Livewire::actingAs($this->finance())->test(Notifications::class)->call('showRequest', $request->approvalRequest->id)
            ->assertSee('2 contractors')->assertSee('Seri Padu Bhd.')->assertSee('EC-1 and EC-2');
        $this->assertSame([[$request->approvalRequest->id], []], array_map(fn (string $name) => ApprovalRequest::query()->search($name)->pluck('id')->all(), ['Seri Padu', 'Jaya Teknik']));
        $this->assertSame([[$request->id], [$request->id], []], array_map(fn (Contractor $contractor) => PaymentRequest::query()->forContractor($contractor->id)->pluck('id')->all(), [$mega, $seri, $jaya]));
    }

    public function test_a_contractor_added_can_be_removed_and_inactive_workers_left_out_again_are_unticked(): void
    {
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $seri = $this->contractor('Seri Padu Bhd.');
        [$aung, $kyaw, $thura] = [$this->worker($mega, 'Aung Min'), $this->worker($mega, 'Kyaw Zin'), $this->worker($seri, 'Thura Oo')];
        $kyaw->update(['status' => 'inactive']);

        $page = $this->fomemaPage($this->staff(), $mega)->set('contractorId', (string) $seri->id)
            ->assertDontSee('Kyaw Zin')->set("lists.c{$mega->id}.inactive", true)->assertSee('Kyaw Zin')
            ->set("ticks.c{$mega->id}", $this->ids($aung, $kyaw))->set("ticks.c{$seri->id}", $this->ids($thura))
            ->set("lists.c{$mega->id}.inactive", false)->assertSet("ticks.c{$mega->id}", $this->ids($aung))
            ->set("lists.c{$mega->id}.search", 'nobody')->assertDontSee('Aung Min')->assertSee('Thura Oo');
        $this->assertSame($this->ids($thura, $aung), $page->instance()->picked());

        $page->call('removeContractor', $seri->id)->assertDontSee('Thura Oo');
        $this->assertSame($this->ids($aung), $page->instance()->picked());
        $this->assertSame(['Seri Padu Bhd.'], $page->instance()->contractorOptions->pluck('name')->all());
    }

    public function test_over_the_limit_the_contractors_workers_go_on_more_requests_in_the_order_asked(): void
    {
        Setting::put(Setting::FOMEMA_CHECKUP_FEE, 20000);
        $by = $this->finance();
        [$mega, $seri] = [$this->contractor('Mega Bina Sdn. Bhd.'), $this->contractor('Seri Padu Bhd.')];
        // Made in turns, so that the order asked in is not their IDs'
        [$thura, $aung, $zaw, $kyaw] = [$this->worker($seri, 'Thura Oo'), $this->worker($mega, 'Aung Min'), $this->worker($seri, 'Zaw Lin'), $this->worker($mega, 'Kyaw Zin')];

        $requests = PaymentRequest::askForFomema($by, 'fomema', [$this->asked($mega, 'EC-1', $aung, $kyaw), $this->asked($seri, 'EC-2', $thura, $zaw)]);

        $this->assertSame([[$mega->id, ['Aung Min', 'Kyaw Zin'], '40003.00'], [$seri->id, ['Thura Oo', 'Zaw Lin'], '40003.00']],
            $requests->map(fn (PaymentRequest $request) => [$request->contractor_id, $request->lines->pluck('name')->all(), $request->total_amount])->all());
    }

    public function test_a_worker_is_only_asked_for_on_a_payment_of_the_contractor_they_are_with(): void
    {
        $by = $this->finance();
        [$mega, $seri] = [$this->contractor('Mega Bina Sdn. Bhd.'), $this->contractor('Seri Padu Bhd.')];
        [$aung, $thura] = [$this->worker($mega, 'Aung Min'), $this->worker($seri, 'Thura Oo')];

        foreach ([
            'with no payment' => [$this->asked($mega, ' ', $aung)],
            'as another contractor\'s worker' => [$this->asked($seri, 'EC-1', $aung, $thura)],
            'as both contractors\' worker' => [$this->asked($seri, 'EC-1', $aung), $this->asked($mega, 'EC-2', $aung)],
        ] as $how => $asked) {
            try {
                PaymentRequest::askForFomema($by, 'fomema', $asked);
                $this->fail("Asked for {$how}.");
            } catch (HttpException $e) {
                $this->assertSame(400, $e->getStatusCode());
            }
        }
        $this->assertSame(0, PaymentRequest::count());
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

    // ----- Green cards: staff pay CIDB, then claim it back -----

    /** A renewal of one worker with their green card processed and paid by staff, at $stage. */
    private function processed(Contractor $contractor, string $name, ?string $invoice = null, string $stage = 'gc_processed'): PermitRenewal
    {
        return $this->renewal($contractor, [$this->worker($contractor, $name)], $stage,
            ['proforma_invoice' => $invoice, 'gc_processed_at' => today()->subDay(), 'gc_processed_by' => 'Nurul Nadia', 'outcome' => 'renewed']);
    }

    /** @param  array<int, string>  $invoices  by renewal worker ID */
    private function claim(User $by, array $invoices, array $files = []): PaymentRequest
    {
        return PaymentRequest::claimGreenCards($by, 'plks', $invoices, $files)->sole();
    }

    private function workerId(PermitRenewal $renewal): int
    {
        return $renewal->workers->sole()->id;
    }

    public function test_staff_claim_back_the_green_cards_of_several_applications_and_only_finance_approve_it(): void
    {
        Storage::fake();
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $seri = $this->contractor('Seri Padu Bhd.');
        $going = $this->processed($mega, 'Aung Min', 'PFHQP26120000001');
        $ended = $this->processed($seri, 'Kyaw Zin', stage: 'completed');
        // Nothing to claim: the employer paid, or it came before SKIM kept green cards
        $this->renewal($mega, [$this->worker($mega, 'Thura Oo')], 'gc_processed', ['gc_by_employer' => true, 'gc_processed_at' => today()]);
        $this->renewal($mega, [$this->worker($mega, 'Zaw Lin')], 'jim_received', ['without_gc' => true]);
        $staff = $this->staff();
        $finance = $this->finance();

        $page = $this->newRequest($staff, ['type' => 'plks', 'for' => 'green_card'])->assertSee('RM 35.00 a worker')
            ->assertSee('Aung Min')->assertSee('Kyaw Zin')->assertDontSee('Thura Oo')->assertDontSee('Zaw Lin')
            ->call('submit')->assertHasErrors('ticks');
        $ticks = array_map(fn (array $claim) => [(string) $claim['workers']->sole()->id], $page->instance()->groups);
        $page->set('ticks', $ticks)
            // The second has no invoice of its own
            ->call('submit')->assertHasErrors(['invoiceNo' => 'Key in the proforma invoice no., here or on each application ticked.'])
            ->set('invoiceNo', ' PFHQP26120000002 ')
            ->set('incoming', [UploadedFile::fake()->create('macro.exe', 10)])->assertHasErrors('incoming.*')
            ->set('incoming', [UploadedFile::fake()->create('CIDB receipt.pdf', 120, 'application/pdf')])->assertSee('CIDB receipt.pdf')
            ->call('submit')->assertHasNoErrors();

        $request = PaymentRequest::sole();
        $this->assertSame(['70.00', '35.00', null, 'Nurul Nadia'], [$request->total_amount, $request->amount_per_worker, $request->contractor_id, $request->requested_by]);
        $this->assertSame(['Aung Min' => 'PFHQP26120000001', 'Kyaw Zin' => 'PFHQP26120000002'], $request->lines->pluck('proforma_invoice', 'name')->all());
        $this->assertSame(['CIDB receipt.pdf'], $request->files->pluck('file_name')->all());
        Storage::assertExists($request->files->sole()->path);
        $this->assertSame(['Chong Mei Ling'], $request->approvalRequest->steps->map(fn ($step) => $step->approver()?->name)->all());

        $this->approveAndPay($request, $finance);
        $this->assertSame('paid', $request->fresh()->status);
        foreach ([$going, $ended] as $renewal) {
            $this->assertSame("Payment request {$request->reference_no}: Paid back to Nurul Nadia.", $renewal->logs()->value('remarks'));
        }
        // The renewals go their own way: the temporary pass is next, and the one that ended stays so
        $this->assertSame(['gc_processed', 'completed'], [$going->fresh()->status, $ended->fresh()->status]);
        $this->newRequest($staff, ['type' => 'plks', 'for' => 'green_card'])->assertSee('No green card to claim back.');

        // A new fee is for new requests: this one keeps its own
        Setting::put(Setting::GREEN_CARD_FEE, 60);
        $this->newRequest($staff, ['type' => 'plks', 'for' => 'green_card'])->assertSee('RM 60.00 a worker');
        $this->assertSame('70.00', $request->fresh()->total_amount);
    }

    public function test_a_green_card_is_on_one_claim_unless_that_one_was_dropped(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $renewal = $this->processed($contractor, 'Aung Min', 'PFHQP26120000001');
        $staff = $this->staff();
        $id = $this->workerId($renewal);
        $claim = $this->claim($staff, [$id => 'PFHQP26120000009']);
        $toClaim = fn () => PermitRenewalWorker::greenCardsToClaim()->pluck('id')->all();

        $this->assertSame([], $toClaim());
        // The invoice it was claimed on is the one that counts
        $this->assertStringStartsWith('PFHQP26120000009 · Processed ', $renewal->workers()->sole()->greenCardDetail());
        try {
            $this->claim($staff, [$id => 'PFHQP26120000009']);
            $this->fail('Claimed twice.');
        } catch (HttpException $e) {
            $this->assertSame(400, $e->getStatusCode());
        }

        $claim->cancel($staff, 'Wrong invoice.');
        $this->assertSame([$id], $toClaim());
        $this->assertStringStartsWith('PFHQP26120000001 · Processed ', $renewal->workers()->sole()->greenCardDetail());
    }

    public function test_the_form_ticks_the_application_it_was_opened_from_and_a_search_keeps_those_ticked(): void
    {
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $seri = $this->contractor('Seri Padu Bhd.');
        $this->processed($mega, 'Aung Min');
        $this->processed($mega, 'Thura Oo');
        $ended = $this->processed($seri, 'Kyaw Zin', stage: 'completed');
        $shown = fn (Testable $page) => collect($page->instance()->shownClaims())->map(fn (array $claim) => $claim['workers']->sole()->name)->sort()->values()->all();

        $page = $this->newRequest($this->staff(), ['type' => 'plks', 'for' => 'green_card', 'renewal' => (string) $ended->id]);
        $this->assertSame([(string) $this->workerId($ended)], $page->instance()->picked());
        $this->assertSame(['Aung Min', 'Kyaw Zin', 'Thura Oo'], $shown($page));
        $this->assertSame(['Kyaw Zin', 'Thura Oo'], $shown($page->set('search', 'thura')));
        // The Lanjutan is only for renewals still open
        $page->set('purpose', 'lanjutan')->assertSet('renewalId', '');
    }

    public function test_receipts_are_added_until_the_claim_is_paid_and_deleted_by_who_uploaded_them_while_it_is_returned(): void
    {
        Storage::fake();
        $renewal = $this->processed($this->contractor('Mega Bina Sdn. Bhd.'), 'Aung Min', 'PFHQP26120000001');
        $staff = $this->staff();
        $finance = $this->finance();
        $request = $this->claim($staff, [$this->workerId($renewal) => 'PFHQP26120000001']);
        $page = fn (User $user) => Livewire::actingAs($user)->test(Show::class, ['paymentRequest' => $request->fresh()]);

        $page($staff)->assertSee('None uploaded.')->call('uploadFiles')->assertHasErrors('files')
            ->set('incoming', [UploadedFile::fake()->image('receipt.jpg')])->call('uploadFiles')->assertHasNoErrors()->assertSee('receipt.jpg');
        $file = $request->files()->sole();

        // The approver sees it with the request; staff who don't see the request can't open it
        $approval = $request->fresh()->approvalRequest;
        Livewire::actingAs($finance)->test(Notifications::class)->call('showRequest', $approval->id)->assertSee('receipt.jpg')
            ->call('downloadReceipt', $approval->id, $file->id)->assertFileDownloaded('receipt.jpg');
        $outsider = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['labour']]);
        Livewire::actingAs($outsider)->test(Notifications::class)->call('downloadReceipt', $approval->id, $file->id)->assertForbidden();
        $viewer = User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['renewal']]);
        $page($viewer)->call('downloadFile', $file->id)->assertFileDownloaded('receipt.jpg');
        $page($viewer)->call('uploadFiles')->assertForbidden();

        $page($staff)->call('confirmDeleteFile', $file->id)->assertForbidden();
        $this->assertNull($approval->returnForCorrection($finance, 'The receipt is not readable.'));
        $page($this->staff('Faizal Rahim'))->call('confirmDeleteFile', $file->id)->assertForbidden();
        $page($staff)->call('confirmDeleteFile', $file->id)->call('deleteFile')->assertHasNoErrors()->assertSee('None uploaded.');
        Storage::assertMissing($file->path);

        $this->assertNull($request->fresh()->sendForApproval($staff));
        $this->approveAndPay($request->fresh(), $finance);
        $page($staff)->call('uploadFiles')->assertForbidden();
    }

    public function test_workers_past_a_step_when_payments_were_brought_in_go_on_without_it(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $withJim = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min')], 'submitted');
        $back = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin')], 'jim_received');
        $approved = $this->renewal($contractor, [$this->worker($contractor, 'Thura Oo')], 'approved');

        // That migration, and those since that change the same tables
        $migrations = array_map(fn (string $name) => include database_path("migrations/{$name}.php"), [
            '2026_12_29_230007_open_payment_requests_to_plks_renewals',
            '2026_12_30_123138_claim_green_card_payments_back',
            '2026_12_30_125351_keep_the_contractors_receipt_on_each_worker_of_a_payment_request',
            '2026_12_30_141550_drop_the_clab_receipt_from_payment_request_workers',
        ]);
        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }
        foreach ($migrations as $migration) {
            $migration->up();
        }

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
        $fomema = PaymentRequest::askForFomema($by, 'fomema', [$this->asked($mega, 'OR-L-123456-1234', $this->worker($mega, 'Aung Min'))])->sole();
        $renewal = $this->renewal($seri, [$this->worker($seri, 'Kyaw Zin')], 'gc_processed', ['proforma_invoice' => 'PFHQP26120000001', 'gc_processed_at' => today()]);
        $greenCard = $this->claim($by, [$this->workerId($renewal) => 'PFHQP26120000001']);
        $this->assertNull($greenCard->approvalRequest->approve($by));
        $shown = fn (array $filters) => Livewire::actingAs($by)->withQueryParams($filters)->test(Index::class)->instance()->requests->pluck('id')->all();

        $this->assertSame([$greenCard->id, $fomema->id], $shown([]));
        $this->assertSame([$fomema->id], $shown(['for' => 'fomema']));
        $this->assertSame([], $shown(['type' => 'outsource']));
        $this->assertSame([$greenCard->id], $shown(['status' => 'approved']));
        $this->assertSame([$greenCard->id, $fomema->id], $shown(['status' => 'open']));
        $this->assertSame([$greenCard->id], $shown(['contractor' => (string) $seri->id]));
        foreach (['PFHQP26120000001' => $greenCard, $renewal->workorder_no => $greenCard, 'OR-L-123456-1234' => $fomema, 'Aung' => $fomema] as $search => $request) {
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
        $request = PaymentRequest::askForFomema($this->finance(), 'fomema', [$this->asked($contractor, 'EC-1', $this->worker($contractor, 'Aung Min'))])->sole();
        $viewer = User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['renewal']]);
        $outsider = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['labour']]);

        $this->actingAs($viewer)->get(route('payment-requests.index'))->assertOk()->assertSee($request->reference_no)->assertDontSee('New payment request');
        $this->get(route('payment-requests.create'))->assertForbidden();
        Livewire::actingAs($viewer)->test(Show::class, ['paymentRequest' => $request])->assertDontSee('Cancel request')->call('startCancel')->assertForbidden();
        $this->actingAs($outsider)->get(route('payment-requests.index'))->assertForbidden();
        $this->get(route('payment-requests.show', $request))->assertForbidden();
    }
}
