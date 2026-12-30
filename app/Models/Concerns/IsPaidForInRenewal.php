<?php

namespace App\Models\Concerns;

use App\Models\PaymentRequest;
use Illuminate\Database\Eloquent\Builder;

/**
 * A worker in a renewal (PLKS or outsource) and what CLAB pays for them on the way to a new permit (PaymentRequest): the
 * Lanjutan, once they are submitted to FWCMS/JIM, which JIM's result waits for; and the green card, once their permit is
 * renewed: Finance transfer the money to the staff who ask for it, who then pay CIDB in CIMS (Processed GC/TP; the user,
 * 30 Dec 2026), unless the employer pays. One already past a step when SKIM began to ask for it goes on without it
 * (without_lanjutan, without_gc). The model has a RESULT_STAGE, the stage Immigration's result leaves a renewed worker at.
 */
trait IsPaidForInRenewal
{
    use HasPaymentRequests;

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

    /**
     * Those whose green card payment can be asked for: their permit renewed, and on no request for it that isn't rejected
     * or cancelled.
     *
     * @return Builder<static>
     */
    public static function waitingForGreenCard(): Builder
    {
        return static::notAskedFor('green_card')->where('stage', self::RESULT_STAGE)->where('without_gc', false);
    }

    /** @return Builder<static> those of renewals still being worked on who are on no request for $purpose, or only on rejected or cancelled ones */
    protected static function notAskedFor(string $purpose): Builder
    {
        return static::query()->whereHas('renewal', fn (Builder $renewal) => $renewal->inProgress())
            ->whereDoesntHave('paymentRequests', fn (Builder $request) => $request->where('purpose', $purpose)->whereNotIn('payment_requests.status', PaymentRequest::DROPPED_STAGES));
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
}
