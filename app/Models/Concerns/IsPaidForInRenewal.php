<?php

namespace App\Models\Concerns;

use App\Models\PaymentRequest;
use App\Models\PaymentRequestWorker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A worker in a renewal (PLKS or outsource) and what CLAB pays for them on the way to a new permit (PaymentRequest): the
 * Lanjutan, once they are submitted to FWCMS/JIM, which JIM's result waits for; and the green card, which staff pay CIDB
 * with their own money as they process it, then claim back, so nothing waits for it (the user, 30 Dec 2026). One already
 * past a step when SKIM began to ask for it goes on without it (without_lanjutan, without_gc). The model has a
 * RESULT_STAGE, the stage Immigration's result leaves a renewed worker at.
 */
trait IsPaidForInRenewal
{
    /** The payment requests they are on in this renewal, each kind of them; pivot->proforma_invoice is a green card's. */
    public function paymentRequests(): BelongsToMany
    {
        return $this->belongsToMany(PaymentRequest::class, 'payment_request_workers')->using(PaymentRequestWorker::class)->withPivot('proforma_invoice');
    }

    /** What comes next for them, a NEXT_ACTIONS key of their renewal: the one of their stage, or the next for a step they go on without. */
    public function nextStep(): ?string
    {
        return match (true) {
            $this->stage === 'submitted' && $this->without_lanjutan => 'paid',
            $this->stage === self::RESULT_STAGE && $this->without_gc => 'gc_processed',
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

    /**
     * Those whose green card staff can claim back: processed, not paid by the employer, and on no request for it that isn't
     * rejected or cancelled. The renewal may have ended since: the money is still owed.
     *
     * @return Builder<static>
     */
    public static function greenCardsToClaim(): Builder
    {
        return static::query()->whereNotNull('gc_processed_at')->where('gc_by_employer', false)
            ->whereDoesntHave('paymentRequests', fn (Builder $request) => $request->where('purpose', 'green_card')->whereNotIn('payment_requests.status', PaymentRequest::DROPPED_STAGES));
    }

    /** Whether their green card is one to claim back (greenCardsToClaim()). */
    public function hasGreenCardToClaim(): bool
    {
        return $this->gc_processed_at !== null && ! $this->gc_by_employer && ! $this->hasPaymentFor('green_card');
    }

    /** Whether a request for $purpose can take them now: Lanjutan once submitted to FWCMS/JIM, or a green card to claim back. Never twice for one purpose. */
    protected function isWaitingToBePaidFor(string $purpose): bool
    {
        return match ($purpose) {
            'lanjutan' => $this->nextStep() === 'submitted' && $this->outcome === null && ! $this->hasPaymentFor($purpose),
            'green_card' => $this->hasGreenCardToClaim(),
            default => false,
        };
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

    /** The CIDB proforma invoice their green card was paid on: the one on the claim, or else the one keyed in when it was processed, if any. */
    public function proformaInvoice(): ?string
    {
        return $this->paymentFor('green_card')?->pivot->proforma_invoice ?? $this->proforma_invoice;
    }

    /** "PFHQP26120001234 · Processed 20 Dec 2026", "Paid by the employer"…: their green card once processed, or null. */
    public function greenCardDetail(): ?string
    {
        return $this->gc_processed_at
            ? implode(' · ', array_filter([$this->proformaInvoice(), $this->gc_by_employer ? 'Paid by the employer' : 'Processed '.$this->gc_processed_at->format('d M Y')]))
            : null;
    }
}
