<?php

namespace App\Models;

use App\Models\Concerns\HasApprovalChain;
use App\Notifications\PaymentRequestNotice;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * A payment request (the legacy "Payment request form for Immigration"): an outsource renewal's workers to pay for,
 * FOMEMA or Lanjutan (the permit extension), at one amount a worker. One request is at most LIMIT (CLAB's rule), so
 * the workers are split over as many as it takes; a worker is never on two requests for one purpose (cancelled ones
 * aside). Every approval is in SKIM, with no printed sign-off (the user, 19 Dec 2026): FOMEMA is approved by Finance;
 * Lanjutan goes through Operation, Finance, HOU Operation (the form's General Manager) and the CEO (CHAINS, see
 * HasApprovalChain). Once approved, Finance pay it and mark it paid; a paid Lanjutan moves its workers on to the ePass.
 */
class PaymentRequest extends Model
{
    use HasApprovalChain;

    protected $guarded = [];

    /** The module (User::MODULES) whose staff do the approval chain's steps. */
    public const MODULE = 'renewal';

    /** The most one payment request may be for, in RM (the user, 19 Dec 2026). */
    public const LIMIT = 50000;

    public const PURPOSES = [
        'fomema' => ['label' => 'FOMEMA', 'description' => 'The FOMEMA medical examination'],
        'lanjutan' => ['label' => 'Lanjutan', 'description' => 'The permit extension, paid to Immigration by FPX on FWCMS'],
    ];

    /** The amount a worker until one is keyed in; after that, the last one keyed in. Legacy's Lanjutan requests were RM 2,055 a worker. */
    public const DEFAULT_AMOUNTS = ['lanjutan' => 2055];

    public const STAGES = [
        'draft' => ['label' => 'Returned', 'color' => 'red'],
        'in_approval' => ['label' => 'In approval', 'color' => 'amber'],
        'approved' => ['label' => 'Approved, to pay', 'color' => 'teal'],
        'paid' => ['label' => 'Paid', 'color' => 'green'],
        'cancelled' => ['label' => 'Cancelled', 'color' => 'zinc'],
    ];

    /** A request in these is still open: its workers can't be on another for the purpose. */
    public const OPEN_STAGES = ['draft', 'in_approval', 'approved'];

    /** Each purpose's approval chain, in order (see HasApprovalChain::chainSteps()). */
    public const CHAINS = [
        'fomema' => [
            'finance_approved' => ['label' => 'Approved by Finance', 'holder' => 'Finance', 'position' => 'finance', 'action' => 'Approve'],
        ],
        'lanjutan' => [
            'checked' => ['label' => 'Checked by Operation', 'holder' => 'Operation', 'position' => 'operation', 'action' => 'Check'],
            'finance_verified' => ['label' => 'Verified by Finance', 'holder' => 'Finance', 'position' => 'finance', 'action' => 'Verify'],
            'hou_verified' => ['label' => 'Verified by HOU Operation', 'holder' => 'HOU Operation', 'position' => 'hou_operation', 'action' => 'Verify'],
            'ceo_approved' => ['label' => 'Approved by CEO', 'holder' => 'the CEO', 'position' => null, 'action' => 'Approve'],
        ],
    ];

    protected function casts(): array
    {
        return ['amount_per_worker' => 'decimal:2', 'total_amount' => 'decimal:2', 'paid_at' => 'date', 'cancelled_at' => 'date'];
    }

    public function renewal(): BelongsTo
    {
        return $this->belongsTo(OutsourceRenewal::class, 'outsource_renewal_id');
    }

    public function workers(): BelongsToMany
    {
        return $this->belongsToMany(OutsourceRenewalWorker::class, 'payment_request_workers')->orderBy('name');
    }

    /** Every step done or returned, in every round, oldest first. */
    public function approvalSteps(): HasMany
    {
        return $this->hasMany(PaymentRequestApprovalStep::class)->orderBy('acted_at')->orderBy('id');
    }

    /** The CEO's step (Lanjutan): the latest request to Management. */
    public function approvalRequest(): MorphOne
    {
        return $this->morphOne(ApprovalRequest::class, 'subject')->latestOfMany();
    }

    public function chainSteps(): array
    {
        return self::CHAINS[$this->purpose] ?? [];
    }

    /** Requests whose waiting step $user can do: their position's in either chain, or any but the CEO's for Super Admin. */
    public function scopeWaitingFor(Builder $query, User $user): Builder
    {
        $query->where('payment_requests.status', 'in_approval');

        return $query->where(function (Builder $query) use ($user) {
            $query->whereRaw('1 = 0');
            foreach (self::CHAINS as $purpose => $steps) {
                $keys = collect($steps)->filter(fn (array $step) => $step['position'] !== null && ($user->isSuperAdmin() || $step['position'] === $user->position))->keys()->all();
                if ($keys !== [] && $user->canEdit(self::MODULE)) {
                    $query->orWhere(fn (Builder $q) => $q->where('payment_requests.purpose', $purpose)->whereIn('payment_requests.approval_step', $keys));
                }
            }
        });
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

    /** How many workers one request can take at $amountPerWorker without going over LIMIT. */
    public static function workersPerRequest(float $amountPerWorker): int
    {
        return max(1, (int) floor(self::LIMIT / $amountPerWorker));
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

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STAGES, true);
    }

    /** Approved and not paid: Finance (or a Super Admin) mark it paid once they pay it. */
    public function canMarkPaid(User $user): bool
    {
        return $this->status === 'approved' && ($user->isSuperAdmin() || ($user->position === 'finance' && $user->canEdit(self::MODULE)));
    }

    /** Paid on $on ($paymentRef: the FPX or bank ref., if any). A Lanjutan payment moves its workers on to the ePass. */
    public function markPaid(User $by, CarbonInterface $on, ?string $paymentRef): void
    {
        abort_unless($this->canMarkPaid($by) && ! $this->renewal->isDone(), 403);
        $paymentRef = trim((string) $paymentRef) ?: null;

        DB::transaction(function () use ($by, $on, $paymentRef) {
            $this->update(['status' => 'paid', 'paid_at' => $on, 'paid_by' => $by->name, 'payment_ref' => $paymentRef]);
            $this->logEvent('Paid'.($paymentRef ? " (ref. {$paymentRef})" : '').'.', $by->name);
            if ($this->purpose === 'lanjutan') {
                $this->renewal->lanjutanPaid($this, $by, $on);
            }
        });
    }

    /** Still open, by staff who may change the module. */
    public function canCancel(User $user): bool
    {
        return $this->isOpen() && $user->canEdit(self::MODULE) && ! $this->renewal->isDone();
    }

    /** Cancelled before it is paid: its workers can go on another request. One waiting for the CEO is withdrawn. */
    public function cancel(User $by, string $reason): void
    {
        abort_unless($this->isOpen(), 400);
        $reason = trim($reason);

        DB::transaction(function () use ($by, $reason) {
            if ($this->approval_step === 'ceo_approved') {
                $this->approvalRequest?->withdraw();
            }
            $this->update(['status' => 'cancelled', 'approval_step' => null, 'cancelled_at' => today(), 'cancelled_by' => $by->name, 'cancel_reason' => $reason]);
            $this->logEvent("Cancelled: {$reason}", $by->name);
        });
        $this->closeNotices();
    }

    // ----- Approval chain (HasApprovalChain) -----

    public function sendProblem(): ?string
    {
        return match (true) {
            ! $this->isDraft() => 'Only a request returned to Operation can be sent again.',
            $this->workers()->doesntExist() => 'The request has no workers.',
            (float) $this->total_amount > self::LIMIT => 'One payment request is at most RM '.number_format(self::LIMIT).'.',
            default => null,
        };
    }

    public function approvalName(): string
    {
        return "Payment request {$this->reference_no}";
    }

    /** "Lanjutan, RM 49,320.00 for 24 workers (outsource renewal 100260/12/26)." */
    public function summaryLine(): string
    {
        return "{$this->purposeLabel()}, {$this->amountLabel()} for {$this->workers_count} ".str('worker')->plural($this->workers_count)
            ." (outsource renewal {$this->renewal->workorder_no}).";
    }

    protected function approvedNext(): string
    {
        return $this->purpose === 'lanjutan' ? 'Next: pay it by FPX on FWCMS, then mark it paid.' : 'Next: pay it, then mark it paid.';
    }

    /** Finance pay it once approved. */
    protected function approvedPosition(): string
    {
        return 'finance';
    }

    protected function logEvent(string $remarks, string $by): void
    {
        OutsourceRenewalLog::event($this->renewal, "Payment request {$this->reference_no}: {$remarks}", $by);
    }

    protected function approvalNotice(string $title, string $text, string $color): Notification
    {
        return new PaymentRequestNotice($this, $title, $text, $color);
    }

    protected function noticesAboutThis(): Builder
    {
        return DatabaseNotification::query()->where('type', PaymentRequestNotice::class)->where('data->payment_request_id', $this->id);
    }
}
