<?php

namespace Tests\Feature;

use App\Jobs\ExportList;
use App\Livewire\Configuration\CountryFees;
use App\Livewire\Configuration\ReceiptFees as ReceiptFeesSection;
use App\Livewire\Finance\Dashboard;
use App\Livewire\Finance\Receipts\Form;
use App\Livewire\Finance\Receipts\Index;
use App\Livewire\Finance\Receipts\Show;
use App\Livewire\GlobalSearch;
use App\Models\ActivityLog;
use App\Models\Contractor;
use App\Models\ListOption;
use App\Models\PermitRenewal;
use App\Models\Receipt;
use App\Models\User;
use App\Support\ReceiptFees;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Finance: official receipts, their fees and numbers, and the figures made from them. */
class FinanceTest extends TestCase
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
            'pic_name' => 'PIC', 'phone' => '012', 'workers' => 12, 'status' => 'active', 'registered_at' => today()->subYears(3),
        ]);
    }

    /** New receipt, filled in for a PLKS renewal of 3 workers from Myanmar, ready to issue. */
    private function renewalReceipt(User $user, Contractor $contractor): Testable
    {
        return Livewire::actingAs($user)->test(Form::class)
            ->set('paymentType', 'renewal_permit')->set('workersCount', '3')->set('country', 'Myanmar')
            ->set('contractorId', (string) $contractor->id)->set('paidBy', 'online_transfer')->set('paymentRef', 'IBG 2026/77');
    }

    /** New receipt for other charges of RM 180, from a company that is no contractor, ready to issue. */
    private function plainReceipt(User $user): Testable
    {
        return Livewire::actingAs($user)->test(Form::class)
            ->set('paymentType', 'others')->set('payerIs', 'other')->set('receivedFrom', 'Azman Trading')->set('payerTin', 'c2088 005')->set('payerRoc', '202001012345')->set('paidBy', 'cdm')
            ->set('lines.other_charges.amount', '180')->set('remarks', 'Late collection');
    }

    // ----- Issuing -----

    /** Legacy's own receipt for 3 Myanmar workers, as on its printout: the service tax is CLAB's, without the insurer's. */
    public function test_a_renewals_fees_and_sst_come_to_what_legacy_charges(): void
    {
        $contractor = $this->contractor();
        $user = $this->staff();

        $this->renewalReceipt($user, $contractor)
            ->assertSee('7,792.70')
            ->call('submit')->assertHasNoErrors()->assertRedirect(route('finance.receipts.show', Receipt::sole()));

        $receipt = Receipt::sole();
        $this->assertSame(['7706.30', '86.40', '7792.70'], [$receipt->amount, $receipt->sst, $receipt->total]);
        $this->assertSame(['Renewal permit', 'JIM', 'Insurance'], array_column($receipt->linesByPayee(), 'payee'));
        $this->assertSame(['OR000001-KL', $contractor->id, 3, 'Myanmar', $user->id, 'Chong Mei Ling'],
            [$receipt->receipt_no, $receipt->contractor_id, $receipt->workers_count, $receipt->country, $receipt->created_by_id, $receipt->created_by_name]);
    }

    /** Finance, 30 Dec 2026: nothing to key in but the contractor. */
    public function test_a_receipt_has_the_contractors_name_and_address(): void
    {
        $user = $this->staff();
        $contractor = $this->contractor();

        $this->renewalReceipt($user, $contractor)->call('submit')->assertHasNoErrors();
        $receipt = Receipt::sole();
        $this->assertSame(['Bina Jaya Sdn. Bhd.', "12, Jalan Bina\n80000 Johor Bahru\nJohor"], [$receipt->received_from, $receipt->address]);

        // Corrected to another contractor, it follows it: the name was the contractor's own
        $other = $this->contractor('Lain Sdn. Bhd.', 'CLAB004902');
        $edit = fn (): Testable => Livewire::actingAs($user)->test(Form::class, ['receipt' => $receipt->fresh()]);
        $edit()->assertDontSee('Received from')->set('contractorId', (string) $other->id)->call('submit')->assertHasNoErrors();
        $this->assertSame([$other->id, 'Lain Sdn. Bhd.'], [$receipt->fresh()->contractor_id, $receipt->fresh()->received_from]);

        // One from before, that someone else paid: it keeps their name, without the contractor's address, until it is another contractor's
        $receipt->update(['received_from' => 'Encik Azman', 'address' => null]);
        $edit()->assertSee('keeps the name it was issued to: Encik Azman')->set('remarks', 'Checked')->call('submit')->assertHasNoErrors();
        $this->assertSame([$other->id, 'Encik Azman', null], array_values($receipt->fresh()->only(['contractor_id', 'received_from', 'address'])));
        $edit()->set('contractorId', (string) $contractor->id)->call('submit')->assertHasNoErrors();
        $this->assertSame('Bina Jaya Sdn. Bhd.', $receipt->fresh()->received_from);
    }

    /** SKIM has no record of them, so their TIN and ROC are keyed in and kept on the receipt (the user, 28 Dec 2026). */
    public function test_a_payer_who_is_no_contractor_is_kept_with_their_tin_and_roc(): void
    {
        $user = $this->staff();
        $this->plainReceipt($user)->call('submit')->assertHasNoErrors();

        $receipt = Receipt::sole();
        $this->assertSame([null, 'Azman Trading', 'C2088 005', '202001012345'], array_values($receipt->only(['contractor_id', 'received_from', 'payer_tin', 'payer_roc'])));
        $this->get(route('finance.receipts.show', $receipt))->assertSeeInOrder(['Azman Trading', 'C2088 005', '202001012345']);
        $this->get(route('finance.receipts.print', $receipt))->assertSeeInOrder(['Azman Trading', 'ROC No.', '202001012345', 'TIN', 'C2088 005']);
        Livewire::actingAs($user)->test(Index::class)->set('search', '202001012345')->assertSee($receipt->receipt_no)->set('search', '202001099999')->assertDontSee($receipt->receipt_no);

        // It was a contractor after all: the numbers go, as its record has its own
        Livewire::actingAs($user)->test(Form::class, ['receipt' => $receipt])->assertSet('payerIs', 'other')->assertSet('payerTin', 'C2088 005')
            ->set('payerIs', 'contractor')->call('submit')->assertHasErrors(['contractorId' => 'required'])
            ->set('contractorId', (string) $this->contractor()->id)->call('submit')->assertHasNoErrors();
        $this->assertSame(['Bina Jaya Sdn. Bhd.', null, null], array_values($receipt->fresh()->only(['received_from', 'payer_tin', 'payer_roc'])));
        $this->get(route('finance.receipts.print', $receipt))->assertDontSee('ROC No.');
    }

    /** Finance, 30 Dec 2026. */
    public function test_a_payer_who_is_no_contractor_may_have_no_tin_or_roc(): void
    {
        $this->plainReceipt($this->staff())->set('payerTin', ' ')->set('payerRoc', '')->call('submit')->assertHasNoErrors();

        $receipt = Receipt::sole();
        $this->assertSame(['Azman Trading', null, null], array_values($receipt->only(['received_from', 'payer_tin', 'payer_roc'])));
        $this->get(route('finance.receipts.print', $receipt))->assertDontSee('ROC No.');
    }

    public function test_payers_who_are_no_contractor_are_told_apart_by_name(): void
    {
        $user = $this->staff();
        $this->plainReceipt($user)->call('submit')->assertHasNoErrors();

        $this->plainReceipt($user)->set('receivedFrom', 'Rohana Enterprise')->call('submit')->assertDontSee('Azman Trading')->assertRedirect();
        $this->plainReceipt($user)->call('submit')->assertNoRedirect()->assertSee('Azman Trading');
        $this->assertSame(2, Receipt::count());
    }

    // ----- What Finance asked for (28 Dec 2026) -----

    /** @param  array<string, string>  $only  the fees one has and the other doesn't, for a worker from Nepal */
    #[DataProvider('vdrTypes')]
    public function test_the_two_vdr_types_share_clabs_fees_but_for_the_admin_fee_and_salary_deposit(string $type, array $only): void
    {
        $form = Livewire::actingAs($this->staff())->test(Form::class)->set('paymentType', $type)->set('workersCount', '1')->set('country', 'Nepal');

        $amounts = array_map(fn (array $line): string => $line['amount'], $form->get('lines'));
        $this->assertSame($only, array_intersect_key($amounts, ['quota_admin' => 0, 'clab_admin' => 0, 'salary_deposit' => 0]));
        $this->assertSame([array_key_first($only), 'transportation', 'clab_transit_centre', 'fomema_processing', 'clab_green_card'], $form->instance()->lineGroups()['CLAB (with SST)']);
        $this->assertArrayNotHasKey('jim_levy', $amounts);
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    public static function vdrTypes(): array
    {
        return [
            'Outsource' => ['vdr_outsource', ['quota_admin' => '200.00', 'salary_deposit' => '1700.00']],
            'Case-to-Case' => ['vdr_case', ['clab_admin' => '300.00']],
        ];
    }

    public function test_the_levy_of_a_renewal_is_normal_or_year_11_and_its_admin_fee_goes_with_it(): void
    {
        $fees = fn (Testable $form): array => array_values(array_intersect(array_keys($form->get('lines')), ['renewal_admin', 'jim_levy', 'renewal_admin_year_11', 'jim_levy_year_11']));

        $form = $this->renewalReceipt($this->staff(), $this->contractor())->assertSet('levy', 'normal')->set('levy', 'year_11');
        $this->assertSame(['renewal_admin_year_11', 'jim_levy_year_11'], $fees($form));
        $this->assertSame('18000.00', $form->get('lines')['jim_levy_year_11']['amount']);

        // Without an admin fee, as for the special quota, the levy changes alone. With both levies it is neither
        $form->call('removeLine', 'renewal_admin_year_11')->set('levy', 'normal');
        $this->assertSame(['jim_levy'], $fees($form));
        $form->set('addFee', 'jim_levy_year_11')->assertSet('levy', null);
    }

    public function test_special_pass_and_compound_are_on_a_renewal_receipt_only_when_keyed_in(): void
    {
        $user = $this->staff();
        $contractor = $this->contractor();

        // Left empty, or taken away
        $this->renewalReceipt($user, $contractor)->assertSee('Leave it empty if it')->call('removeLine', 'jim_compound')->call('submit')->assertHasNoErrors();
        $this->assertSame([], Receipt::sole()->lines->pluck('fee')->intersect(['jim_special_pass', 'jim_compound'])->all());

        $this->renewalReceipt($user, $contractor)->call('useSuggested', 'jim_special_pass')->set('lines.jim_compound.amount', '500')->call('submit', true)->assertHasNoErrors();
        $receipt = Receipt::latest('id')->first();
        $this->assertSame(['jim_compound' => '500.00', 'jim_special_pass' => '60.00'], $receipt->lines->pluck('amount', 'fee')->only(['jim_special_pass', 'jim_compound'])->sortKeys()->all());
        $this->assertSame('8352.70', $receipt->total);
    }

    /** Finance, 30 Dec 2026: the amount is keyed in once, and what it is for goes in the remarks. */
    public function test_others_has_an_amount_with_sst_and_one_without_and_nothing_else_to_key_in(): void
    {
        $form = $this->plainReceipt($this->staff())->assertSeeInOrder(['Others (SST)', 'Other fees', 'Others (no SST)', 'Other charges'])->assertDontSeeHtml('.description"');
        $form->set('lines.other_charges.amount', '')->call('submit')->assertHasErrors('lines')->assertSee('Key in the amount of at least one fee.');

        $form->set('lines.other_fees.amount', '100')->assertSet('lines.other_fees.sst', '8.00')->call('submit')->assertHasNoErrors();
        $this->assertSame(['other_fees' => '100.00', 'total' => '108.00'], Receipt::sole()->lines->pluck('amount', 'fee')->all() + ['total' => Receipt::sole()->total]);
    }

    public function test_what_a_fee_was_said_to_be_for_can_be_taken_off_an_older_receipt(): void
    {
        $receipt = Receipt::factory()->paying(['other_charges' => [2828.36]])->create();
        $receipt->lines()->update(['description' => '2828.36']);

        Livewire::actingAs($this->staff())->test(Form::class, ['receipt' => $receipt])->assertSeeHtml('lines.other_charges.description')
            ->set('lines.other_charges.description', '')->call('submit')->assertHasNoErrors();

        $this->assertSame(['OTHER CHARGES', '2828.36'], [$receipt->fresh()->lines->sole()->printed(), $receipt->fresh()->total]);
    }

    public function test_payment_types_no_longer_used_are_kept_only_by_the_receipts_that_have_them(): void
    {
        $this->assertSame([], array_intersect(['transit_centre', 'local_worker', 'clab_fee'], array_keys(Livewire::actingAs($this->staff())->test(Form::class)->instance()->paymentTypes())));

        $receipt = Receipt::factory()->paying(['transit_fees' => [100, 8]])->create(['payment_type' => 'transit_centre', 'contractor_id' => $this->contractor()->id, 'workers_count' => 1]);
        Livewire::actingAs($this->staff())->test(Form::class, ['receipt' => $receipt])->set('remarks', 'Checked')->call('submit')->assertHasNoErrors();
        $this->assertSame(['transit_centre', 'Checked'], array_values($receipt->fresh()->only(['payment_type', 'remarks'])));
    }

    public function test_the_next_receipt_no_runs_on_from_the_last_whatever_its_region(): void
    {
        Receipt::factory()->create(['number' => 110802, 'region' => 'JB']);
        Receipt::factory()->create(['number' => 90000]);

        $this->plainReceipt($this->staff())->call('submit')->assertHasNoErrors();

        $this->assertTrue(Receipt::where('receipt_no', 'OR110803-KL')->exists());
    }

    public function test_an_amount_keyed_over_is_kept_and_its_sst_follows_while_the_others_follow_the_workers(): void
    {
        $form = $this->renewalReceipt($this->staff(), $this->contractor())
            ->set('lines.renewal_admin.amount', '600')->assertSet('lines.renewal_admin.sst', '48.00')
            ->set('workersCount', '2')
            ->assertSet('lines.renewal_admin.amount', '600')->assertSet('lines.jim_plks.amount', '120.00');

        // The usual amount for 2 workers is 600: nothing to go back to. For 4 it is 1,200
        $form->assertDontSee('Usually 600.00')->set('workersCount', '4')->assertSee('Usually 1,200.00')
            ->call('useSuggested', 'renewal_admin')->assertSet('lines.renewal_admin.amount', '1200.00')->assertSet('lines.renewal_admin.sst', '96.00');
    }

    public function test_another_payment_type_brings_its_own_fees_and_keeps_the_ones_keyed_in(): void
    {
        $form = $this->renewalReceipt($this->staff(), $this->contractor())->set('lines.jim_plks.amount', '99')->set('paymentType', 'cancel_permit');

        $this->assertSame(['jim_plks' => '99', 'jim_cancel_permit' => '2250.00'], array_map(fn (array $line): string => $line['amount'], $form->get('lines')));
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('incompleteReceipts')]
    public function test_a_receipt_with_something_missing_or_wrong_is_not_issued(array $changes, string $field, string $message): void
    {
        $form = $this->plainReceipt($this->staff());
        foreach ($changes as $property => $value) {
            $form->set($property, $value);
        }

        $form->call('submit')->assertHasErrors($field)->assertSee($message);
        $this->assertSame(0, Receipt::count());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: string}> */
    public static function incompleteReceipts(): array
    {
        return [
            'no contractor' => [['payerIs' => 'contractor'], 'contractorId', 'Choose the contractor, or “Not a CLAB contractor”.'],
            'no company name' => [['receivedFrom' => ''], 'receivedFrom', 'The company name field is required.'],
            'no fees' => [['lines' => []], 'lines', 'Add at least one fee.'],
            'a fee with no amount' => [['addFee' => 'transportation'], 'lines.transportation.amount', 'Key in the amount, or remove this fee.'],
            'a part of a cent' => [['lines.other_charges.amount' => '1.005'], 'lines.other_charges.amount', 'decimal places'],
            'a type for workers, without how many' => [['paymentType' => 'transfer_endorsement'], 'workersCount', 'The number of workers field is required.'],
            'a type no longer used' => [['paymentType' => 'transit_centre'], 'paymentType', 'The selected payment type is invalid.'],
            'a type by nationality, without the country' => [['paymentType' => 'cancel_permit', 'workersCount' => '1', 'lines.jim_cancel_permit.amount' => '750'], 'country', 'The country field is required.'],
            'a cheque without its no.' => [['paidBy' => 'cheque'], 'paymentRef', 'The cheque / bank draft no. field is required.'],
            'a date to come' => [['receivedOn' => '2999-01-01'], 'receivedOn', 'The receipt date can\'t be in the future.'],
            'a discount over the fees' => [['discount' => '180.01', 'discountReason' => 'Goodwill'], 'discount', 'The discount can\'t be more than the fees.'],
            'a discount without a reason' => [['discount' => '10'], 'discountReason', 'Say why there is a discount.'],
        ];
    }

    public function test_a_discount_comes_off_the_total(): void
    {
        $this->plainReceipt($this->staff())->set('discount', '30.50')->set('discountReason', 'Goodwill')->call('submit')->assertHasNoErrors();

        $receipt = Receipt::sole();
        $this->assertSame(['180.00', '30.50', 'Goodwill', '149.50'], [$receipt->amount, $receipt->discount, $receipt->discount_reason, $receipt->total]);
    }

    public function test_a_receipt_like_one_already_issued_is_asked_about_first(): void
    {
        $user = $this->staff();
        $contractor = $this->contractor();
        $first = Receipt::factory()->create([
            'contractor_id' => $contractor->id, 'payment_type' => 'renewal_permit', 'total' => 7792.70, 'received_on' => today()->subDays(7), 'payment_ref' => 'IBG 1',
        ]);

        $form = $this->renewalReceipt($user, $contractor)->call('submit')->assertNoRedirect()->assertSee('Already issued?')->assertSee($first->receipt_no);
        $this->assertSame(1, Receipt::count());

        $form->call('submit', true)->assertRedirect();
        $this->assertSame(2, Receipt::count());
    }

    public function test_what_makes_a_receipt_look_like_one_already_issued(): void
    {
        $contractor = $this->contractor();
        $new = ['contractor_id' => $contractor->id, 'received_from' => 'Bina Jaya', 'payment_type' => 'fomema', 'received_on' => '2026-12-20', 'payment_ref' => 'IBG 77', 'total' => '243.56'];
        $like = ['contractor_id' => $contractor->id, 'payment_type' => 'fomema', 'received_on' => '2026-12-13', 'total' => 243.56];

        $sameWeek = Receipt::factory()->create($like);
        $sameReference = Receipt::factory()->create(['payment_ref' => 'IBG 77', 'received_on' => '2026-01-01']);
        Receipt::factory()->create(['received_on' => '2026-12-12'] + $like);
        Receipt::factory()->create(['total' => 243.55] + $like);
        Receipt::factory()->create(['payment_type' => 'sicw'] + $like);
        Receipt::factory()->create(['contractor_id' => null] + $like);
        Receipt::factory()->cancelled()->create($like);

        $this->assertSame([$sameWeek->id, $sameReference->id], Receipt::lookingLike($new)->pluck('id')->all());
    }

    // ----- Correcting and cancelling -----

    public function test_correcting_a_receipt_keeps_its_number_and_logs_each_fee_changed(): void
    {
        $receipt = Receipt::factory()->paying(['sicw_admin' => [50, 4], 'sicw_class' => [40], 'sicw_green_card' => [35]])
            ->create(['number' => 500, 'payment_type' => 'sicw', 'workers_count' => 1, 'contractor_id' => $this->contractor()->id]);

        Livewire::actingAs($this->staff())->test(Form::class, ['receipt' => $receipt])
            ->assertSet('lines.sicw_admin.amount', '50.00')
            ->set('lines.sicw_admin.amount', '100')->call('removeLine', 'sicw_green_card')
            ->call('submit')->assertHasNoErrors()->assertRedirect(route('finance.receipts.show', $receipt));

        $receipt->refresh();
        $this->assertSame(['OR000500-KL', 'KL', '140.00', '8.00', '148.00'], [$receipt->receipt_no, $receipt->region, $receipt->amount, $receipt->sst, $receipt->total]);
        $this->assertSame(['sicw_admin', 'sicw_class'], $receipt->lines()->orderBy('id')->pluck('fee')->all());

        $entry = ActivityLog::where('subject_type', $receipt->getMorphClass())->where('action', 'updated')->latest('id')->first();
        $this->assertSame(['finance', 'OR000500-KL'], [$entry->module, $entry->subject_name]);
        $this->assertSame([
            'Others (SST): SICW admin fee' => ['50.00 + SST 4.00', '100.00 + SST 8.00'],
            'Others (no SST): SICW green card' => ['35.00 + SST 0.00', null],
        ], $entry->fields);
    }

    public function test_a_cancelled_receipt_keeps_its_number_and_reason_and_cannot_be_changed(): void
    {
        $receipt = Receipt::factory()->paying(['transit_fees' => [100, 8]])->create(['number' => 500]);

        $page = Livewire::actingAs($this->staff(['rank' => 'manager']))->test(Show::class, ['receipt' => $receipt])
            ->call('cancel')->assertHasErrors(['cancelReason' => 'required'])
            ->set('cancelReason', 'Issued twice')->call('cancel')->assertHasNoErrors()
            ->assertSee('Cancelled by Chong Mei Ling')->assertSee('Reason: Issued twice')->assertDontSee('Edit');

        // Cancelled again, from a page still open: the first reason stands
        $page->set('cancelReason', 'Something else')->call('cancel');
        $receipt->refresh();
        $this->assertSame(['OR000500-KL', 'Issued twice', 'Chong Mei Ling', '108.00'], [$receipt->receipt_no, $receipt->cancel_reason, $receipt->cancelled_by, $receipt->total]);

        $this->get(route('finance.receipts.edit', $receipt))->assertForbidden();
    }

    public function test_a_correction_sent_after_the_receipt_was_cancelled_is_refused(): void
    {
        $receipt = Receipt::factory()->paying(['transit_fees' => [100, 8]])->create(['contractor_id' => $this->contractor()->id]);
        $form = Livewire::actingAs($this->staff())->test(Form::class, ['receipt' => $receipt])->set('remarks', 'Someone else paid');
        $receipt->cancel('Issued twice', $this->staff());

        $form->call('submit')->assertForbidden();
        $this->assertNull($receipt->fresh()->remarks);
    }

    // ----- Who may -----

    /** Finance, 30 Dec 2026: everyone in Finance corrects a receipt, only the Finance Manager cancels one. */
    #[DataProvider('whoCancels')]
    public function test_only_the_finance_manager_cancels_a_receipt(array $user, bool $cancels): void
    {
        $receipt = Receipt::factory()->paying(['transportation' => [200, 16]])->create();
        $this->actingAs($this->staff($user))->get(route('finance.receipts.edit', $receipt))->assertStatus(isset($user['view_only_modules']) ? 403 : 200);

        $list = Livewire::test(Index::class);
        $page = Livewire::withQueryParams(['action' => 'cancel'])->test(Show::class, ['receipt' => $receipt]);
        if ($cancels) {
            $list->assertSeeHtml('action=cancel');
            $page->assertSee('Cancel receipt')->set('cancelReason', 'Issued twice')->call('cancel')->assertHasNoErrors();
        } else {
            $list->assertDontSeeHtml('action=cancel');
            $page->assertDontSee('Cancel receipt')->call('cancel')->assertForbidden();
        }
        $this->assertSame($cancels, $receipt->fresh()->isCancelled());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: bool}> */
    public static function whoCancels(): array
    {
        return [
            'staff' => [[], false],
            'an executive' => [['rank' => 'executive'], false],
            'a General Manager' => [['rank' => 'general_manager', 'role' => User::ROLE_MANAGEMENT], false],
            'the Finance Manager' => [['rank' => 'manager'], true],
            'a Manager who only views Finance' => [['rank' => 'manager', 'view_only_modules' => ['finance']], false],
            'Super Admin' => [['role' => User::ROLE_SUPER_ADMIN], true],
        ];
    }

    public function test_finance_is_for_those_given_the_module_and_view_only_staff_change_nothing(): void
    {
        $receipt = Receipt::factory()->paying(['transit_fees' => [100, 8]])->create();
        $pages = ['finance.dashboard' => [], 'finance.receipts.index' => [], 'finance.receipts.show' => $receipt, 'finance.receipts.print' => $receipt];
        $changes = ['finance.receipts.create' => [], 'finance.receipts.edit' => $receipt];

        $other = $this->staff(['modules' => ['labour']]);
        foreach ($pages + $changes as $route => $parameters) {
            $this->actingAs($other)->get(route($route, $parameters))->assertForbidden();
        }

        $viewOnly = $this->staff(['view_only_modules' => ['finance']]);
        foreach ($pages as $route => $parameters) {
            $this->actingAs($viewOnly)->get(route($route, $parameters))->assertOk()->assertDontSee('New receipt')->assertDontSee('Cancel receipt');
        }
        foreach ($changes as $route => $parameters) {
            $this->actingAs($viewOnly)->get(route($route, $parameters))->assertForbidden();
        }
        Livewire::actingAs($viewOnly)->test(Show::class, ['receipt' => $receipt])->call('cancel')->assertForbidden();
        $this->assertFalse($receipt->fresh()->isCancelled());

        foreach ($changes as $route => $parameters) {
            $this->actingAs($this->staff())->get(route($route, $parameters))->assertOk();
        }
    }

    // ----- List, page and print -----

    public function test_the_list_is_searched_and_filtered_and_adds_up_without_cancelled_receipts(): void
    {
        $contractor = $this->contractor();
        $ours = Receipt::factory()->create(['number' => 501, 'contractor_id' => $contractor->id, 'received_from' => 'Bina Jaya', 'payment_type' => 'fomema', 'received_on' => '2026-11-30', 'total' => 1000]);
        $azman = Receipt::factory()->create(['number' => 502, 'received_from' => 'Encik Azman', 'payment_ref' => 'IBG 77', 'received_on' => '2026-12-01', 'total' => 250.50]);
        $cancelled = Receipt::factory()->cancelled()->create(['number' => 503, 'received_from' => 'Encik Azman', 'received_on' => '2026-12-02', 'total' => 999]);
        $page = Livewire::actingAs($this->staff())->test(Index::class)->assertSeeInOrder([$cancelled->receipt_no, $azman->receipt_no, $ours->receipt_no]);

        $page->set('search', 'CLAB004901')->assertSee($ours->receipt_no)->assertDontSee($azman->receipt_no);
        $page->set('search', 'ibg 77')->assertSee($azman->receipt_no)->assertDontSee($ours->receipt_no);
        $page->set('search', 'azman')->assertSee($cancelled->receipt_no)->assertSeeHtml('1 receipt')->assertSee('RM 250.50');
        $page->set('search', '')->set('from', '2026-12-01')->set('to', '2026-12-01')->assertSee($azman->receipt_no)->assertDontSee($ours->receipt_no)->assertDontSee($cancelled->receipt_no);
        // The date picker's clear button sends null
        $page->set('from', null)->assertSee($ours->receipt_no);
        $page->call('clearFilters')->set('type', 'fomema')->assertSee($ours->receipt_no)->assertDontSee($azman->receipt_no);
        $page->call('clearFilters')->set('status', 'cancelled')->assertSee($cancelled->receipt_no)->assertDontSee($azman->receipt_no);
    }

    public function test_the_list_exports_amounts_a_spreadsheet_can_add_up(): void
    {
        Storage::fake();
        Queue::fake();
        $staff = $this->staff(['table_columns' => ['receipts' => ['received_on', 'received_from', 'total', 'status']]]);
        Receipt::factory()->create(['number' => 501, 'received_from' => 'Encik Azman', 'received_on' => '2026-12-01', 'total' => 7792.70]);

        Livewire::actingAs($staff)->test(Index::class)->call('export');
        Queue::pushed(ExportList::class)->sole()->handle();

        $csv = $this->get($staff->notifications()->sole()->data['url'])->assertOk()->streamedContent();
        $this->assertStringContainsString('OR000501-KL,2026-12-01,"Encik Azman",7792.70,Issued', $csv);
    }

    public function test_a_receipt_says_where_operation_used_it_and_links_there_for_those_who_open_the_module(): void
    {
        $receipt = Receipt::factory()->create();
        $renewal = PermitRenewal::create([
            'workorder_no' => 'WO-77', 'contractor_id' => $this->contractor()->id, 'branch' => 'KL', 'status' => 'completed', 'submitted_at' => today(),
            'created_by' => 'Nurul', 'sender_name' => 'PIC', 'sender_phone' => '012', 'receipt_no' => $receipt->receipt_no,
        ]);

        Livewire::actingAs($this->staff())->test(Show::class, ['receipt' => $receipt])->assertSee('PLKS renewal WO-77')->assertDontSee(route('renewals.show', $renewal));
        Livewire::actingAs($this->staff(['modules' => ['finance', 'renewal']]))->test(Show::class, ['receipt' => $receipt])->assertSee(route('renewals.show', $renewal));
    }

    /** Row for row as legacy printed its own receipt for 3 Myanmar workers. */
    public function test_the_printed_receipt_is_laid_out_as_legacys(): void
    {
        $this->renewalReceipt($this->staff(), $this->contractor())->set('remarks', 'Batch 7')->set('paidOn', '2026-12-20')->call('submit')->assertHasNoErrors();
        $receipt = Receipt::sole();

        $this->assertSame([
            ['ONLINE TRANSFER', 'RENEWAL PERMIT', 'ADMIN FEE EXT, GREEN CARD', 3, '360.00', '1080.00'],
            ['ONLINE TRANSFER', 'JIM', 'PLKS, FEES, VISA, LEVY (NORMAL)', 3, '2054.50', '6163.50'],
            ['ONLINE TRANSFER', 'INSURANCE', 'IG, FWHS', 3, null, '462.80'],
        ], array_map(fn (array $row): array => [$row['paid'], $row['payee'], $row['fees'], $row['workers'], $row['unit'], $row['total']], $receipt->printedRows()));

        $this->get(route('finance.receipts.print', $receipt))->assertOk()->assertSeeInOrder([
            'OFFICIAL RECEIPT / INVOICE', 'R - 3', 'MYANMAR', 'Bina Jaya Sdn. Bhd.', '000001-KL', '12, Jalan Bina',
            // In a row of their own, above the service tax (Finance, 30 Dec 2026)
            'IG, FWHS', 'Remarks:', 'Batch 7', 'REF IBG 2026/77', 'DATE 20/12/2026',
            'Service Tax @ 8%', '86.40', '1,080.00', 'Service Tax @ 0%', '6,626.30', 'Total Before Service Tax (RM)', '7,706.30',
            'Add Service Tax @ 8%', '86.40', 'Total (RM)', '7,792.70',
            'SEVEN THOUSAND, SEVEN HUNDRED AND NINETY-TWO POINT SEVEN RINGGIT MALAYSIA ONLY', 'Prepared By', 'Chong Mei Ling',
        ])->assertDontSee('CANCELLED')->assertDontSee('Less Discount')->assertDontSee('OTHERS');
        $this->assertSame(['viewed', 'OR000001-KL'], array_values(ActivityLog::latest('id')->first()->only(['action', 'subject_name'])));
    }

    /** Finance, 30 Dec 2026: Others is there only with an amount. */
    public function test_the_printed_receipt_has_only_the_others_row_that_was_paid_with_the_remarks_under_it(): void
    {
        $receipt = Receipt::factory()->paying(['excess_payment' => [50]])->create(['remarks' => 'Paid twice']);

        $this->actingAs($this->staff())->get(route('finance.receipts.print', $receipt))->assertOk()
            ->assertSeeInOrder(['OTHERS (NO SST)', 'EXCESS PAYMENT', '50.00', 'Remarks:', 'Paid twice', 'Service Tax @ 8%'])->assertDontSee('OTHERS (SST)');
    }

    public function test_the_printed_receipt_shows_its_cheque_discount_and_cancellation(): void
    {
        $receipt = Receipt::factory()->paying(['transit_fees' => [100, 8]])->create([
            'received_from' => 'Azman <b>& Sons</b>', 'paid_by' => 'cheque', 'payment_ref' => 'MBB 004512', 'discount' => 8, 'discount_reason' => 'Goodwill', 'total' => 100,
        ]);
        $receipt->cancel('Issued twice', $this->staff());

        // The cheque's no. is in the payee's row, so not again in the remarks
        $this->actingAs($this->staff())->get(route('finance.receipts.print', $receipt))->assertOk()
            ->assertSeeInOrder(['CANCELLED', 'Issued twice', 'Azman <b>& Sons</b>', 'MBB 004512', 'TRANSIT CENTRE', 'Less Discount', '8.00', '100.00', 'ONE HUNDRED RINGGIT MALAYSIA ONLY'])
            ->assertDontSee('REF MBB 004512');
    }

    // ----- Figures -----

    public function test_the_dashboard_adds_up_receipts_by_month_type_and_payee_without_cancelled_ones(): void
    {
        $this->travelTo('2026-12-24 10:00');
        Receipt::factory()->paying(['fomema_medical' => [200], 'fomema_processing' => [20, 1.60]])->create(['payment_type' => 'fomema', 'received_on' => '2026-12-24']);
        Receipt::factory()->paying(['transit_fees' => [100, 8]])->create(['payment_type' => 'transit_centre', 'received_on' => '2026-12-01']);
        Receipt::factory()->paying(['transit_fees' => [500, 40]])->create(['payment_type' => 'transit_centre', 'received_on' => '2026-11-24']);
        Receipt::factory()->paying(['transit_fees' => [900, 72]])->cancelled()->create(['payment_type' => 'transit_centre', 'received_on' => '2026-12-24']);

        $page = Livewire::actingAs($this->staff())->test(Dashboard::class)->instance();

        $this->assertSame([
            'today' => ['count' => 1, 'total' => 221.6], 'month' => ['count' => 2, 'total' => 329.6], 'last_month' => 540.0, 'sst' => 9.6, 'cancelled' => 1,
        ], $page->stats);
        $this->assertSame([540.0, 329.6], array_column(array_slice($page->monthlyTotals, -2), 'total'));
        // The last 30 days: from 25 Nov, so the receipt of the 24th is out
        $this->assertSame(['Fomema' => 'RM 221.60', 'Transit Centre' => 'RM 108.00'], array_column($page->byType, 'text', 'label'));
        $this->assertSame(['FOMEMA' => 'RM 200.00', 'Transit centre' => 'RM 108.00', 'CLAB (with SST)' => 'RM 21.60'], array_column($page->byPayee, 'text', 'label'));
    }

    // ----- Configuration and search -----

    public function test_super_admin_change_the_rates_and_a_receipt_already_issued_keeps_its_amounts(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $receipt = Receipt::factory()->paying(['transportation' => [200, 16]])->create(['contractor_id' => $this->contractor()->id]);
        $this->actingAs($admin)->get(route('configuration', 'receipt-fees'))->assertOk()->assertSee('Receipt Fees')->assertSee('Fees by Country');

        Livewire::actingAs($admin)->test(ReceiptFeesSection::class)->assertSet('rates.transportation', '200.00')->assertSet('rates.sst_percent', '8.00')
            ->set('rates.transportation', '-1')->call('save')->assertHasErrors('rates.transportation')
            ->set('rates.transportation', '250')->set('rates.sst_percent', '10')->call('save')->assertHasNoErrors();
        $this->assertSame(['amount' => '500.00', 'sst' => '50.00'], ReceiptFees::current()->suggest('transportation', 2, null));
        $this->assertSame('216.00', $receipt->fresh()->total);

        // Corrected now, it still has the SST rate it was issued at; a new one has the new rate
        Livewire::actingAs($this->staff())->test(Form::class, ['receipt' => $receipt])->set('lines.transportation.amount', '300')->call('submit')->assertHasNoErrors();
        $this->plainReceipt($this->staff())->call('submit')->assertHasNoErrors();
        $this->assertSame(['8.00', '24.00', '324.00'], array_values($receipt->fresh()->only(['sst_percent', 'sst', 'total'])));
        $this->assertSame('10.00', Receipt::latest('id')->first()->sst_percent);

        $myanmar = ListOption::inList('nationalities')->where('value', 'Myanmar')->sole();
        Livewire::actingAs($admin)->test(CountryFees::class)->call('startEdit', $myanmar->id)->assertSet('visaFee', '19.50')
            ->set('visaFee', '')->set('securityDeposit', '4000')->call('save')->assertHasNoErrors();
        // No visa fee now, so staff key it in; the IG premium is 1.5% of the deposits, with its stamp duty
        $this->assertNull(ReceiptFees::current()->suggest('jim_visa', 2, 'Myanmar'));
        $this->assertSame('130.00', ReceiptFees::current()->suggest('insurance_ig', 2, 'Myanmar')['amount']);

        foreach ([ReceiptFeesSection::class, CountryFees::class] as $section) {
            Livewire::actingAs($this->staff())->test($section)->assertForbidden();
        }
    }

    public function test_search_finds_a_receipt_by_its_number_or_payment_reference_for_finance_only(): void
    {
        Receipt::factory()->create(['number' => 110802, 'payment_ref' => 'IBG 77/12']);

        foreach (['110802', 'or110802-kl', '77/12'] as $query) {
            Livewire::actingAs($this->staff())->test(GlobalSearch::class)->set('query', $query)->assertSee('OR110802-KL')->assertSee('RM 180.00');
        }
        Livewire::actingAs($this->staff(['modules' => ['labour']]))->test(GlobalSearch::class)->set('query', '110802')->assertDontSee('OR110802-KL');
    }

    public function test_whoever_issued_a_receipt_has_history(): void
    {
        $user = $this->staff();
        $this->assertFalse($user->hasHistory());

        Receipt::factory()->create(['created_by_id' => $user->id]);

        $this->assertTrue($user->hasHistory());
    }
}
