<?php

namespace Tests\Feature;

use App\Livewire\GreenCards\Create;
use App\Livewire\GreenCards\Index;
use App\Livewire\GreenCards\Show;
use App\Livewire\Notifications\Index as Notifications;
use App\Livewire\PaymentRequests\Create as PaymentRequestCreate;
use App\Livewire\PaymentRequests\Index as PaymentRequestIndex;
use App\Livewire\PaymentRequests\Show as PaymentRequestShow;
use App\Models\Contractor;
use App\Models\GreenCardReplacement;
use App\Models\PaymentRequest;
use App\Models\PermitRenewal;
use App\Models\User;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use App\Support\PaymentsToRequest;
use Database\Seeders\GreenCardReplacementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Renewal > Green Card: green cards replaced outside a renewal. Those of a renewal are in PaymentRequestTest. */
class GreenCardReplacementTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function contractor(string $name = 'Mega Bina Sdn. Bhd.'): Contractor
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

    /** Whoever approves Finance's step of a green card payment and marks it paid. */
    private function finance(): User
    {
        return $this->nameApprover('payment_green_card', $this->onStatusList($this->staff('Chong Mei Ling'), 'payment.mark_paid'), 'finance_approved');
    }

    private function worker(Contractor $contractor, string $name, string $type = 'normal', string $status = 'active'): Worker
    {
        return $contractor->workerRecords()->create([
            'name' => $name, 'passport_no' => 'P'.++$this->n, 'nationality' => 'Myanmar', 'type' => $type, 'status' => $status, 'substatus' => 'Hired',
            'permit_expires_at' => today()->addMonths(8), 'green_card_expires_at' => today()->addMonths(8), 'entered_at' => today()->subYears(3),
        ]);
    }

    /** @return Collection<int, GreenCardReplacement> */
    private function replace(User $by, Contractor $contractor, string $reason, Worker ...$workers): Collection
    {
        return GreenCardReplacement::openFor($by, $contractor, array_column($workers, 'id'), $reason, today(), $reason === 'lost' ? 'OR-L-123456-1234' : null);
    }

    private function page(User $user, GreenCardReplacement $replacement): Testable
    {
        return Livewire::actingAs($user)->test(Show::class, ['replacement' => $replacement->fresh()]);
    }

    /** Approved in $finance's notifications, and marked as transferred. */
    private function transfer(PaymentRequest $request, User $finance): void
    {
        Livewire::actingAs($finance)->test(Notifications::class)->call('showRequest', $request->fresh()->approvalRequest->id)->call('approve')->assertHasNoErrors();
        Livewire::actingAs($finance)->test(PaymentRequestShow::class, ['paymentRequest' => $request->fresh()])->call('startPaid')->call('markPaid')->assertHasNoErrors();
    }

    /** @return int the status $attempt is refused with */
    private function refused(callable $attempt): int
    {
        try {
            $attempt();
        } catch (HttpException $e) {
            return $e->getStatusCode();
        }
        $this->fail('It was not refused.');
    }

    // ----- Opened -----

    public function test_a_lost_card_is_replaced_once_the_contractor_paid_a_workorder_for_each_worker(): void
    {
        $contractor = $this->contractor();
        [$aung, $kyaw] = [$this->worker($contractor, 'Aung Min'), $this->worker($contractor, 'Kyaw Zin', 'outsource')];
        $this->worker($contractor, 'Zaw Lin', status: 'inactive');
        $staff = $this->staff();
        $next = VdrWorkorder::nextWorkorderNo(today());

        Livewire::actingAs($staff)->withQueryParams(['contractor' => $contractor->id])->test(Create::class)
            ->assertSee('Aung Min')->assertSee('Kyaw Zin')->assertDontSee('Zaw Lin')
            ->call('submit')->assertHasErrors(['paymentRef' => 'required', 'workerIds' => 'required'])
            ->set('workerIds', [(string) $aung->id, (string) $kyaw->id])->set('paymentRef', ' OR-L-123456-1234 ')->set('note', 'Police report 1/26')
            ->call('submit')->assertHasNoErrors()->assertRedirect(route('green-cards.index'));

        $replacements = GreenCardReplacement::orderBy('id')->get();
        $this->assertSame([['Aung Min', $aung->id, 'lost', 'open', 'OR-L-123456-1234', 'Nurul Nadia'], ['Kyaw Zin', $kyaw->id, 'lost', 'open', 'OR-L-123456-1234', 'Nurul Nadia']],
            $replacements->map(fn ($r) => [$r->name, $r->worker_id, $r->reason, $r->stage, $r->contractor_payment_ref, $r->created_by])->all());
        // One running number with VDR workorders and renewals
        $this->assertSame($next, $replacements[0]->workorder_no);
        $this->assertSame((int) $next + 1, (int) $replacements[1]->workorder_no);
        $this->assertSame((int) $next + 2, (int) PermitRenewal::nextWorkorderNo(today()));
    }

    public function test_a_new_passport_needs_no_payment_by_the_contractor_first(): void
    {
        $contractor = $this->contractor();
        $aung = $this->worker($contractor, 'Aung Min');

        Livewire::actingAs($this->staff())->test(Create::class)->set('contractorId', (string) $contractor->id)->set('reason', 'new_passport')
            ->set('workerIds', [(string) $aung->id])->call('submit')->assertHasNoErrors()->assertRedirect(route('green-cards.show', GreenCardReplacement::sole()));
        $this->assertNull(GreenCardReplacement::sole()->contractor_payment_ref);
    }

    public function test_a_worker_has_one_replacement_going_on_at_a_time(): void
    {
        $contractor = $this->contractor();
        $aung = $this->worker($contractor, 'Aung Min');
        $elsewhere = $this->worker($this->contractor('Seri Padu Bhd.'), 'Thura Oo');
        $staff = $this->staff();
        $first = $this->replace($staff, $contractor, 'lost', $aung)->sole();

        $page = Livewire::actingAs($staff)->withQueryParams(['contractor' => $contractor->id])->test(Create::class)->assertSee("On {$first->workorder_no}")
            ->set('paymentRef', 'OR-2')->set('workerIds', [(string) $aung->id])->call('submit')->assertHasErrors('workerIds');
        $page->set('workerIds', [(string) $elsewhere->id])->call('submit')->assertHasErrors('workerIds');
        $this->assertSame(400, $this->refused(fn () => $this->replace($staff, $contractor, 'new_passport', $aung)));

        // Cancelled, they can have another
        $this->page($staff, $first)->call('startCancel')->call('cancel')->assertHasErrors('cancelReason')->set('cancelReason', 'Found the card')->call('cancel')->assertHasNoErrors()->assertSee('Found the card');
        $this->assertSame(['cancelled', 'Nurul Nadia'], [$first->fresh()->stage, $first->fresh()->cancelled_by]);
        $this->assertCount(1, $this->replace($staff, $contractor, 'new_passport', $aung));
    }

    public function test_a_worker_in_a_renewal_can_be_ticked_with_a_note_that_it_renews_the_card(): void
    {
        $contractor = $this->contractor();
        $aung = $this->worker($contractor, 'Aung Min');
        PermitRenewal::create([
            'workorder_no' => PermitRenewal::nextWorkorderNo(today()), 'contractor_id' => $contractor->id, 'branch' => 'KL', 'status' => 'submitted', 'submitted_at' => today(),
            'attending_officer' => 'Nurul Nadia', 'created_by' => 'Nurul Nadia', 'sender_name' => 'Encik Izzat', 'sender_phone' => '+60123456789',
        ])->addWorkers([$aung]);

        Livewire::actingAs($this->staff())->withQueryParams(['contractor' => $contractor->id])->test(Create::class)->assertSee('In a renewal: its green card is renewed there')
            ->set('paymentRef', 'OR-1')->set('workerIds', [(string) $aung->id])->call('submit')->assertHasNoErrors();
        $this->assertSame(1, GreenCardReplacement::count());
    }

    // ----- Paid, processed, and the TP -----

    public function test_it_is_paid_with_the_money_finance_transfer_and_ends_with_the_tp_whose_date_goes_on_the_workers_record(): void
    {
        Storage::fake();
        [$mega, $seri] = [$this->contractor(), $this->contractor('Seri Padu Bhd.')];
        [$aung, $kyaw] = [$this->worker($mega, 'Aung Min'), $this->worker($seri, 'Kyaw Zin', 'outsource')];
        [$staff, $finance] = [$this->staff(), $this->finance()];
        $lost = $this->replace($staff, $mega, 'lost', $aung)->sole();
        $newPassport = $this->replace($staff, $seri, 'new_passport', $kyaw)->sole();

        $this->page($staff, $lost)->assertSee('To request GC payment')->assertSeeHtml(e($lost->paymentPage()))->call('startStep')->assertStatus(400);

        // Opened from one: it is ticked, the other can be too, each at what CIDB charge for its reason
        $page = Livewire::actingAs($staff)->withQueryParams(['type' => 'replacement', 'for' => 'fomema', 'renewal' => (string) $lost->id])->test(PaymentRequestCreate::class)
            ->assertSet('purpose', 'green_card')->assertSet('backUrl', route('green-cards.show', $lost))
            ->assertSet('ticks', ["c{$mega->id}" => [(string) $lost->id], "c{$seri->id}" => []])
            ->assertSet('workerAmounts', [$newPassport->id => '35.00', $lost->id => '60.00']);
        $page->set("ticks.c{$seri->id}", [(string) $newPassport->id])->set("workerAmounts.{$newPassport->id}", '')->call('submit')->assertHasErrors("workerAmounts.{$newPassport->id}")
            ->set("workerAmounts.{$newPassport->id}", '35')->assertSee('RM 95.00')->call('submit')->assertHasNoErrors();
        $request = PaymentRequest::sole();
        $this->assertSame(['replacement', 'green_card', 'in_approval', '95.00', ['Aung Min' => 60.0, 'Kyaw Zin' => 35.0]],
            [$request->kind, $request->purpose, $request->status, $request->total_amount, $request->lines->mapWithKeys(fn ($line) => [$line->name => (float) $line->amount])->sortKeys()->all()]);
        $this->assertStringContainsString("for 2 workers, green card replacements {$lost->workorder_no} and {$newPassport->workorder_no}", $request->approvalRequest->summary());

        // Once it is asked for, it can't be asked for again or cancelled
        $this->page($staff, $lost)->assertSee('GC payment in approval')->assertSee($request->reference_no)->call('startCancel')->assertStatus(400);
        $this->assertSame(400, $this->refused(fn () => PaymentRequest::askForGreenCards($staff, 'replacement', [$lost->id], [$lost->id => 60])));

        $this->transfer($request, $finance);
        $this->page($staff, $lost)->assertSee('To process GC/TP')->call('startStep')->set('actionDate', today()->subDay()->toDateString())->call('process')->assertHasErrors('actionDate')
            ->set('actionDate', today()->toDateString())->call('process')->assertHasNoErrors()->assertSee('To record TP CIDB');
        $this->assertSame(['gc_processed', null, 'open'], [$lost->fresh()->stage, $lost->fresh()->proforma_invoice, $newPassport->fresh()->stage]);

        // The invoice of both, with the receipt, on the payment request: the one not processed yet is now
        Livewire::actingAs($staff)->test(PaymentRequestShow::class, ['paymentRequest' => $request->fresh()])->assertSee('Green card replacements')
            ->call('startProof')->assertCount('proofFor', 2)->set('proformaInvoice', 'PFHQP26120000001')
            ->set('incoming', [UploadedFile::fake()->create('CIDB receipt.pdf', 120, 'application/pdf')])->call('saveProof')->assertHasNoErrors();
        $this->assertSame([['gc_processed', 'PFHQP26120000001'], ['gc_processed', 'PFHQP26120000001'], 'Completed'],
            [[$lost->fresh()->stage, $lost->fresh()->proforma_invoice], [$newPassport->fresh()->stage, $newPassport->fresh()->proforma_invoice], $request->fresh()->stageLabel()]);

        $validUntil = today()->addYear();
        $this->page($staff, $lost)->call('startStep')->call('recordTp')->assertHasErrors(['cardValidUntil' => 'required'])
            ->set('cardValidUntil', today()->toDateString())->call('recordTp')->assertHasErrors(['cardValidUntil' => 'after'])
            ->set('cardValidUntil', $validUntil->toDateString())->call('recordTp')->assertHasNoErrors()->assertSee('Completed');
        $this->assertSame(['completed', true, true], [$lost->fresh()->stage, $aung->fresh()->green_card_expires_at->isSameDay($validUntil), $kyaw->fresh()->green_card_expires_at->isSameDay(today()->addMonths(8))]);
        $this->page($staff, $lost)->call('startStep')->assertStatus(400);
    }

    public function test_a_request_rejected_or_cancelled_leaves_it_to_be_asked_for_again(): void
    {
        $contractor = $this->contractor();
        $staff = $this->staff();
        $this->finance();
        $replacement = $this->replace($staff, $contractor, 'lost', $this->worker($contractor, 'Aung Min'))->sole();
        $request = PaymentRequest::askForGreenCards($staff, 'replacement', [$replacement->id], [$replacement->id => 60])->sole();

        Livewire::actingAs($staff)->test(PaymentRequestShow::class, ['paymentRequest' => $request])->call('startCancel')->set('cancelReason', 'Wrong amount')->call('cancel')->assertHasNoErrors();
        $this->assertSame('To request GC payment', $replacement->fresh()->stageLabel());
        $this->assertTrue($replacement->fresh()->canCancel());
        $this->assertCount(1, PaymentRequest::askForGreenCards($staff, 'replacement', [$replacement->id], [$replacement->id => 65]));
    }

    // ----- Found -----

    public function test_the_list_and_payment_requests_find_it(): void
    {
        [$mega, $seri] = [$this->contractor(), $this->contractor('Seri Padu Bhd.')];
        $staff = $this->staff();
        $lost = $this->replace($staff, $mega, 'lost', $this->worker($mega, 'Aung Min'))->sole();
        $newPassport = $this->replace($staff, $seri, 'new_passport', $this->worker($seri, 'Kyaw Zin'))->sole();

        $list = Livewire::actingAs($staff)->test(Index::class)->assertSee('Aung Min')->assertSee('Kyaw Zin');
        foreach (['search' => 'Seri Padu', 'reason' => 'new_passport'] as $filter => $value) {
            $list->set($filter, $value)->assertSee('Kyaw Zin')->assertDontSee('Aung Min')->call('clearFilters');
        }
        $list->set('status', 'completed')->assertSee('No green card replacements found');

        [$first, $second] = collect([$lost, $newPassport])->map(fn (GreenCardReplacement $r) => PaymentRequest::askForGreenCards($staff, 'replacement', [$r->id], [$r->id => $r->fee()])->sole())->all();
        Livewire::actingAs($staff)->test(PaymentRequestIndex::class)->set('search', $lost->workorder_no)->assertSee($first->reference_no)->assertDontSee($second->reference_no)
            ->call('clearFilters')->set('kind', 'replacement')->set('contractorId', (string) $seri->id)->assertSee($second->reference_no)->assertDontSee($first->reference_no);
    }

    // ----- Who -----

    public function test_only_those_with_renewal_open_it_and_view_only_users_change_nothing(): void
    {
        $contractor = $this->contractor();
        $staff = $this->staff();
        $replacement = $this->replace($staff, $contractor, 'lost', $this->worker($contractor, 'Aung Min'))->sole();
        $viewer = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['renewal'], 'view_only_modules' => ['renewal']]);
        $outsider = User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['labour']]);

        foreach (['green-cards.index' => [], 'green-cards.show' => $replacement, 'green-cards.create' => []] as $route => $of) {
            $this->actingAs($staff)->get(route($route, $of))->assertOk();
            $this->actingAs($outsider)->get(route($route, $of))->assertForbidden();
        }
        $this->actingAs($viewer)->get(route('green-cards.create'))->assertForbidden();
        $this->actingAs($viewer)->get(route('green-cards.show', $replacement))->assertOk()->assertDontSee('Cancel replacement')->assertDontSee('Request green card payment');
        $this->page($viewer, $replacement)->call('cancel')->assertForbidden();
        $this->assertSame('open', $replacement->fresh()->stage);
    }

    public function test_the_demo_seeder_makes_one_at_each_step_once(): void
    {
        $this->staff();
        $this->finance();
        User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        foreach (range(1, 7) as $i) {
            $this->worker($this->contractor("Contractor {$i}"), "Worker {$i}");
        }

        $this->seed(GreenCardReplacementSeeder::class);
        $this->seed(GreenCardReplacementSeeder::class);

        $this->assertEqualsCanonicalizing(['Completed', 'Completed', 'Cancelled', 'To record TP CIDB', 'To process GC/TP', 'GC payment in approval', 'To request GC payment'],
            GreenCardReplacement::all()->map->stageLabel()->all());
    }

    public function test_the_renewal_dashboard_lists_replacements_not_asked_for_with_the_renewals_of_the_workers_kind(): void
    {
        $contractor = $this->contractor();
        $staff = $this->staff();
        [$normal, $outsource] = $this->replace($staff, $contractor, 'new_passport', $this->worker($contractor, 'Aung Min'), $this->worker($contractor, 'Karim Mia', 'outsource'))->all();
        $shown = fn (string $kind) => array_map(fn (array $row) => [$row['workorder_no'], $row['note'], $row['request_url']], PaymentsToRequest::of($kind)['green_card']['rows']);

        $this->assertSame([[$normal->workorder_no, 'Replacement', $normal->paymentPage()]], $shown('plks'));
        $this->assertSame([[$outsource->workorder_no, 'Replacement', $outsource->paymentPage()]], $shown('outsource'));

        PaymentRequest::askForGreenCards($staff, 'replacement', [$normal->id], [$normal->id => '35']);
        $this->assertSame([], $shown('plks'));
    }
}
