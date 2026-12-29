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
 * A renewal (PLKS or outsource) whose workers CLAB pays for on the way: Lanjutan, then the green card, once processed with
 * CIDB (IsPaidForInRenewal). The payment requests are asked for, approved and marked paid in Renewal > Payment Requests;
 * this is what happens to the workers here. The model has NEXT_ACTIONS, workersAt(), forWhom() and syncStage(), and
 * AFTER_LANJUTAN, what its workers wait for once Lanjutan is paid.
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
        return collect(['submitted' => 'lanjutan', 'gc_processed' => 'green_card'])
            ->first(fn (string $purpose, string $step) => $this->workersAtStep($step)->contains(fn (OutsourceRenewalWorker|PermitRenewalWorker $worker) => $worker->isReadyFor($step)));
    }

    /** A new payment request for $purpose (PaymentRequest::PURPOSES), with this renewal chosen. */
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
     * The green card renewal of the workers in $ids was processed with CIDB, on $proformaInvoice if known: CLAB pays it on a
     * payment request, unless the employer does ($byEmployer), and only then is the TP to come.
     *
     * @param  list<int|string>  $ids  renewal worker IDs
     */
    public function processGreenCards(User $by, CarbonInterface $on, ?string $proformaInvoice, bool $byEmployer, array $ids): void
    {
        $workers = $this->workersAt($this->workers()->getRelated()::RESULT_STAGE, $ids);
        $proformaInvoice = trim((string) $proformaInvoice) ?: null;

        DB::transaction(function () use ($by, $on, $proformaInvoice, $byEmployer, $workers) {
            $workers->each->update(['stage' => 'gc_processed', 'gc_processed_at' => $on, 'gc_processed_by' => $by->name,
                'proforma_invoice' => $proformaInvoice, 'gc_by_employer' => $byEmployer]);
            $this->syncStage($by, $on, 'Processed GC/TP'.$this->forWhom($workers)
                .($proformaInvoice ? ", proforma invoice {$proformaInvoice}" : '').($byEmployer ? '. Paid by the employer.' : '.'));
        });
    }

    /** Finance paid a green card request (PaymentRequest::markPaid): the TP of its workers here can come. */
    public function greenCardPaid(PaymentRequest $request, User $by, CarbonInterface $on): void
    {
        $workers = $this->workers()->whereIn('id', $request->renewalWorkerIds())->where('stage', 'gc_processed')->get();

        if ($workers->isNotEmpty()) {
            $workers->each->update(['gc_paid_at' => $on]);
            $this->load('workers');
            $this->syncStage($by, $on, "Green card paid ({$request->reference_no})".$this->forWhom($workers).'. Waiting for the TP CIDB.');
        }
    }
}
