<?php

namespace App\Livewire\OutsourceRenewals;

use App\Livewire\Concerns\PicksWorkersByContractor;
use App\Models\OutsourceRenewal;
use App\Models\OutsourceRenewalWorker;
use App\Models\PaymentRequest;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Renewal > Outsource renewal > Request payment (/outsource-renewals/{renewal}/payment?for=…): a payment request for the
 * workers ticked, a contractor's at a time (PicksWorkersByContractor). A page, not a modal, as a batch is often 20
 * workers or more (the user, 23 Dec 2026). FOMEMA is a checkup (its amount and fee from Configuration) or an appeal
 * (each worker's own amount, keyed in); Lanjutan is one amount a worker, the last one offered. The requests SKIM will
 * make, split at RM 50,000, show as the workers are ticked. See OutsourceRenewal::requestPayment().
 */
#[Layout('layouts.app')]
class RequestPayment extends Component
{
    use PicksWorkersByContractor;

    public OutsourceRenewal $renewal;

    /** A PaymentRequest::PURPOSES key. */
    #[Url(as: 'for')]
    public string $purpose = 'lanjutan';

    /** Lanjutan: the amount a worker. */
    public string $amount = '';

    /** @var array<int|string, string> a FOMEMA appeal: each worker's amount, by renewal worker ID */
    public array $appealAmounts = [];

    public function mount(OutsourceRenewal $renewal): void
    {
        $this->renewal = $renewal;

        if ($renewal->hasEnded() || $renewal->isDone()) {
            $this->redirect(route('outsource-renewals.show', $renewal), navigate: true);

            return;
        }

        if (! isset(PaymentRequest::PURPOSES[$this->purpose])) {
            $this->purpose = 'lanjutan';
        }
        $this->updatedPurpose();
    }

    /** The amount a worker last used, and the workers ticked afresh: every one, unless FOMEMA's of several contractors. */
    public function updatedPurpose(): void
    {
        abort_unless(isset(PaymentRequest::PURPOSES[$this->purpose]), 400);
        $this->resetValidation();
        $amount = PaymentRequest::defaultAmount($this->purpose);
        $this->amount = $amount !== null ? number_format($amount, 2, '.', '') : '';
        unset($this->workers, $this->groups, $this->unregistered);
        $this->ticks = self::ticksFor($this->groups, ! $this->isFomema());
    }

    public function isFomema(): bool
    {
        return in_array($this->purpose, PaymentRequest::FOMEMA_PURPOSES, true);
    }

    /** @return Collection<int, OutsourceRenewalWorker> the workers who can be on a request for the purpose chosen */
    #[Computed]
    public function workers(): Collection
    {
        return $this->candidates()->filter(fn (OutsourceRenewalWorker $w) => $w->canBeInPaymentFor($this->purpose))->values();
    }

    /** @return array<string, array{name: string, workers: Collection<int, OutsourceRenewalWorker>}> */
    #[Computed]
    public function groups(): array
    {
        return self::byContractor($this->workers);
    }

    /** A FOMEMA checkup: the workers still before FWCMS, on no request, left out as not registered on FOMEMA yet. */
    #[Computed]
    public function unregistered(): int
    {
        if ($this->purpose !== 'fomema') {
            return 0;
        }

        return $this->candidates()
            ->filter(fn (OutsourceRenewalWorker $w) => $w->isBeforeFwcms() && $w->fomema_registered_at === null && ! $w->hasPaymentFor('fomema'))->count();
    }

    /**
     * What the requests would be, as SKIM splits the workers ticked at RM 50,000 a request: each one's contractor (null for
     * more than one), workers, fee and total.
     *
     * @return list<array{contractor: ?string, count: int, fee: float, total: float}>
     */
    #[Computed]
    public function plan(): array
    {
        $amounts = $this->amounts();
        $fee = PaymentRequest::requestFee($this->purpose);
        $workers = $this->workers->keyBy('id');

        return collect(PaymentRequest::split($amounts, $fee))->map(function (array $ids) use ($amounts, $fee, $workers) {
            $contractors = $workers->only($ids)->map(fn (OutsourceRenewalWorker $w) => $w->contractorName())->unique();

            return [
                'contractor' => $contractors->count() === 1 ? $contractors->first() : null,
                'count' => count($ids),
                'fee' => $fee,
                'total' => round(array_sum(array_intersect_key($amounts, array_flip($ids))) + $fee, 2),
            ];
        })->all();
    }

    public function submit()
    {
        abort_if($this->renewal->hasEnded() || $this->renewal->isDone(), 400);
        $ticked = $this->tickedIds();
        $kind = PaymentRequest::PURPOSES[$this->purpose]['amount'] ?? null;
        $most = PaymentRequest::LIMIT - PaymentRequest::requestFee($this->purpose);
        $this->validate([
            'purpose' => ['required', Rule::in(array_keys(PaymentRequest::PURPOSES))],
            'amount' => $kind === 'same' ? ['required', 'numeric', 'gt:0', 'max:'.$most] : ['nullable'],
            ...$this->tickRules($this->workers),
            ...($kind === 'each' ? collect($ticked)->mapWithKeys(fn (string $id) => ["appealAmounts.{$id}" => ['required', 'numeric', 'gt:0', 'max:'.$most]])->all() : []),
        ], [
            'ticks.*.*.in' => 'A worker ticked is on another request since. Reload the page and try again.',
            'appealAmounts.*.required' => 'Key in their amount.',
        ], ['amount' => 'amount a worker', 'appealAmounts.*' => 'amount']);

        $requests = $this->renewal->requestPayment(auth()->user(), $this->purpose, $this->amounts());

        session()->flash('toast', $requests->count() === 1
            ? "Payment request {$requests->first()->reference_no} ({$requests->first()->amountLabel()}) sent for approval."
            : "{$requests->count()} payment requests sent for approval, as one is at most RM ".number_format(PaymentRequest::LIMIT).': '.$requests->pluck('reference_no')->join(', ', ' and ').'.');

        return $this->redirect(route('outsource-renewals.show', ['renewal' => $this->renewal, 'tab' => 'payments']), navigate: true);
    }

    /** @return Collection<int, OutsourceRenewalWorker> */
    private function candidates(): Collection
    {
        return $this->renewal->workers()->with('paymentRequests', 'labourWorker.contractor', 'contractor')->get();
    }

    /**
     * @return array<int, float> each worker ticked, in the list's order => their amount: the set one, the one keyed in for
     *                           every worker, or their own (an appeal); 0 for one not keyed in
     */
    private function amounts(): array
    {
        $ticked = array_flip($this->tickedIds());
        $set = PaymentRequest::setAmount($this->purpose);

        return $this->workers->filter(fn (OutsourceRenewalWorker $w) => isset($ticked[(string) $w->id]))
            ->mapWithKeys(fn (OutsourceRenewalWorker $w) => [$w->id => round((float) match (true) {
                $set !== null => $set,
                PaymentRequest::amountsVary($this->purpose) => $this->appealAmounts[$w->id] ?? 0,
                default => $this->amount,
            }, 2)])->all();
    }

    public function render()
    {
        return view('livewire.outsource-renewals.request-payment')
            ->title(($this->isFomema() ? 'Request FOMEMA Payment' : 'Request Lanjutan Payment').' · '.$this->renewal->workorder_no);
    }
}
