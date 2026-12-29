<?php

namespace App\Models\Concerns;

use App\Models\Contractor;
use App\Models\PaymentAdvice;
use App\Models\PermitRenewal;
use App\Models\Receipt;
use App\Models\User;
use App\Support\AdvisedWork;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * An application the contractor pays for first: a PLKS renewal or a VDR batch. Operation issue its payment advice from
 * its page, one at a time, or use one issued to the contractor before there was an application. The model has MODULE and a
 * receipt_no, can be marked done (CanBeMarkedDone), and says below what the advice is for.
 */
trait HasPaymentAdvices
{
    abstract public function advisedWork(): AdvisedWork;

    abstract public function advisedContractor(): Contractor;

    /** What it is called on its page: "renewal", "batch". */
    abstract public function advisedAs(): string;

    abstract protected function logDone(string $text, string $by): void;

    /** Newest first; the withdrawn ones too. */
    public function paymentAdvices(): MorphMany
    {
        return $this->morphMany(PaymentAdvice::class, 'subject')->latest('number');
    }

    /** The one it is to be paid on, or was. */
    public function currentAdvice(): ?PaymentAdvice
    {
        return $this->paymentAdvices->first(fn (PaymentAdvice $advice): bool => $advice->withdrawn_at === null);
    }

    /** Why it needs no payment advice, or null. */
    public function needsNoAdvice(): ?string
    {
        return match (true) {
            $this instanceof PermitRenewal && $this->isFromEclab() => 'It came from e-CLAB, where the contractor pays.',
            (bool) $this->receipt_no => "Paid with receipt {$this->receipt_no}.",
            $this->hasEnded() => "The {$this->advisedAs()} has ended.",
            $this->isToCloseOff() => "The {$this->advisedAs()} was rejected in approval.",
            default => null,
        };
    }

    /**
     * The contractor's advices of its payment type issued before there was an application, by Operation or Finance, and
     * not used for one yet: this may be the application. Not one paid with a receipt keyed in on another application, nor
     * one for other workers. Those for as many workers, from the same country, come first.
     *
     * @return Collection<int, PaymentAdvice>
     */
    public function advicesToUse(): Collection
    {
        if ($this->currentAdvice() || $this->needsNoAdvice()) {
            return new Collection;
        }

        $work = $this->advisedWork();

        return PaymentAdvice::whereNull('subject_id')->whereNull('withdrawn_at')
            ->where('payment_type', $work->paymentType)->where('contractor_id', $this->advisedContractor()->id)
            ->whereDoesntHave('receipt', fn (Builder $query) => $query->whereIn('receipt_no', static::whereNotNull('receipt_no')->select('receipt_no')))
            ->where(fn (Builder $query) => $query->whereDoesntHave('workers')->orWhereHas('workers', fn (Builder $q) => $q->whereKey($work->workerIds)))
            ->with('receipt')->latest('number')->limit(10)->get()
            ->sortByDesc(fn (PaymentAdvice $advice): bool => $work->matches($advice->workers_count, $advice->country))->take(3)->values();
    }

    /** What happened to its payment advice, in its tracking log. */
    public function logPaymentAdvice(string $text, string $by): void
    {
        $this->logDone($text, $by);
    }

    /**
     * Finance issued $receipt from its payment advice, or the advice now used for it has one: its receipt no. is filled in,
     * with what else it keeps of a receipt (keptOfReceipt).
     * One staff keyed in before stays, and so does a locked record as it is.
     */
    public function fillInReceipt(Receipt $receipt, string $adviceNo, User $by): void
    {
        $now = static::lockForUpdate()->findOrFail($this->id);
        if ($now->isDone() || $now->receipt_no === $receipt->receipt_no) {
            return;
        }

        if (trim((string) $now->receipt_no) !== '') {
            $this->logPaymentAdvice("Receipt {$receipt->receipt_no} issued from payment advice {$adviceNo}. The receipt no. keyed in before, {$now->receipt_no}, stays.", $by->name);

            return;
        }

        $this->update(['receipt_no' => $receipt->receipt_no] + $this->keptOfReceipt($receipt));
        $this->logPaymentAdvice("Official receipt no. {$receipt->receipt_no} filled in from payment advice {$adviceNo}.", $by->name);
    }

    /** Whether its receipt no. is that of $receipt, issued from its payment advice: it comes off when Finance cancel the receipt, unless the record is locked. */
    public function losesReceiptNo(Receipt $receipt): bool
    {
        return ! $this->isDone() && $this->receipt_no === $receipt->receipt_no && (bool) $receipt->paymentAdvice?->subject?->is($this);
    }

    /** Finance changed the fees of $receipt: what is kept of it here follows, if it has its no. */
    public function followReceipt(Receipt $receipt): void
    {
        if (static::lockForUpdate()->findOrFail($this->id)->losesReceiptNo($receipt)) {
            $this->update($this->keptOfReceipt($receipt));
        }
    }

    /**
     * What it keeps of its receipt besides the no., filled in and taken off with it: columns and their values, empty ones
     * for no receipt.
     *
     * @return array<string, mixed>
     */
    protected function keptOfReceipt(?Receipt $receipt): array
    {
        return [];
    }

    /** Finance cancelled $receipt: the application waits for payment again, and for the no. of the next one. */
    public function takeOffReceipt(Receipt $receipt, User $by): void
    {
        if (static::lockForUpdate()->findOrFail($this->id)->losesReceiptNo($receipt)) {
            $this->update(['receipt_no' => null] + $this->keptOfReceipt(null));
            $this->logPaymentAdvice("Official receipt no. {$receipt->receipt_no} taken off: Finance cancelled the receipt. Reason: {$receipt->cancel_reason}", $by->name);
        }
    }

    /** Whether $user issues its payment advice now. */
    public function canIssueAdvice(User $user): bool
    {
        return $user->canEdit(self::MODULE) && ! $this->currentAdvice() && ! $this->needsNoAdvice() && ! $this->advisedWork()->problem();
    }
}
