<?php

namespace Tests\Feature;

use App\Livewire\Finance\PaymentAdvices\Form;
use App\Livewire\Finance\PaymentAdvices\Index;
use App\Livewire\Finance\PaymentAdvices\Show;
use App\Livewire\Finance\Receipts\Form as ReceiptForm;
use App\Livewire\Finance\Receipts\Show as ReceiptShow;
use App\Livewire\GlobalSearch;
use App\Models\ActivityLog;
use App\Models\Contractor;
use App\Models\PaymentAdvice;
use App\Models\Receipt;
use App\Models\User;
use App\Support\Lists\PaymentAdviceList;
use App\Support\ReceiptFees;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** Finance: payment advices, from what a contractor is asked to pay to the receipt it is paid with. */
class PaymentAdviceTest extends TestCase
{
    use RefreshDatabase;

    /** @param  array<string, mixed>  $attributes */
    private function staff(array $attributes = []): User
    {
        return User::factory()->create(['role' => User::ROLE_STAFF, 'name' => 'Chong Mei Ling', 'modules' => ['finance'], ...$attributes]);
    }

    private function contractor(string $name = 'Bina Jaya Sdn. Bhd.', string $clabId = 'CLAB004901'): Contractor
    {
        return Contractor::create([
            'clab_id' => $clabId, 'registration_no' => 'R'.$clabId, 'name' => $name, 'ssm_no' => 'S'.$clabId, 'cidb_grade' => 'G5',
            'cidb_expires_at' => today()->addYears(2), 'state' => 'Johor', 'hq_city' => 'Johor Bahru', 'postcode' => '80000', 'address_line_1' => '12, Jalan Bina',
            'pic_name' => 'Encik Salleh', 'phone' => '012-345 6789', 'workers' => 12, 'status' => 'active', 'registered_at' => today()->subYears(3),
        ]);
    }

    /** New payment advice, filled in for a PLKS renewal of 3 workers from Myanmar, ready to issue. */
    private function renewalAdvice(User $user, Contractor $contractor): Testable
    {
        return Livewire::actingAs($user)->test(Form::class)
            ->set('paymentType', 'renewal_permit')->set('workersCount', '3')->set('country', 'Myanmar')->set('contractorId', (string) $contractor->id);
    }

    /** New receipt filled in from an advice, ready to issue. */
    private function receiptFrom(User $user, PaymentAdvice $advice): Testable
    {
        return Livewire::actingAs($user)->withQueryParams(['advice' => $advice->id])->test(ReceiptForm::class)->set('paidBy', 'online_transfer');
    }

    // ----- Issuing -----

    public function test_an_advice_asks_for_the_same_fees_as_the_receipt_and_takes_the_contractors_details(): void
    {
        $contractor = $this->contractor();

        $this->renewalAdvice($this->staff(), $contractor)
            ->assertSet('attention', 'Encik Salleh')->assertSet('phone', '+60123456789')->assertSee('7,792.70')
            ->call('submit')->assertHasNoErrors()->assertRedirect(route('finance.advices.show', PaymentAdvice::sole()));

        $advice = PaymentAdvice::sole();
        $this->assertSame(['P/EXT/000001', '7706.30', '86.40', '7792.70', 'waiting'], [$advice->advice_no, $advice->amount, $advice->sst, $advice->total, $advice->status()]);
        $this->assertSame([$contractor->id, 'Bina Jaya Sdn. Bhd.', 'Encik Salleh', '+60123456789', "12, Jalan Bina\n80000 Johor Bahru\nJohor", 3, 'Myanmar'],
            [$advice->contractor_id, $advice->issued_to, $advice->attention, $advice->phone, $advice->address, $advice->workers_count, $advice->country]);
    }

    public function test_the_number_runs_on_from_the_last_whatever_its_type(): void
    {
        PaymentAdvice::factory()->create(['number' => 38154]);

        Livewire::actingAs($this->staff())->test(Form::class)->set('paymentType', 'cancel_permit')->set('workersCount', '1')->set('country', 'Myanmar')
            ->set('contractorId', (string) $this->contractor()->id)->set('lines.jim_cancel_permit.amount', '99')->call('submit')->assertHasNoErrors();

        $this->assertTrue(PaymentAdvice::where('advice_no', 'P/CP/038155')->exists());
    }

    /** Finance, 30 Dec 2026. */
    public function test_the_name_on_an_advice_is_the_contractors_unless_another_is_keyed_in(): void
    {
        foreach (['' => 'Bina Jaya Sdn. Bhd.', 'Bina Jaya (Johor)' => 'Bina Jaya (Johor)'] as $keyedIn => $printed) {
            $contractor ??= $this->contractor();
            $this->renewalAdvice($this->staff(), $contractor)->set('issuedTo', $keyedIn)->call('submit')->assertHasNoErrors();
            $this->assertSame([$contractor->id, $printed], array_values(PaymentAdvice::latest('id')->first()->only(['contractor_id', 'issued_to'])));
        }

        // Its receipt is in the contractor's own name all the same
        $this->receiptFrom($this->staff(), PaymentAdvice::latest('id')->first())->call('submit')->assertHasNoErrors();
        $this->assertSame('Bina Jaya Sdn. Bhd.', Receipt::sole()->received_from);
    }

    public function test_an_older_advice_to_someone_who_is_no_contractor_can_still_be_corrected(): void
    {
        $advice = PaymentAdvice::factory()->asking(['transportation' => [200, 16]])->create(['payment_type' => 'others', 'issued_to' => 'Encik Azman']);
        $form = fn (): Testable => Livewire::actingAs($this->staff())->test(Form::class, ['advice' => $advice]);

        $form()->set('issuedTo', '')->call('submit')->assertHasErrors(['issuedTo' => 'required']);
        $form()->set('remarks', 'Checked')->call('submit')->assertHasNoErrors();
        $this->assertSame([null, 'Encik Azman', 'Checked'], array_values($advice->fresh()->only(['contractor_id', 'issued_to', 'remarks'])));
    }

    public function test_an_advice_without_a_contractor_or_fees_or_with_a_wrong_phone_is_not_issued(): void
    {
        Livewire::actingAs($this->staff())->test(Form::class)->set('paymentType', 'others')->set('phone', '12')->call('submit')
            ->assertHasErrors(['contractorId' => 'required', 'phone' => 'regex'])->assertHasNoErrors('issuedTo')->assertSee('Choose the contractor.')->assertSee('Key in the amount of at least one fee.');

        $this->assertSame(0, PaymentAdvice::count());
    }

    // ----- Changing and withdrawing -----

    public function test_an_advice_waiting_for_payment_is_corrected_but_keeps_its_number_and_type(): void
    {
        $advice = PaymentAdvice::factory()->asking(['renewal_admin' => [300, 24], 'jim_plks' => [60]])->create(['number' => 500, 'workers_count' => 1, 'country' => 'Nepal', 'sst_percent' => 6]);

        Livewire::actingAs($this->staff())->test(Form::class, ['advice' => $advice])
            ->call('removeLine', 'jim_plks')->set('lines.renewal_admin.amount', '500')->set('paymentType', 'others')
            ->call('submit')->assertHasNoErrors();

        // SST at the rate it was issued at
        $advice->refresh();
        $this->assertSame(['P/EXT/000500', 'renewal_permit', '500.00', '30.00', '530.00'], [$advice->advice_no, $advice->payment_type, $advice->amount, $advice->sst, $advice->total]);
        $entry = ActivityLog::where('subject_type', $advice->getMorphClass())->where('action', 'updated')->latest('id')->first();
        $this->assertSame(['finance', 'P/EXT/000500'], [$entry->module, $entry->subject_name]);
        $this->assertEquals(['Renewal permit: Admin fee' => ['300.00 + SST 24.00', '500.00 + SST 30.00'], 'JIM: PLKS' => ['60.00 + SST 0.00', null]], $entry->fields);
    }

    public function test_a_withdrawn_advice_keeps_its_number_and_reason_and_is_no_longer_to_be_paid(): void
    {
        $advice = PaymentAdvice::factory()->asking(['jim_plks' => [60]])->create(['number' => 500]);
        $staff = $this->staff();

        Livewire::actingAs($staff)->test(Show::class, ['advice' => $advice])
            ->call('withdraw')->assertHasErrors(['withdrawReason' => 'required'])
            ->set('withdrawReason', 'Not renewing')->call('withdraw')->assertHasNoErrors()
            ->assertSee('Withdrawn by Chong Mei Ling')->assertSee('Reason: Not renewing')->assertDontSee('Issue receipt');

        $this->assertSame(['P/EXT/000500', 'withdrawn'], [$advice->fresh()->advice_no, $advice->fresh()->status()]);
        $this->get(route('finance.advices.edit', $advice))->assertForbidden();
        $this->get(route('finance.advices.print', $advice))->assertSee('WITHDRAWN')->assertSee('do not pay');
        $this->get(route('finance.receipts.create', ['advice' => $advice->id]))->assertRedirect(route('finance.advices.show', $advice));
    }

    // ----- Paid -----

    public function test_a_receipt_issued_from_an_advice_takes_its_fees_and_marks_it_paid_until_the_receipt_is_cancelled(): void
    {
        $staff = $this->staff();
        $this->renewalAdvice($staff, $this->contractor())->call('submit')->assertHasNoErrors();
        $advice = PaymentAdvice::sole();

        $this->receiptFrom($staff, $advice)->assertSee('For payment advice P/EXT/000001')->call('submit')->assertHasNoErrors();

        $receipt = Receipt::sole();
        $this->assertSame([$advice->id, 'Bina Jaya Sdn. Bhd.', 'renewal_permit', $advice->contractor_id, 3, 'Myanmar', '7792.70'],
            [$receipt->payment_advice_id, $receipt->received_from, $receipt->payment_type, $receipt->contractor_id, $receipt->workers_count, $receipt->country, $receipt->total]);
        $this->assertSame($advice->lines->pluck('amount', 'fee')->all(), $receipt->lines->pluck('amount', 'fee')->all());
        $this->assertSame('paid', $advice->fresh()->status());
        Livewire::actingAs($staff)->test(Show::class, ['advice' => $advice->fresh()])->assertSee($receipt->receipt_no)->assertDontSee('Issue receipt')->assertDontSee('Withdraw');
        $this->get(route('finance.advices.edit', $advice))->assertForbidden();

        // Corrected, the receipt is still the advice's
        Livewire::actingAs($staff)->test(ReceiptForm::class, ['receipt' => $receipt])->set('remarks', 'Paid by CIMB')->call('submit')->assertHasNoErrors();
        $this->assertSame($advice->id, $receipt->fresh()->payment_advice_id);

        Livewire::actingAs($this->staff(['rank' => 'manager']))->test(ReceiptShow::class, ['receipt' => $receipt->fresh()])->assertSee('will wait for payment again')
            ->set('cancelReason', 'Wrong amount')->call('cancel')->assertHasNoErrors();
        $this->assertSame('waiting', $advice->fresh()->status());
    }

    public function test_an_advice_paid_or_withdrawn_while_a_form_was_open_gets_no_second_receipt(): void
    {
        $staff = $this->staff();
        $paid = PaymentAdvice::factory()->asking(['transit_fees' => [100, 8]])->create(['payment_type' => 'others']);
        $withdrawn = PaymentAdvice::factory()->asking(['transit_fees' => [100, 8]])->create(['payment_type' => 'others']);
        // To someone who is no contractor: their name comes from the advice
        $open = $this->receiptFrom($staff, $paid)->assertSet('payerIs', 'other')->assertSet('receivedFrom', $paid->issued_to);
        $openToo = $this->receiptFrom($staff, $withdrawn);
        $page = Livewire::actingAs($staff)->test(Show::class, ['advice' => $paid]);

        $receipt = Receipt::factory()->create(['payment_advice_id' => $paid->id]);
        $withdrawn->withdraw('Not needed', $staff);

        $open->call('submit', true)->assertHasErrors('adviceId')->assertSee("already has a receipt, {$receipt->receipt_no}");
        $openToo->call('submit', true)->assertHasErrors('adviceId')->assertSee('was withdrawn');
        $page->set('withdrawReason', 'Too late')->call('withdraw');
        $this->assertSame([1, 'paid'], [Receipt::count(), $paid->fresh()->status()]);
    }

    public function test_a_new_receipt_offers_the_contractors_waiting_advices_and_drops_one_when_the_contractor_changes(): void
    {
        [$contractor, $other] = [$this->contractor(), $this->contractor('Lain Sdn. Bhd.', 'CLAB004902')];
        $advice = PaymentAdvice::factory()->asking(['jim_plks' => [180]])->create(['number' => 10, 'contractor_id' => $contractor->id, 'workers_count' => 3, 'country' => 'Nepal']);
        PaymentAdvice::factory()->withdrawn()->create(['number' => 11, 'contractor_id' => $contractor->id]);

        $form = Livewire::actingAs($this->staff())->test(ReceiptForm::class)->set('contractorId', (string) $other->id)->assertDontSee('P/EXT/000010')
            ->set('contractorId', (string) $contractor->id)->assertSee('P/EXT/000010')->assertDontSee('P/EXT/000011')
            ->call('useAdvice', $advice->id)->assertSet('adviceId', $advice->id)->assertSet('paymentType', 'renewal_permit')->assertSet('lines.jim_plks.amount', '180.00');

        // At today's rate, so it follows the workers when fewer are paid for
        $form->set('workersCount', '2')->assertSet('lines.jim_plks.amount', '120.00');
        $form->set('contractorId', (string) $other->id)->assertSet('adviceId', null);
    }

    public function test_a_receipt_has_todays_sst_when_the_rate_changed_after_the_advice(): void
    {
        $advice = PaymentAdvice::factory()->asking(['transportation' => [200, 16]])->create(['payment_type' => 'others', 'contractor_id' => $this->contractor()->id]);
        ReceiptFees::setRates(['sst_percent' => 10]);

        $this->receiptFrom($this->staff(), $advice)->call('submit')->assertHasNoErrors();

        $this->assertSame(['10.00', '20.00', '220.00'], array_values(Receipt::sole()->only(['sst_percent', 'sst', 'total'])));
    }

    // ----- Printed, listed and who may -----

    public function test_the_printed_advice_has_each_fee_the_total_and_how_to_pay(): void
    {
        $this->renewalAdvice($this->staff(), $this->contractor())->set('remarks', 'Batch 7')->call('submit')->assertHasNoErrors();

        $this->get(route('finance.advices.print', PaymentAdvice::sole()))->assertOk()->assertSeeInOrder([
            'PAYMENT ADVICE', 'Bina Jaya Sdn. Bhd.', 'Encik Salleh', 'P/EXT/000001', 'Renewal Permit', '3 (Myanmar)',
            'CLAB', 'Admin fee (renewal)', '300.00', '900.00', 'Green card', '60.00', '180.00', 'Immigration (JIM)', 'PLKS', 'Processing fee', 'Levy (normal)', '1,850.00', '5,550.00',
            'Insurance', 'Insurance Guarantee (IG)', 'Group premium', '64.00', 'Hospital insurance (FWHS)', 'Group premium', '398.80',
            'Total before service tax', '7,706.30', "Service tax 8% on CLAB's fees (RM 1,080.00)", '86.40', 'Total to pay (RM)', '7,792.70',
            'Ringgit Malaysia seven thousand, seven hundred and ninety-two and cents seventy only', 'Batch 7',
            'How to pay', 'RM 7,792.70', 'CONSTRUCTION LABOUR EXCHANGE CENTRE BERHAD', '8600055032', 'P/EXT/000001', 'After you pay',
            'Please email your proof of payment to', 'fin_payment@clab.com.my', 'once payment has been made.',
            'An official receipt will be issued upon confirmation of payment and receipt of all required documents.', 'Chong Mei Ling',
        ])->assertDontSee('WITHDRAWN')->assertDontSee('Pay the total to CLAB');
        $this->assertSame(['viewed', 'P/EXT/000001'], array_values(ActivityLog::latest('id')->first()->only(['action', 'subject_name'])));
    }

    public function test_the_printed_advice_lists_clabs_own_fees_together_before_those_it_collects_for_others(): void
    {
        $advice = PaymentAdvice::factory()->create(['payment_type' => 'vdr_outsource', 'workers_count' => 2, 'country' => 'Bangladesh']);
        foreach (['fomema_medical', 'salary_deposit', 'fomema_processing', 'jim_fees', 'transit_fees', 'renewal_green_card', 'contractor_renewal_1', 'insurance_ig'] as $fee) {
            $advice->lines()->create(['fee' => $fee, 'amount' => 100, 'sst' => 0]);
        }

        $rows = collect($advice->printedRows())->mapWithKeys(fn (array $group): array => [$group['for'] => array_column($group['fees'], 'unit', 'label')])->all();

        $this->assertSame([
            'CLAB' => ['FOMEMA processing fees' => '50.00', 'Green card' => '50.00', 'Contractor renewal (1 year)' => '50.00', 'Transit centre' => '50.00'],
            'Immigration (JIM)' => ['Processing fee' => '50.00'],
            'FOMEMA' => ['Medical' => '50.00'],
            'Insurance' => ['Insurance Guarantee (IG)' => null],
            'Others' => ['Salary deposit' => '50.00'],
        ], $rows);
    }

    public function test_an_advice_with_no_service_tax_says_so(): void
    {
        $advice = PaymentAdvice::factory()->asking(['jim_cancel_permit' => [500]])->create(['payment_type' => 'cancel_permit', 'workers_count' => 1, 'country' => 'Nepal']);

        $this->actingAs($this->staff())->get(route('finance.advices.print', $advice))
            ->assertSeeInOrder(['Service tax 8% (not charged on these fees)', '0.00', 'Ringgit Malaysia five hundred only']);
    }

    public function test_the_list_filters_by_status_and_adds_up_what_waits_and_what_was_paid(): void
    {
        $this->travelTo('2026-12-24 10:00');
        $late = PaymentAdvice::factory()->create(['number' => 1, 'issued_on' => '2026-11-23', 'total' => 1000, 'created_by_name' => 'Imran Rosli']);
        $waiting = PaymentAdvice::factory()->create(['number' => 2, 'issued_on' => '2026-11-24', 'total' => 250.50]);
        $paid = PaymentAdvice::factory()->create(['number' => 3, 'issued_on' => '2026-12-01', 'issued_to' => 'Encik Azman', 'total' => 400]);
        $receipt = Receipt::factory()->create(['payment_advice_id' => $paid->id, 'received_on' => '2026-12-02', 'total' => 400]);
        Receipt::factory()->create(['received_on' => '2026-12-02', 'total' => 77]);
        $withdrawn = PaymentAdvice::factory()->withdrawn()->create(['number' => 4, 'issued_on' => '2026-12-03', 'total' => 999]);

        $page = Livewire::actingAs($this->staff())->test(Index::class)->assertSeeInOrder([$withdrawn->advice_no, $paid->advice_no, $receipt->receipt_no, $waiting->advice_no, $late->advice_no, 'Imran Rosli']);

        $this->assertSame([
            'waiting' => ['count' => 2, 'total' => 1250.5], 'late' => ['count' => 1, 'total' => 1000.0], 'issued' => ['count' => 1, 'total' => 400.0], 'paid' => ['count' => 1, 'total' => 400.0],
        ], $page->instance()->stats);
        $page->set('status', 'waiting')->assertSee($late->advice_no)->assertSee($waiting->advice_no)->assertDontSee($paid->advice_no)->assertDontSee($withdrawn->advice_no);
        $page->set('to', '2026-11-23')->assertSee($late->advice_no)->assertDontSee($waiting->advice_no);
        $page->call('clearFilters')->set('status', 'paid')->assertSee($paid->advice_no)->assertDontSee($waiting->advice_no)->assertDontSee($withdrawn->advice_no);
        $page->call('clearFilters')->set('search', $receipt->receipt_no)->assertSee($paid->advice_no)->assertDontSee($late->advice_no);
        $this->assertSame(['1 payment advice', '2 payment advices'], [PaymentAdviceList::counted(1), PaymentAdviceList::counted(2)]);
        $this->assertSame([$receipt->receipt_no, '2026-12-02', 'Paid', '400.00'], array_map(fn (string $column) => PaymentAdviceList::value($paid->fresh(), $column), ['receipt_no', 'paid_on', 'status', 'total']));
    }

    public function test_advices_are_for_those_given_finance_and_view_only_staff_change_nothing(): void
    {
        $advice = PaymentAdvice::factory()->asking(['jim_plks' => [60]])->create(['workers_count' => 1, 'country' => 'Nepal']);
        $pages = ['finance.advices.index' => [], 'finance.advices.show' => $advice, 'finance.advices.print' => $advice];
        $changes = ['finance.advices.create' => [], 'finance.advices.edit' => $advice];

        $other = $this->staff(['modules' => ['labour']]);
        foreach ($pages + $changes as $route => $parameters) {
            $this->actingAs($other)->get(route($route, $parameters))->assertForbidden();
        }

        $viewOnly = $this->staff(['view_only_modules' => ['finance']]);
        foreach ($pages as $route => $parameters) {
            $this->actingAs($viewOnly)->get(route($route, $parameters))->assertOk()->assertDontSee('New payment advice')->assertDontSee('Issue receipt')->assertDontSee('startWithdraw')->assertDontSee('action=withdraw');
        }
        foreach ($changes as $route => $parameters) {
            $this->actingAs($viewOnly)->get(route($route, $parameters))->assertForbidden();
        }
        Livewire::actingAs($viewOnly)->test(Show::class, ['advice' => $advice])->call('withdraw')->assertForbidden();

        foreach ($changes as $route => $parameters) {
            $this->actingAs($this->staff())->get(route($route, $parameters))->assertOk();
        }
    }

    public function test_an_advice_is_found_by_its_number_only_by_those_who_open_finance(): void
    {
        $advice = PaymentAdvice::factory()->create(['number' => 38155]);

        Livewire::actingAs($this->staff())->test(GlobalSearch::class)->set('query', '38155')->assertSee('P/EXT/038155');
        Livewire::actingAs($this->staff(['modules' => ['labour']]))->test(GlobalSearch::class)->set('query', '38155')->assertDontSee($advice->issued_to);
    }
}
