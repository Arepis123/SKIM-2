<?php

namespace App\Models;

use App\Models\Concerns\GoesForApproval;
use App\Notifications\PaymentRequestNotice;
use App\Support\StatusLists;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * A payment request (the legacy "Payment request form for Immigration"): an outsource renewal's workers to pay for, a
 * FOMEMA checkup, a FOMEMA appeal, or Lanjutan (the permit extension). A checkup is a set amount a worker with a
 * convenience fee a request; an appeal is each worker's own amount, by the tests FOMEMA ask for; Lanjutan is one amount
 * a worker, keyed in (the user, 23 Dec 2026); the checkup's amount and fee are kept in Configuration > Renewal > FOMEMA Fees. Each worker's amount is kept with them on the request (the pivot's
 * amount), the fee on the request. One request is at most LIMIT (CLAB's rule), so the workers are split over as many
 * as it takes (split()); a worker is never on two requests for one purpose (those cancelled or rejected aside). Every approval is
 * in SKIM, with no printed sign-off (the user, 19 Dec 2026): asking for one sends it to its purpose's approval steps
 * (GoesForApproval; Configuration > Approval Steps has three kinds of payment). At first FOMEMA is approved by Finance,
 * Lanjutan by Operation, Finance, HOU Operation (the form's General Manager) and the CEO. One returned for correction
 * is sent again as it is, or cancelled for another; one rejected ends like one cancelled. Once approved, Finance pay it and those on the Mark as paid list mark
 * it paid (StatusLists); a paid Lanjutan moves its workers on to the ePass.
 */
class PaymentRequest extends Model
{
    use GoesForApproval;

    protected $guarded = [];

    /** The module (User::MODULES) its staff open. */
    public const MODULE = 'renewal';

    /** The most one payment request may be for, in RM (the user, 19 Dec 2026). */
    public const LIMIT = 50000;

    /**
     * amount: 'set' (SET_AMOUNTS, with REQUEST_FEES), 'each' (keyed in a worker) or 'same' (one amount a worker, keyed in).
     * choice: a FOMEMA payment's kind, chosen in its modal (FOMEMA_PURPOSES).
     */
    public const PURPOSES = [
        'fomema' => ['label' => 'FOMEMA checkup', 'choice' => 'Checkup', 'description' => 'The FOMEMA medical checkup of workers registered on FOMEMA', 'amount' => 'set'],
        'fomema_appeal' => ['label' => 'FOMEMA appeal', 'choice' => 'Appeal', 'description' => 'An appeal checkup for workers FOMEMA found unfit', 'amount' => 'each'],
        'lanjutan' => ['label' => 'Lanjutan', 'description' => 'The permit extension, paid to Immigration by FPX on FWCMS', 'amount' => 'same'],
    ];

    /** The setting holding the amount a worker, in RM, of a purpose whose amount is set: a FOMEMA checkup (Configuration > Renewal > FOMEMA Fees). */
    public const SET_AMOUNTS = ['fomema' => Setting::FOMEMA_CHECKUP_FEE];

    /** The setting holding the fee on each request, in RM: FOMEMA's convenience fee on a checkup application (Configuration > Renewal > FOMEMA Fees). */
    public const REQUEST_FEES = ['fomema' => Setting::FOMEMA_CONVENIENCE_FEE];

    /** The amount a worker until one is keyed in; after that, the last one keyed in. Legacy's Lanjutan requests were RM 2,055 a worker. */
    public const DEFAULT_AMOUNTS = ['lanjutan' => 2055];

    /** The purposes paid to FOMEMA, asked for from one FOMEMA button, a checkup or an appeal chosen in the modal: their workers are often one contractor's at a time. */
    public const FOMEMA_PURPOSES = ['fomema', 'fomema_appeal'];

    public const STAGES = [
        'draft' => ['label' => 'Returned', 'color' => 'red'],
        'in_approval' => ['label' => 'In approval', 'color' => 'amber'],
        'approved' => ['label' => 'Approved, to pay', 'color' => 'teal'],
        'paid' => ['label' => 'Paid', 'color' => 'green'],
        'rejected' => ['label' => 'Rejected', 'color' => 'red'],
        'cancelled' => ['label' => 'Cancelled', 'color' => 'zinc'],
    ];

    /** A request in these is still open: its workers can't be on another for the purpose. */
    public const OPEN_STAGES = ['draft', 'in_approval', 'approved'];

    /** A request in these ended without being paid: as if it was never asked for, so its workers can be on another. */
    public const DROPPED_STAGES = ['rejected', 'cancelled'];

    protected function casts(): array
    {
        return ['amount_per_worker' => 'decimal:2', 'fee' => 'decimal:2', 'total_amount' => 'decimal:2', 'paid_at' => 'date', 'cancelled_at' => 'date'];
    }

    public function renewal(): BelongsTo
    {
        return $this->belongsTo(OutsourceRenewal::class, 'outsource_renewal_id');
    }

    /** The contractor whose workers it is for, when they are all one contractor's (CLAB included). */
    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class)->withoutGlobalScope(Contractor::NOT_CLAB);
    }

    /** "Mega Bina Sdn. Bhd.", "CLAB", or null for workers of more than one contractor. */
    public function contractorName(): ?string
    {
        return $this->contractor?->isClab() ? 'CLAB' : $this->contractor?->name;
    }

    /** The workers, each with their amount on the request (pivot->amount). */
    public function workers(): BelongsToMany
    {
        return $this->belongsToMany(OutsourceRenewalWorker::class, 'payment_request_workers')->using(PaymentRequestWorker::class)->withPivot('amount')->orderBy('name');
    }

    /** Requests approved and to pay, for $user to mark paid: on the Mark as paid list, or a Super Admin. */
    public function scopeToPayBy(Builder $query, User $user): Builder
    {
        return StatusLists::allows('payment.mark_paid', $user) ? $query->where('payment_requests.status', 'approved') : $query->whereRaw('1 = 0');
    }

    /** Requests in approval that wait for $user's decision, as an approver or their stand-in. */
    public function scopeWaitingForDecisionBy(Builder $query, User $user): Builder
    {
        return $query->where('payment_requests.status', 'in_approval')
            ->whereHas('approvalRequests', fn (Builder $request) => $request->waitingForDecisionBy($user));
    }

    /** "PR-2612-00001": the next number this month. */
    public static function nextReferenceNo(?CarbonInterface $on = null): string
    {
        $prefix = 'PR-'.($on ?? now())->format('ym').'-';
        $last = static::where('reference_no', 'like', $prefix.'%')->max('reference_no');
        $next = $last ? (int) substr($last, -5) + 1 : 1;

        return $prefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }

    /** The setting that remembers the last amount a worker keyed in for $purpose. */
    public static function amountSetting(string $purpose): string
    {
        return "payment_request.amount.{$purpose}";
    }

    /** The amount a worker to offer for $purpose: the last keyed in, or DEFAULT_AMOUNTS. */
    public static function defaultAmount(string $purpose): ?float
    {
        $amount = Setting::valueOf(self::amountSetting($purpose)) ?? self::DEFAULT_AMOUNTS[$purpose] ?? null;

        return $amount !== null ? (float) $amount : null;
    }

    /** The amount a worker of $purpose when it is set (SET_AMOUNTS, as Configuration has it now), else null: it is keyed in. */
    public static function setAmount(string $purpose): ?float
    {
        return isset(self::SET_AMOUNTS[$purpose]) ? (float) Setting::valueOf(self::SET_AMOUNTS[$purpose]) : null;
    }

    /** The fee on each request for $purpose (REQUEST_FEES, as Configuration has it now), or 0. */
    public static function requestFee(string $purpose): float
    {
        return isset(self::REQUEST_FEES[$purpose]) ? (float) Setting::valueOf(self::REQUEST_FEES[$purpose]) : 0.0;
    }

    /** Whether each worker's amount for $purpose is keyed in on its own (a FOMEMA appeal). */
    public static function amountsVary(string $purpose): bool
    {
        return (self::PURPOSES[$purpose]['amount'] ?? null) === 'each';
    }

    /**
     * The workers' amounts split over requests: in order, as many on one as keep it, with $fee, within LIMIT.
     *
     * @param  array<int|string, float>  $amounts  each worker's amount, by any key
     * @return list<list<int|string>> the keys of $amounts on each request
     */
    public static function split(array $amounts, float $fee): array
    {
        $requests = [];
        $keys = [];
        $total = $fee;
        foreach ($amounts as $key => $amount) {
            if ($keys !== [] && round($total + $amount, 2) > self::LIMIT) {
                $requests[] = $keys;
                $keys = [];
                $total = $fee;
            }
            $keys[] = $key;
            $total += $amount;
        }

        return $keys === [] ? $requests : [...$requests, $keys];
    }

    public function purposeLabel(): string
    {
        return self::PURPOSES[$this->purpose]['label'] ?? $this->purpose;
    }

    /** "RM 49,320.00". */
    public function amountLabel(): string
    {
        return 'RM '.number_format((float) $this->total_amount, 2);
    }

    /** "RM 223.56 each + RM 3.00 fee", "RM 2,055.00 each", or "Each worker's own amount" when they differ. */
    public function amountDetail(): string
    {
        $each = $this->amount_per_worker !== null ? 'RM '.number_format((float) $this->amount_per_worker, 2).' each' : 'Each worker\'s own amount';

        return $each.((float) $this->fee > 0 ? ' + RM '.number_format((float) $this->fee, 2).' fee' : '');
    }

    /** In approval, by the step it waits at: "Pending Finance". */
    public function stageLabel(): string
    {
        $step = $this->isInApproval() ? $this->approvalRequest?->currentStep() : null;

        return $step?->waitingLabel() ?? self::STAGES[$this->status]['label'] ?? ucfirst($this->status);
    }

    public function stageColor(): string
    {
        return self::STAGES[$this->status]['color'] ?? 'zinc';
    }

    /** Returned for correction: to send again, or cancel. */
    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isInApproval(): bool
    {
        return $this->status === 'in_approval';
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STAGES, true);
    }

    /** Rejected or cancelled: its workers can go on another request. */
    public function isDropped(): bool
    {
        return in_array($this->status, self::DROPPED_STAGES, true);
    }

    /** Approved and not paid: the Mark as paid list's members (StatusLists), or a Super Admin, mark it paid once they pay it. */
    public function canMarkPaid(User $user): bool
    {
        return $this->status === 'approved' && StatusLists::allows('payment.mark_paid', $user);
    }

    /** Paid on $on ($paymentRef: the FPX or bank ref., if any). A Lanjutan payment moves its workers on to the ePass. */
    public function markPaid(User $by, CarbonInterface $on, ?string $paymentRef): void
    {
        abort_unless($this->canMarkPaid($by) && $this->renewal->paymentsGoOn(), 403);
        $paymentRef = trim((string) $paymentRef) ?: null;

        DB::transaction(function () use ($by, $on, $paymentRef) {
            $this->update(['status' => 'paid', 'paid_at' => $on, 'paid_by' => $by->name, 'payment_ref' => $paymentRef]);
            $this->logEvent('Paid'.($paymentRef ? " (ref. {$paymentRef})" : '').'.', $by->name);
            if ($this->purpose === 'lanjutan') {
                $this->renewal->lanjutanPaid($this, $by, $on);
            }
            $this->closeNotices();
        });
    }

    /** Still open, by staff who may change the module. */
    public function canCancel(User $user): bool
    {
        return $this->isOpen() && $user->canEdit(self::MODULE) && $this->renewal->paymentsGoOn();
    }

    /**
     * Cancelled before it is paid: its workers can go on another request. Its approval request not yet decided is
     * withdrawn. Checked under the lock, as an approver may decide it at the same time; an approved one can be cancelled too.
     */
    public function cancel(User $by, string $reason): void
    {
        $reason = trim($reason);

        ApprovalRequest::locking($this, function (self $request) use ($by, $reason): void {
            abort_unless($request->isOpen(), 400);
            ApprovalRequest::withdrawFor($request);
            $request->update(['status' => 'cancelled', 'cancelled_at' => today(), 'cancelled_by' => $by->name, 'cancel_reason' => $reason]);
            $request->logEvent("Cancelled: {$reason}", $by->name);
            $request->closeNotices();
        });
        $this->refresh();
    }

    // ----- Approval (GoesForApproval) -----

    /** Its kind of application goes by its purpose: a FOMEMA checkup, a FOMEMA appeal and Lanjutan each have their steps. */
    public function approvalFlowType(): string
    {
        return "payment_{$this->purpose}";
    }

    /** Why one just asked for, or returned, can't be sent for approval, or null. */
    public function sendProblem(): ?string
    {
        return $this->workers()->doesntExist() ? 'The request has no workers.' : $this->limitProblem();
    }

    /**
     * Sent for approval by $by, when it is asked for, or again once returned. Checked under the lock, so it is sent once.
     *
     * @return ?string Why it wasn't sent, or null once it is.
     */
    public function sendForApproval(User $by): ?string
    {
        $why = ApprovalRequest::locking($this, function (self $request) use ($by): ?string {
            if (! $request->isDraft()) {
                return "{$request->approvalName()} is “{$request->stageLabel()}” now.";
            }
            if ($problem = $request->sendProblem()) {
                return $problem;
            }

            $request->update(['status' => 'in_approval']);
            $round = ApprovalRequest::send($request, $by)->round;
            $request->logEvent($round > 1 ? "Sent for approval again (round {$round})." : 'Sent for approval.', $by->name);
            $request->closeNotices();

            return null;
        });
        $this->refresh();

        return $why;
    }

    public function approvalCheck(): ?string
    {
        return $this->isInApproval() ? $this->limitProblem() : 'The payment request is no longer waiting for approval.';
    }

    private function limitProblem(): ?string
    {
        return (float) $this->total_amount > self::LIMIT ? 'One payment request is at most RM '.number_format(self::LIMIT).'.' : null;
    }

    /** Each decision is kept on the renewal's tracking log. Whoever asked hears of it from the approval request itself. */
    public function stepDecided(ApprovalRequestStep $step): void
    {
        $this->logEvent($step->decisionLabel().($step->note ? ($step->outcome === 'approved' ? '. ' : ': ').$step->note : '.'), (string) $step->deciderLabel());
    }

    /** Those who mark it paid are told, the approver too if they are one of them: paying it is what they do next. */
    public function approvedByAll(User $by, ?string $note): void
    {
        $this->update(['status' => 'approved']);
        Notification::send(StatusLists::members('payment.mark_paid'), new PaymentRequestNotice($this, "{$this->approvalName()} approved, to pay",
            "{$this->summaryLine()} Next: ".($this->purpose === 'lanjutan' ? 'pay it by FPX on FWCMS' : 'pay it').', then mark it paid.', 'green'));
    }

    /** It ends like one cancelled, with nothing to undo: its workers can go on another request. */
    public function rejectedInApproval(User $by, string $note): void
    {
        $this->update(['status' => 'rejected']);
        $this->closeNotices();
    }

    public function onceRejected(): ?string
    {
        return $this->renewal->isOpen() ? "Its workers can go on another request, on the renewal's Payment Requests tab." : null;
    }

    /** Nothing in it can be changed, so one no longer wanted is cancelled instead. */
    public function canBeTakenBack(): bool
    {
        return false;
    }

    /** One returned waits to be sent again, or cancelled. */
    public function backToDraft(): void
    {
        $this->update(['status' => 'draft']);
    }

    public function howToSendAgain(): string
    {
        return "send it for approval again on the renewal's Payment Requests tab, or cancel it and ask again";
    }

    public function approvalName(): string
    {
        return "Payment request {$this->reference_no}";
    }

    /** "Lanjutan, RM 49,320.00 for 24 workers (outsource renewal 100260/12/26).", "FOMEMA checkup, … for 2 workers of Mega Bina Sdn. Bhd. (…)". */
    public function summaryLine(): string
    {
        return "{$this->purposeLabel()}, {$this->amountLabel()} for {$this->workers_count} ".str('worker')->plural($this->workers_count)
            .(($contractor = $this->contractorName()) ? " of {$contractor}" : '')
            ." (outsource renewal {$this->renewal->workorder_no}).";
    }

    private function logEvent(string $remarks, string $by): void
    {
        OutsourceRenewalLog::event($this->renewal, "Payment request {$this->reference_no}: {$remarks}", $by);
    }

    /** Once someone acts, the notices about what was waiting are done with. */
    private function closeNotices(): void
    {
        DatabaseNotification::query()->where('type', PaymentRequestNotice::class)->where('data->payment_request_id', $this->id)->whereNull('read_at')->update(['read_at' => now()]);
    }
}
