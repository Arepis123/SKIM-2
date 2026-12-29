<?php

namespace Tests\Feature;

use App\Livewire\Finance\PaymentAdvices\Form as FinanceForm;
use App\Livewire\Finance\Receipts\Form as ReceiptForm;
use App\Livewire\Finance\Receipts\Show as ReceiptShow;
use App\Livewire\PaymentAdvices\Form;
use App\Livewire\PaymentAdvices\Index;
use App\Livewire\Renewals\Show as RenewalShow;
use App\Livewire\Vdr\Batches\Show as BatchShow;
use App\Models\Contractor;
use App\Models\PaymentAdvice;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalLog;
use App\Models\Receipt;
use App\Models\Recruiter;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrBiodata;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** Payment advices Operation issue in Renewal and VDR, for an application or before there is one: SKIM works out every fee. */
class OperationPaymentAdviceTest extends TestCase
{
    use RefreshDatabase;

    /** @param  array<string, mixed>  $attributes */
    private function staff(array $attributes = []): User
    {
        return User::factory()->create(['role' => User::ROLE_STAFF, 'name' => 'Nurul Nadia', 'modules' => ['renewal', 'vdr'], ...$attributes]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function contractor(string $name = 'Bina Jaya Sdn. Bhd.', array $attributes = []): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create($attributes + [
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => $name, 'ssm_no' => "S{$n}", 'cidb_grade' => 'G5',
            'cidb_expires_at' => today()->addYears(2), 'state' => 'Johor', 'hq_city' => 'Johor Bahru', 'postcode' => '80000', 'address_line_1' => '12, Jalan Bina',
            'pic_name' => 'Encik Salleh', 'phone' => '012-345 6789', 'workers' => 12, 'status' => 'active',
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => today()->subYears(3),
        ]);
    }

    /** An active Normal worker in their eighth year, whose permit has 60 days left. */
    private function worker(Contractor $contractor, string $name, array $attributes = []): Worker
    {
        static $n = 0;
        $n++;

        return $contractor->workerRecords()->create($attributes + [
            'name' => $name, 'passport_no' => "P{$n}", 'nationality' => 'Myanmar', 'type' => 'normal', 'status' => 'active', 'substatus' => 'Hired',
            'permit_expires_at' => today()->addDays(60), 'entered_at' => today()->subYears(7)->addDays(60),
        ]);
    }

    /** @param  list<Worker>  $workers */
    private function renewal(Contractor $contractor, array $workers, array $attributes = []): PermitRenewal
    {
        $renewal = PermitRenewal::create($attributes + [
            'workorder_no' => PermitRenewal::nextWorkorderNo(today()), 'workorder_type' => 'plks', 'contractor_id' => $contractor->id, 'branch' => 'KL', 'status' => 'draft',
            'submitted_at' => today(), 'attending_officer' => 'Nurul Nadia', 'created_by' => 'Nurul Nadia', 'sender_name' => 'Encik Salleh', 'sender_phone' => '+60123456789',
        ]);
        $renewal->addWorkers($workers);

        return $renewal->refresh();
    }

    private function batch(Contractor $contractor, string $country, int $workers, string $type = 'normal'): VdrBatch
    {
        $workorder = VdrWorkorder::create(['contractor_id' => $contractor->id, 'worker_type' => $type, 'workorder_no' => VdrWorkorder::nextWorkorderNo(today()), 'submitted_at' => today()]);
        $batch = $workorder->batches()->create([
            'batch_no' => VdrBatch::nextBatchNo(), 'status' => 'draft', 'country' => $country, 'branch' => 'KL', 'submitted_at' => today(),
            'attending_officer' => 'Nurul Nadia', 'sender_name' => 'Encik Salleh', 'sender_phone' => '+60123456789',
        ]);
        $batch->addWorkers(array_map(fn (int $i): VdrBiodata => VdrBiodata::create([
            'reference_no' => "BIO-{$country}-{$i}", 'type' => 'clab', 'name' => "Worker {$i}", 'passport_no' => "{$country}{$i}", 'nationality' => $country,
            'recruiter_id' => Recruiter::named('Cahaya Karya', $country)->id, 'received_at' => today()->subWeek(),
        ]), range(1, $workers)));

        return $batch->refresh();
    }

    /** @param  array<string, int>  $for  ['renewal' => ID] or ['batch' => ID], or nothing before there is an application */
    private function form(User $user, string $module, array $for = []): Testable
    {
        return Livewire::actingAs($user)->withQueryParams($for)->test(Form::class, ['module' => $module]);
    }

    /** Finance issue the receipt of the advice, paid online. */
    private function receiptFrom(User $finance, PaymentAdvice $advice): Receipt
    {
        Livewire::actingAs($finance)->withQueryParams(['advice' => $advice->id])->test(ReceiptForm::class)
            ->set('paidBy', 'online_transfer')->call('submit', true)->assertHasNoErrors();

        return Receipt::latest('id')->first();
    }

    /** @return array<string, string> fee => amount, by name */
    private function amounts(PaymentAdvice $advice): array
    {
        return $advice->lines()->orderBy('fee')->pluck('amount', 'fee')->all();
    }

    // ----- For an application -----

    public function test_operation_issue_it_from_the_renewal_with_every_fee_worked_out(): void
    {
        $user = $this->staff();
        $contractor = $this->contractor();
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min'), $this->worker($contractor, 'Kyaw Zin'), $this->worker($contractor, 'Min Thu')]);

        $this->actingAs($user)->get(route('renewals.show', [$renewal, 'tab' => 'documents']))->assertOk()
            ->assertSee(route('renewals.advices.create', ['renewal' => $renewal->id]));
        $this->get(route('renewals.advices.create', ['renewal' => $renewal->id]))->assertOk()->assertSee('3 workers from Myanmar')->assertSee('7,792.70');

        $this->form($user, 'renewal', ['renewal' => $renewal->id])
            ->assertSet('attention', 'Encik Salleh')->assertSet('phone', '+60123456789')
            ->set('attention', 'Puan Aida')->set('remarks', 'For the December renewals')
            ->call('submit')->assertHasNoErrors()->assertRedirect(route('renewals.show', ['renewal' => $renewal->id, 'tab' => 'documents']));

        $advice = PaymentAdvice::sole();
        $this->assertSame(['P/EXT/000001', 'renewal_permit', 'renewal', '7792.70', 3, 'Myanmar', 'Nurul Nadia'],
            [$advice->advice_no, $advice->payment_type, $advice->module, $advice->total, $advice->workers_count, $advice->country, $advice->created_by_name]);
        $this->assertSame([$contractor->id, 'Bina Jaya Sdn. Bhd.', 'Puan Aida', 'For the December renewals', today()->toDateString()],
            [$advice->contractor_id, $advice->issued_to, $advice->attention, $advice->remarks, $advice->issued_on->toDateString()]);
        $this->assertTrue($advice->subject->is($renewal));
        $this->assertEqualsCanonicalizing($renewal->workers->pluck('worker_id')->all(), $advice->workers->modelKeys());
        $this->assertSame('Payment advice P/EXT/000001 issued: RM 7,792.70.', PermitRenewalLog::where('permit_renewal_id', $renewal->id)->latest('id')->value('remarks'));
        $this->actingAs($user)->get(route('renewals.show', [$renewal, 'tab' => 'documents']))->assertSee('P/EXT/000001')->assertSee('Awaiting payment')->assertDontSee('Issue payment advice');
    }

    public function test_workers_renewing_for_year_11_or_above_have_their_own_admin_fee_and_levy(): void
    {
        $contractor = $this->contractor();
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min', ['entered_at' => today()->subYears(10)->addDays(60)])]);

        $this->form($this->staff(), 'renewal', ['renewal' => $renewal->id])->call('submit')->assertHasNoErrors();

        $amounts = $this->amounts(PaymentAdvice::sole());
        $this->assertSame(['500.00', '6000.00'], [$amounts['renewal_admin_year_11'], $amounts['jim_levy_year_11']]);
        $this->assertArrayNotHasKey('renewal_admin', $amounts);
        $this->assertArrayNotHasKey('jim_levy', $amounts);
    }

    public function test_options_add_their_fees_at_the_set_rates_and_only_where_they_apply(): void
    {
        $user = $this->staff();
        $contractor = $this->contractor();
        $special = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min'), $this->worker($contractor, 'Kyaw Zin')], ['workorder_type' => 'special_pass']);
        $quota = $this->renewal($contractor, [$this->worker($contractor, 'Rahim Uddin', ['nationality' => 'Bangladesh'])]);

        // A Special Pass renewal starts with it ticked; the special quota is for workers from Bangladesh only
        $this->form($user, 'renewal', ['renewal' => $special->id])->assertSet('options', ['special_pass'])->assertDontSee('Special quota workers')
            ->set('options', ['special_pass', 'special_quota'])->call('submit')->assertHasNoErrors();
        $this->form($user, 'renewal', ['renewal' => $quota->id])->assertSet('options', [])->assertSee('Special quota workers')
            ->set('options', ['special_quota'])->call('submit')->assertHasNoErrors();

        $amounts = $this->amounts($special->fresh()->currentAdvice());
        $this->assertSame(['40.00', '1000.00', '600.00'], [$amounts['jim_special_pass'], $amounts['special_pass_processing'], $amounts['renewal_admin']]);
        $this->assertArrayNotHasKey('fomema_medical', $amounts);

        $amounts = $this->amounts($quota->fresh()->currentAdvice());
        $this->assertSame(['223.56', '20.00'], [$amounts['fomema_medical'], $amounts['fomema_processing']]);
        $this->assertArrayNotHasKey('renewal_admin', $amounts);
    }

    public function test_an_application_that_needs_none_or_has_one_gets_no_other(): void
    {
        $user = $this->staff();
        $contractor = $this->contractor();
        $applications = [
            'Paid with receipt OR100001-KL.' => $this->renewal($contractor, [$this->worker($contractor, 'Aung Min')], ['receipt_no' => 'OR100001-KL']),
            'It came from e-CLAB, where the contractor pays.' => $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin')], ['eclab_no' => 'EC-1']),
        ];
        foreach ($applications as $why => $renewal) {
            $this->actingAs($user)->get(route('renewals.show', [$renewal, 'tab' => 'documents']))->assertSee($why)->assertDontSee('Issue payment advice');
            $this->form($user, 'renewal', ['renewal' => $renewal->id])->assertRedirect(route('renewals.show', ['renewal' => $renewal->id, 'tab' => 'documents']));
        }

        // Two of them open the form at once: the second is refused
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Min Thu')]);
        [$first, $second] = [$this->form($user, 'renewal', ['renewal' => $renewal->id]), $this->form($user, 'renewal', ['renewal' => $renewal->id])];
        $first->call('submit')->assertHasNoErrors();
        $second->call('submit')->assertForbidden();
        $this->assertSame(1, PaymentAdvice::count());
    }

    public function test_nothing_is_issued_while_the_workers_date_of_entry_is_missing(): void
    {
        $contractor = $this->contractor();
        $renewal = $this->renewal($contractor, [$worker = $this->worker($contractor, 'Aung Min', ['entered_at' => null])]);
        $user = $this->staff();

        $this->actingAs($user)->get(route('renewals.show', [$renewal, 'tab' => 'documents']))->assertSee('Aung Min has no date of entry on record')->assertDontSee('Issue payment advice');

        $worker->update(['entered_at' => today()->subYears(3)]);
        $this->form($user, 'renewal', ['renewal' => $renewal->id])->call('submit')->assertHasNoErrors();
        $this->assertSame('300.00', $this->amounts(PaymentAdvice::sole())['renewal_admin']);
    }

    public function test_a_vdr_batchs_fees_follow_its_type_and_the_workers_country(): void
    {
        $user = $this->staff();
        $contractor = $this->contractor();
        [$bangladesh, $nepal, $indonesia] = [$this->batch($contractor, 'Bangladesh', 2, 'outsource'), $this->batch($contractor, 'Nepal', 1), $this->batch($contractor, 'Indonesia', 1)];

        foreach ([$bangladesh, $nepal] as $batch) {
            $this->form($user, 'vdr', ['batch' => $batch->id])->call('submit')->assertHasNoErrors()->assertRedirect(route('vdr.batches.show', ['batch' => $batch->id, 'tab' => 'documents']));
        }

        $amounts = $this->amounts($bangladesh->fresh()->currentAdvice());
        $this->assertSame(['3700.00', '400.00', '400.00', '3400.00'], [$amounts['jim_levy'], $amounts['quota_admin'], $amounts['transportation'], $amounts['salary_deposit']]);
        $this->assertArrayNotHasKey('clab_admin', $amounts);
        $amounts = $this->amounts($nepal->fresh()->currentAdvice());
        $this->assertSame(['300.00', '200.00'], [$amounts['clab_admin'], $amounts['transportation']]);
        $this->assertSame([], array_intersect(['jim_levy', 'quota_admin', 'salary_deposit'], array_keys($amounts)));
        $this->assertSame(['vdr_outsource', 'vdr_case'], [$bangladesh->fresh()->currentAdvice()->payment_type, $nepal->fresh()->currentAdvice()->payment_type]);
        $this->assertStringStartsWith('P/VDR/', $nepal->fresh()->currentAdvice()->advice_no);
        $this->actingAs($user)->get(route('vdr.advices.index'))->assertOk()
            ->assertSee(route('vdr.batches.show', [$nepal, 'tab' => 'documents']))->assertSee("Batch {$nepal->batch_no}");

        // A recruitment fee with no set rate: Finance's
        $this->actingAs($user)->get(route('vdr.batches.show', [$indonesia, 'tab' => 'documents']))->assertSee('so Finance issue their payment advice')->assertDontSee('Issue payment advice');
        $this->form($user, 'vdr', ['batch' => $indonesia->id])->assertRedirect(route('vdr.batches.show', ['batch' => $indonesia->id, 'tab' => 'documents']));
    }

    // ----- Before there is an application -----

    public function test_without_a_renewal_staff_pick_the_workers_and_the_renewal_made_later_uses_the_advice(): void
    {
        $user = $this->staff();
        $contractor = $this->contractor();
        [$aung, $kyaw] = [$this->worker($contractor, 'Aung Min', ['permit_expires_at' => today()->subDays(3)]), $this->worker($contractor, 'Kyaw Zin')];

        $this->form($user, 'renewal')->call('submit')->assertHasErrors(['contractorId', 'workerIds'])
            ->set('contractorId', (string) $contractor->id)->assertSee('Aung Min')->assertSet('attention', 'Encik Salleh')
            ->set('workerIds', [(string) $aung->id, (string) $kyaw->id])->assertSet('options', ['special_pass'])
            ->call('submit')->assertHasNoErrors()->assertRedirect(route('renewals.advices.index'));

        $advice = PaymentAdvice::sole();
        $this->assertNull($advice->subject_id);
        $this->assertEqualsCanonicalizing([$aung->id, $kyaw->id], $advice->workers->modelKeys());
        $this->actingAs($user)->get(route('renewals.advices.index'))->assertOk()->assertSee($advice->advice_no)->assertSee('None yet');

        // It isn't asked for twice
        $this->form($user, 'renewal')->set('contractorId', (string) $contractor->id)->assertSee("On {$advice->advice_no}")->assertSee('awaiting payment already')
            ->set('workerIds', [(string) $kyaw->id])->call('submit')->assertHasErrors('workerIds');

        // Not offered: one for other workers, nor one whose receipt is on another application
        $this->renewal($contractor, [$other = $this->worker($contractor, 'Min Thu')], ['receipt_no' => 'OR200001-KL']);
        PaymentAdvice::factory()->create(['contractor_id' => $contractor->id])->workers()->attach($other);
        $used = PaymentAdvice::factory()->create(['contractor_id' => $contractor->id]);
        Receipt::factory()->create(['payment_advice_id' => $used->id, 'receipt_no' => 'OR200001-KL']);

        $renewal = $this->renewal($contractor, [$aung, $kyaw]);
        $this->assertSame([$advice->id], $renewal->advicesToUse()->modelKeys());
        Livewire::actingAs($user)->test(RenewalShow::class, ['renewal' => $renewal])->set('tab', 'documents')->assertSee('Use for this renewal')
            ->call('useAdvice', $advice->id)->assertDontSee('Use for this renewal')->assertSee('Awaiting payment');
        $this->assertTrue($advice->fresh()->subject->is($renewal));
    }

    public function test_workers_across_countries_or_already_in_a_renewal_cant_be_on_one_advice(): void
    {
        $contractor = $this->contractor();
        [$aung, $rahim, $busy] = [$this->worker($contractor, 'Aung Min'), $this->worker($contractor, 'Rahim Uddin', ['nationality' => 'Bangladesh']), $this->worker($contractor, 'Min Thu')];
        $theirs = $this->worker($this->contractor('Mega Bina'), 'Someone Else');
        $this->renewal($contractor, [$busy]);

        $form = $this->form($this->staff(), 'renewal')->set('contractorId', (string) $contractor->id)->assertSee('Already in a renewal');
        $form->set('workerIds', [(string) $aung->id, (string) $rahim->id])->assertSee('A payment advice is for one country')->call('submit');
        $form->set('workerIds', [(string) $busy->id])->call('submit')->assertHasErrors('workerIds');
        $form->set('workerIds', [(string) $theirs->id])->call('submit')->assertHasErrors('workerIds');

        $this->assertSame(0, PaymentAdvice::count());
    }

    public function test_a_contractor_whose_membership_expired_has_nothing_to_pay_for_yet(): void
    {
        $contractor = $this->contractor(attributes: ['membership_status' => 'expired', 'membership_expires_at' => today()->subMonth()]);
        $worker = $this->worker($contractor, 'Aung Min');

        $this->form($this->staff(), 'renewal')->set('contractorId', (string) $contractor->id)->assertSee('Membership expired')->set('workerIds', [(string) $worker->id])->call('submit');

        $this->assertSame(0, PaymentAdvice::count());
    }

    public function test_without_a_vdr_batch_staff_say_which_type_how_many_workers_and_from_where(): void
    {
        $user = $this->staff();
        $contractor = $this->contractor();

        $form = $this->form($user, 'vdr')->set('contractorId', (string) $contractor->id);
        $form->call('submit')->assertHasErrors(['vdrType', 'workersCount', 'country']);
        $form->set('vdrType', 'vdr_outsource')->set('workersCount', '3')->set('country', 'Indonesia')->assertSee('so Finance issue their payment advice')->call('submit');
        $this->assertSame(0, PaymentAdvice::count());

        $form->set('country', 'Bangladesh')->call('submit')->assertHasNoErrors()->assertRedirect(route('vdr.advices.index'));
        $advice = PaymentAdvice::sole();
        $this->assertSame(['vdr_outsource', 3, 'Bangladesh', 'vdr', '5100.00'], [$advice->payment_type, $advice->workers_count, $advice->country, $advice->module, $this->amounts($advice)['salary_deposit']]);

        // The batch that follows has fewer workers: it can still be the one, and the page says they differ
        $batch = $this->batch($contractor, 'Bangladesh', 2, 'outsource');
        Livewire::actingAs($user)->test(BatchShow::class, ['batch' => $batch])->set('tab', 'documents')->assertSee('This batch has 2 workers from Bangladesh')
            ->call('useAdvice', $advice->id)->assertSee('but the batch has 2 workers from Bangladesh')->assertSee('Withdraw it and issue a new one');
    }

    // ----- Changing it -----

    public function test_only_the_contact_and_remarks_can_be_corrected_until_it_is_paid(): void
    {
        $user = $this->staff();
        $contractor = $this->contractor();
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min')]);
        $this->form($user, 'renewal', ['renewal' => $renewal->id])->call('submit');
        $advice = PaymentAdvice::sole();
        $was = $advice->only(['total', 'issued_to', 'address', 'workers_count', 'country']);

        $this->actingAs($user)->get(route('renewals.advices.edit', $advice))->assertOk()->assertSee('Edit Payment Advice')->assertDontSee('About these workers');
        Livewire::actingAs($user)->test(Form::class, ['module' => 'renewal', 'advice' => $advice])
            ->set('attention', 'Puan Aida')->set('phone', '+60198765432')->set('workersCount', '99')->set('options', ['special_pass'])
            ->call('submit')->assertHasNoErrors();
        $advice->refresh();
        $this->assertSame(['Puan Aida', '+60198765432'], [$advice->attention, $advice->phone]);
        $this->assertSame($was, $advice->only(array_keys($was)));
        $this->assertArrayNotHasKey('jim_special_pass', $this->amounts($advice));

        Receipt::factory()->create(['payment_advice_id' => $advice->id]);
        $this->get(route('renewals.advices.edit', $advice))->assertForbidden();
        Livewire::actingAs($user)->test(RenewalShow::class, ['renewal' => $renewal])->call('startWithdrawAdvice', $advice->id)->assertForbidden();
    }

    public function test_what_it_is_for_cant_be_changed_from_the_browser(): void
    {
        $contractor = $this->contractor();
        [$renewal, $other] = [$this->renewal($contractor, [$this->worker($contractor, 'Aung Min')]), $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin')])];

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $this->form($this->staff(), 'renewal', ['renewal' => $renewal->id])->set('subjectId', $other->id);
    }

    public function test_operation_withdraw_theirs_with_a_reason_and_issue_another(): void
    {
        $user = $this->staff();
        $contractor = $this->contractor();
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min')]);
        $this->form($user, 'renewal', ['renewal' => $renewal->id])->call('submit');
        $advice = PaymentAdvice::sole();
        $renewal->addWorkers([$this->worker($contractor, 'Kyaw Zin')]);

        Livewire::actingAs($user)->test(RenewalShow::class, ['renewal' => $renewal->fresh()])->set('tab', 'documents')->assertSee('but the renewal has 2 workers from Myanmar')
            ->call('startWithdrawAdvice', $advice->id)->call('withdrawAdvice')->assertHasErrors('withdrawAdviceReason')
            ->set('withdrawAdviceReason', 'A worker was added')->call('withdrawAdvice')->assertHasNoErrors()->assertSee('Issue payment advice');

        $this->assertSame(['withdrawn', 'Nurul Nadia', 'A worker was added'], [$advice->fresh()->status(), $advice->fresh()->withdrawn_by, $advice->fresh()->withdraw_reason]);
        $this->assertSame("Payment advice {$advice->advice_no} withdrawn. Reason: A worker was added", PermitRenewalLog::where('permit_renewal_id', $renewal->id)->latest('id')->value('remarks'));
        $this->form($user, 'renewal', ['renewal' => $renewal->id])->call('submit')->assertHasNoErrors();
        $this->assertSame(2, $renewal->fresh()->currentAdvice()->workers_count);
    }

    // ----- Who may -----

    public function test_each_module_shows_and_changes_its_own_advices(): void
    {
        $renewalStaff = $this->staff(['modules' => ['renewal']]);
        $viewer = $this->staff(['modules' => ['renewal'], 'view_only_modules' => ['renewal']]);
        $labour = $this->staff(['modules' => ['labour']]);
        $contractor = $this->contractor();
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min')]);
        $this->form($renewalStaff, 'renewal', ['renewal' => $renewal->id])->call('submit');
        $theirs = PaymentAdvice::sole();
        $finances = PaymentAdvice::factory()->create(['issued_to' => 'Mega Bina']);
        $vdr = PaymentAdvice::factory()->create(['payment_type' => 'vdr_case', 'module' => 'vdr', 'issued_to' => 'Setia Bina']);

        // Finance's for a renewal are listed and printed there, but not changed
        $this->actingAs($renewalStaff)->get(route('renewals.advices.index'))->assertSee($theirs->advice_no)->assertSee('Mega Bina')->assertDontSee('Setia Bina')
            ->assertSee(route('renewals.show', [$renewal, 'tab' => 'documents']))->assertSee($renewal->workorder_no);
        $this->get(route('finance.advices.print', $theirs))->assertOk()->assertSee('setTimeout(() => window.print()', false);
        $this->get(route('finance.advices.print', $finances))->assertOk();

        // Its number opens it to look at: the print window waits for the Print button
        $view = route('finance.advices.print', [$theirs, 'view' => 1]);
        $this->get(route('renewals.advices.index'))->assertSee($view);
        $this->get($view)->assertOk()->assertSee($theirs->advice_no)->assertDontSee('setTimeout(() => window.print()', false);
        $this->get(route('finance.advices.print', $vdr))->assertForbidden();
        $this->get(route('finance.advices.show', $theirs))->assertForbidden();
        $this->get(route('renewals.advices.edit', $finances))->assertNotFound();
        $this->get(route('vdr.advices.index'))->assertForbidden();
        Livewire::actingAs($renewalStaff)->test(Index::class, ['module' => 'renewal'])->call('startWithdrawAdvice', $finances->id)->assertForbidden();

        // View only: seen and printed, nothing more
        $this->actingAs($viewer)->get(route('renewals.advices.index'))->assertOk()->assertDontSee('New payment advice');
        $this->get(route('renewals.show', [$renewal, 'tab' => 'documents']))->assertSee($theirs->advice_no)->assertDontSee(route('renewals.advices.edit', $theirs));
        $this->get(route('finance.advices.print', $theirs))->assertOk();
        $this->get(route('renewals.advices.create'))->assertForbidden();
        Livewire::actingAs($viewer)->test(Index::class, ['module' => 'renewal'])->call('startWithdrawAdvice', $theirs->id)->assertForbidden();

        $this->actingAs($labour)->get(route('finance.advices.print', $theirs))->assertForbidden();
    }

    // ----- Its receipt no., filled in -----

    public function test_finances_receipt_from_the_advice_fills_in_the_applications_receipt_no_until_it_is_cancelled(): void
    {
        [$user, $finance] = [$this->staff(), $this->staff(['name' => 'Chong Mei Ling', 'modules' => ['finance']])];
        $contractor = $this->contractor();
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min')]);
        $this->form($user, 'renewal', ['renewal' => $renewal->id])->call('submit');
        $advice = PaymentAdvice::sole();
        $this->actingAs($user)->get(route('renewals.show', [$renewal, 'tab' => 'documents']))
            ->assertSee("The official receipt no. and the fees it covers are filled in when Finance issue the receipt from payment advice {$advice->advice_no}.");
        $log = fn (): ?string => PermitRenewalLog::where('permit_renewal_id', $renewal->id)->latest('id')->value('remarks');

        $receipt = $this->receiptFrom($finance, $advice);
        $this->assertSame("Receipt {$receipt->receipt_no} issued. Its no. is filled in on PLKS renewal {$renewal->workorder_no}.", session('toast'));
        $this->assertSame($receipt->receipt_no, $renewal->fresh()->receipt_no);
        $this->assertSame("Official receipt no. {$receipt->receipt_no} filled in from payment advice {$advice->advice_no}.", $log());
        Livewire::actingAs($user)->test(RenewalShow::class, ['renewal' => $renewal->fresh()])->assertSet('receiptNo', $receipt->receipt_no);

        // Cancelled: it comes off there, though not where staff keyed it in, and the next receipt's goes in
        $keyedIn = $this->renewal($contractor, [$this->worker($contractor, 'Kyaw Zin')], ['receipt_no' => $receipt->receipt_no]);
        Livewire::actingAs($finance)->test(ReceiptShow::class, ['receipt' => $receipt->fresh()])
            ->assertSee("Its number comes off PLKS renewal {$renewal->workorder_no}. It is used on PLKS renewal {$keyedIn->workorder_no}, which will still show its number.")
            ->set('cancelReason', 'Wrong amount')->call('cancel')->assertHasNoErrors();
        $this->assertSame([null, $receipt->receipt_no], [$renewal->fresh()->receipt_no, $keyedIn->fresh()->receipt_no]);
        $this->assertSame("Official receipt no. {$receipt->receipt_no} taken off: Finance cancelled the receipt. Reason: Wrong amount", $log());

        $next = $this->receiptFrom($finance, $advice);
        $this->assertNotSame($receipt->receipt_no, $next->receipt_no);
        $this->assertSame($next->receipt_no, $renewal->fresh()->receipt_no);
    }

    public function test_the_fees_ticked_on_a_renewal_are_those_its_receipt_covers(): void
    {
        $finance = $this->staff(['modules' => ['finance']]);
        $contractor = $this->contractor();
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min')], ['fees' => ['clab']]);
        $this->form($this->staff(), 'renewal', ['renewal' => $renewal->id])->call('submit');
        $receipt = $this->receiptFrom($finance, PaymentAdvice::sole());
        $this->assertSame(['immigration', 'clab', 'insurance_guarantee', 'hospitalisation'], $renewal->fresh()->fees);

        // Staff's own ticks stay when Finance correct something else on the receipt; its fees changed, they follow
        $renewal->fresh()->update(['fees' => ['clab']]);
        $edit = fn (): Testable => Livewire::actingAs($finance)->test(ReceiptForm::class, ['receipt' => $receipt->fresh()]);
        $edit()->set('remarks', 'Paid by CIMB')->call('submit')->assertHasNoErrors();
        $this->assertSame(['clab'], $renewal->fresh()->fees);
        $edit()->call('removeLine', 'insurance_fwhs')->call('submit')->assertHasNoErrors();
        $this->assertSame(['immigration', 'clab', 'insurance_guarantee'], $renewal->fresh()->fees);

        $receipt->fresh()->cancel('Wrong amount', $finance);
        $this->assertSame([null, null], [$renewal->fresh()->receipt_no, $renewal->fresh()->fees]);

        // CLAB's are those with its own service tax, not the insurer's; FOMEMA's has no tick
        $covers = fn (array $fees): ?array => PermitRenewal::feesCoveredBy(Receipt::factory()->paying($fees)->create());
        $this->assertSame([['clab'], ['insurance_guarantee'], null],
            [$covers(['renewal_green_card' => [60, 4.80], 'fomema_medical' => [223.56]]), $covers(['insurance_ig' => [60, 4]]), $covers(['fomema_medical' => [223.56]])]);
    }

    public function test_a_vdr_batch_gets_its_receipt_no_too(): void
    {
        $batch = $this->batch($this->contractor(), 'Nepal', 2);
        $this->form($this->staff(), 'vdr', ['batch' => $batch->id])->call('submit')->assertHasNoErrors();

        $receipt = $this->receiptFrom($this->staff(['modules' => ['finance']]), PaymentAdvice::sole());

        $this->assertSame($receipt->receipt_no, $batch->fresh()->receipt_no);
        $this->assertStringContainsString('filled in from payment advice P/VDR/', $batch->logs()->latest('id')->value('remarks'));
    }

    public function test_a_receipt_no_keyed_in_before_stays_and_a_locked_renewal_is_left_as_it_is(): void
    {
        $user = $this->staff();
        $contractor = $this->contractor();
        $renewals = collect(['Aung Min', 'Kyaw Zin'])->map(fn (string $name): PermitRenewal => $this->renewal($contractor, [$this->worker($contractor, $name)]));
        $renewals->each(fn (PermitRenewal $renewal) => $this->form($user, 'renewal', ['renewal' => $renewal->id])->call('submit')->assertHasNoErrors());
        [$keyedIn, $locked] = $renewals->all();
        $keyedIn->update(['receipt_no' => 'OR200001-KL']);
        $locked->update(['status' => 'closed', 'done_at' => now(), 'done_by' => 'Nurul Nadia']);

        // Finance issue the receipts all the same
        $finance = $this->staff(['modules' => ['finance']]);
        $renewals->each(fn (PermitRenewal $renewal) => $this->receiptFrom($finance, $renewal->fresh()->currentAdvice()));

        $this->assertSame(['paid', 'paid'], $renewals->map(fn (PermitRenewal $renewal): string => $renewal->fresh()->currentAdvice()->status())->all());
        $this->assertSame(['OR200001-KL', null], [$keyedIn->fresh()->receipt_no, $locked->fresh()->receipt_no]);
        $this->assertStringContainsString('The receipt no. keyed in before, OR200001-KL, stays.', PermitRenewalLog::where('permit_renewal_id', $keyedIn->id)->latest('id')->value('remarks'));

        // Cancelling a receipt whose number isn't on them changes neither
        Receipt::all()->each(fn (Receipt $receipt) => $receipt->cancel('Issued twice', $user));
        $this->assertSame(['OR200001-KL', null], [$keyedIn->fresh()->receipt_no, $locked->fresh()->receipt_no]);
    }

    public function test_an_advice_paid_before_there_was_a_renewal_brings_its_receipt_no(): void
    {
        $contractor = $this->contractor();
        $renewal = $this->renewal($contractor, [$this->worker($contractor, 'Aung Min')]);
        $advice = PaymentAdvice::factory()->create(['contractor_id' => $contractor->id, 'workers_count' => 1, 'country' => 'Myanmar']);
        $receipt = Receipt::factory()->paying(['jim_plks' => [60]])->create(['payment_advice_id' => $advice->id]);

        Livewire::actingAs($this->staff())->test(RenewalShow::class, ['renewal' => $renewal])->set('tab', 'documents')
            ->call('useAdvice', $advice->id)->assertSet('receiptNo', $receipt->receipt_no)->assertSet('fees', ['immigration'])->assertSee("paid with receipt {$receipt->receipt_no}");

        $this->assertSame($receipt->receipt_no, $renewal->fresh()->receipt_no);
    }

    // ----- Finance's own form -----

    public function test_finances_usual_vdr_fees_follow_the_country_and_leave_what_they_keyed_in(): void
    {
        $form = Livewire::actingAs($this->staff(['modules' => ['finance']]))->test(FinanceForm::class)
            ->set('paymentType', 'vdr_outsource')->set('workersCount', '2')->set('country', 'Nepal');
        $this->assertSame([true, false], [isset($form->get('lines')['salary_deposit']), isset($form->get('lines')['jim_levy'])]);

        $form->call('removeLine', 'jim_visa')->set('country', 'Bangladesh');
        $lines = $form->get('lines');
        $this->assertSame(['3700.00', '3400.00'], [$lines['jim_levy']['amount'], $lines['salary_deposit']['amount']]);
        $this->assertArrayNotHasKey('jim_visa', $lines);

        // The levy is only for Bangladesh, so it goes with another country, unless keyed over
        $this->assertArrayNotHasKey('jim_levy', $form->set('country', 'India')->get('lines'));
        $form->set('country', 'Bangladesh')->set('lines.jim_levy.amount', '100')->set('country', 'India');
        $this->assertSame('100', $form->get('lines')['jim_levy']['amount']);
    }
}
