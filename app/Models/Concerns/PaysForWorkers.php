<?php

namespace App\Models\Concerns;

use App\Models\OutsourceRenewalWorker;
use App\Models\PaymentRequest;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalWorker;
use App\Models\User;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A renewal (PLKS or outsource) whose workers CLAB pays for on the way: Lanjutan, then the green card, which staff pay CIDB
 * for with the money Finance transfer to them (IsPaidForInRenewal). The payment requests are asked for, approved and
 * marked paid in Renewal > Payment Requests; this is what happens to the workers here. The model has NEXT_ACTIONS,
 * workersAt(), forWhom() and syncStage(), and AFTER_LANJUTAN, what its workers wait for once Lanjutan is paid.
 */
trait PaysForWorkers
{
    /**
     * The renewal's workers at each step they are at (NEXT_ACTIONS), in order, with $action's for it: those who can take it,
     * those on hold (held), and those who can't yet (waiting).
     *
     * @param  Closure(string): array<string, mixed>  $action
     * @return list<array<string, mixed>>
     */
    private function stepsOf(Closure $action): array
    {
        return collect(array_keys(self::NEXT_ACTIONS))
            ->map(fn (string $step) => [$step, $this->workersAtStep($step)])
            ->filter(fn (array $at) => $at[1]->isNotEmpty())
            ->map(function (array $at) use ($action) {
                [$step, $workers] = $at;
                [$held, $going] = $workers->partition->isOnHold();
                [$ready, $waiting] = $going->partition->isReadyFor($step);

                return $action($step) + ['stage' => $step, 'workers' => $ready->values(), 'held' => $held->values(), 'waiting' => $waiting->values()];
            })->values()->all();
    }

    /** @return Collection<int, OutsourceRenewalWorker|PermitRenewalWorker> its workers whose next step is $step (NEXT_ACTIONS) */
    public function workersAtStep(string $step): Collection
    {
        return $this->workers->filter(fn (OutsourceRenewalWorker|PermitRenewalWorker $worker) => $worker->nextStep() === $step)->values();
    }

    /** The payment to ask for next, a PaymentRequest::PURPOSES key: Lanjutan or a green card some of its workers wait for, or null. */
    public function nextPayment(): ?string
    {
        return collect(['submitted' => 'lanjutan', $this->workers()->getRelated()::RESULT_STAGE => 'green_card'])
            ->first(fn (string $purpose, string $step) => $this->workersAtStep($step)->contains(fn (OutsourceRenewalWorker|PermitRenewalWorker $worker) => $worker->isReadyFor($step)));
    }

    /** A new payment request for $purpose (PaymentRequest::PURPOSES), with this renewal chosen, or its workers ticked for their green cards. */
    public function paymentPage(string $purpose): string
    {
        return route('payment-requests.create', ['type' => $this instanceof PermitRenewal ? 'plks' : 'outsource', 'for' => $purpose, 'renewal' => $this->id]);
    }

    /** Finance paid a Lanjutan request (PaymentRequest::markPaid): its workers here wait for Immigration's result. */
    public function lanjutanPaid(PaymentRequest $request, User $by, CarbonInterface $on): void
    {
        $workers = $this->workers()->whereIn('id', $request->renewalWorkerIds())->where('stage', 'submitted')->get();

        if ($workers->isNotEmpty()) {
            $workers->each->update(['stage' => 'paid', 'paid_at' => $on]);
            $this->load('workers');
            $this->syncStage($by, $on, "Lanjutan paid ({$request->reference_no})".$this->forWhom($workers).'. '.self::AFTER_LANJUTAN);
        }
    }

    /**
     * The green card renewal of the workers in $ids was processed with CIDB and paid in CIMS, on $proformaInvoice if keyed
     * in: by staff, once Finance transferred the money to them, or by the employer ($byEmployer), for workers on no payment
     * request. The TP comes next.
     *
     * @param  list<int|string>  $ids  renewal worker IDs
     */
    public function processGreenCards(User $by, CarbonInterface $on, ?string $proformaInvoice, bool $byEmployer, array $ids): void
    {
        $step = $byEmployer ? $this->workers()->getRelated()::RESULT_STAGE : 'gc_transferred';
        $workers = $this->workersAt($step, $ids);
        abort_unless($workers->every(fn (OutsourceRenewalWorker|PermitRenewalWorker $worker) => $worker->isReadyFor($step)), 400);
        $proformaInvoice = trim((string) $proformaInvoice) ?: null;

        DB::transaction(function () use ($by, $on, $proformaInvoice, $byEmployer, $workers) {
            $workers->each->update(['stage' => 'gc_processed', 'gc_processed_at' => $on, 'gc_processed_by' => $by->name,
                'proforma_invoice' => $proformaInvoice, 'gc_by_employer' => $byEmployer]);
            $this->syncStage($by, $on, 'Processed GC/TP'.$this->forWhom($workers)
                .($proformaInvoice ? ", proforma invoice {$proformaInvoice}" : '').($byEmployer ? '. Paid by the employer.' : '.'));
            $workers->load('paymentRequests')->map->paymentFor('green_card')->filter()->unique('id')->each->proofAdded();
        });
    }

    /**
     * The CIDB temporary pass (TP CIDB) is in for the workers in $ids. $validUntil, the date on it, is when their green card
     * now expires, on their record in Labour: CIDB have stopped printing the cards for now (the user, 30 Dec 2026).
     *
     * @param  list<int|string>  $ids  renewal worker IDs
     */
    public function recordTp(User $by, CarbonInterface $on, CarbonInterface $validUntil, array $ids): void
    {
        $workers = $this->workersAt('gc_processed', $ids);

        DB::transaction(function () use ($by, $on, $validUntil, $workers) {
            $workers->each->update(['stage' => 'tp_received', 'tp_received_at' => $on, 'tp_received_by' => $by->name]);
            $workers->load('labourWorker')->each(fn (OutsourceRenewalWorker|PermitRenewalWorker $worker) => $worker->labourWorker?->update(['green_card_expires_at' => $validUntil]));
            $this->syncStage($by, $on, 'CIDB temporary pass (TP CIDB) received'.$this->forWhom($workers).". Green card valid until {$validUntil->format('d M Y')}.");
        });
    }
}
