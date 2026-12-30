<?php

namespace App\Models\Concerns;

use App\Models\PaymentRequest;
use App\Models\PaymentRequestWorker;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A worker in a renewal (PLKS or outsource) and what CLAB pays for them on the way to a new permit (PaymentRequest): the
 * Lanjutan, once they are submitted to FWCMS/JIM, which JIM's result waits for; and the green card, once their permit is
 * renewed: Finance transfer the money to the staff who ask for it, who then pay CIDB in CIMS (Processed GC/TP; the user,
 * 30 Dec 2026), unless the employer pays. One already past a step when SKIM began to ask for it goes on without it
 * (without_lanjutan, without_gc). The model has a RESULT_STAGE, the stage Immigration's result leaves a renewed worker at.
 */
trait IsPaidForInRenewal
{
    /** The payment requests they are on in this renewal, each kind of them. */
    public function paymentRequests(): BelongsToMany
    {
        return $this->belongsToMany(PaymentRequest::class, 'payment_request_workers')->using(PaymentRequestWorker::class);
    }

    /**
     * What comes next for them, a NEXT_ACTIONS key of their renewal: the one of their stage, or the next for a step they go
     * on without. With the money for their green card transferred, which is no stage of its own, that is gc_transferred.
     */
    public function nextStep(): ?string
    {
        return match (true) {
            $this->stage === 'submitted' && $this->without_lanjutan => 'paid',
            $this->stage === self::RESULT_STAGE && $this->without_gc => 'gc_processed',
            $this->stage === self::RESULT_STAGE && $this->greenCardTransferredOn() !== null => 'gc_transferred',
            default => $this->stage,
        };
    }

    /** Whether a payment request for $purpose (PaymentRequest::PURPOSES) is on them, not rejected or cancelled. */
    public function hasPaymentFor(string $purpose): bool
    {
        return $this->paymentFor($purpose) !== null;
    }

    /** The latest request for $purpose not rejected or cancelled, if any. */
    public function paymentFor(string $purpose): ?PaymentRequest
    {
        return $this->paymentRequests->filter(fn (PaymentRequest $request) => $request->purpose === $purpose && ! $request->isDropped())->sortByDesc('id')->first();
    }

    /** When Finance transferred the money for their green card to the staff who asked for it, or null. */
    public function greenCardTransferredOn(): ?CarbonInterface
    {
        return $this->paymentFor('green_card')?->paid_at;
    }

    /**
     * Those whose green card payment can be asked for: their permit renewed, and on no request for it that isn't rejected
     * or cancelled.
     *
     * @return Builder<static>
     */
    public static function waitingForGreenCard(): Builder
    {
        return static::query()->where('stage', self::RESULT_STAGE)->where('without_gc', false)
            ->whereHas('renewal', fn (Builder $renewal) => $renewal->inProgress())
            ->whereDoesntHave('paymentRequests', fn (Builder $request) => $request->where('purpose', 'green_card')->whereNotIn('payment_requests.status', PaymentRequest::DROPPED_STAGES));
    }

    /** Whether a request for $purpose can take them now: Lanjutan once submitted to FWCMS/JIM, the green card once their permit is renewed. Never twice for one purpose. */
    protected function isWaitingToBePaidFor(string $purpose): bool
    {
        return match ($purpose) {
            'lanjutan' => $this->nextStep() === 'submitted' && $this->outcome === null,
            'green_card' => $this->nextStep() === self::RESULT_STAGE,
            default => false,
        } && ! $this->hasPaymentFor($purpose);
    }

    /** Where their payment for $purpose stands, while they wait for it: "Lanjutan payment in approval", say. $what: "Lanjutan payment". */
    protected function paymentLabel(string $purpose, string $what): string
    {
        return match ($this->paymentFor($purpose)?->status) {
            null => "To request {$what}",
            'draft' => ucfirst($what).' returned',
            'approved' => ucfirst($what).' to pay',
            default => ucfirst($what).' in approval',
        };
    }

    /** "PFHQP26120001234 · Processed 20 Dec 2026", "Paid by the employer"…: their green card once processed, or null. */
    public function greenCardDetail(): ?string
    {
        return $this->gc_processed_at
            ? implode(' · ', array_filter([$this->proforma_invoice, $this->gc_by_employer ? 'Paid by the employer' : 'Processed '.$this->gc_processed_at->format('d M Y')]))
            : null;
    }
}
