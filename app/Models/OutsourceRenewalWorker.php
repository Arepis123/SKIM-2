<?php

namespace App\Models;

use App\Models\Concerns\KeepsRenewalStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A worker in an outsource renewal, as they stood when it was opened, with the contractor they were placed with, their
 * FOMEMA medical (fomema_status, an OutsourceRenewal::FOMEMA_STATUSES key) and, after the approval, each step
 * (stage, an OutsourceRenewal::WORKER_STAGES key) with its date and who did it. outcome: renewed, not_renewed,
 * not_submitted, or com (unfit, sent home).
 */
class OutsourceRenewalWorker extends Model
{
    use KeepsRenewalStatus;

    protected $guarded = [];

    public const OUTCOMES = [
        'renewed' => ['label' => 'Renewed', 'color' => 'green'],
        'not_renewed' => ['label' => 'Not renewed', 'color' => 'red'],
        'not_submitted' => ['label' => 'Not submitted', 'color' => 'zinc'],
        'com' => ['label' => 'Unfit, sent home (COM)', 'color' => 'red'],
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date', 'permit_expires_at' => 'date', 'new_permit_expires_at' => 'date', 'new_passport_expires_at' => 'date',
            'fomema_registered_at' => 'date', 'fomema_result_at' => 'date', 'fomema_appealed_at' => 'date', 'held_at' => 'date',
            'fwcms_submitted_at' => 'date', 'paid_at' => 'date', 'epass_received_at' => 'date', 'tp_received_at' => 'date', 'completed_at' => 'date',
        ];
    }

    public function renewal(): BelongsTo
    {
        return $this->belongsTo(OutsourceRenewal::class, 'outsource_renewal_id');
    }

    /** The worker's record in Labour. */
    public function labourWorker(): BelongsTo
    {
        return $this->belongsTo(Worker::class, 'worker_id');
    }

    /** The contractor they were placed with when the renewal was opened (CLAB included). */
    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class)->withoutGlobalScope(Contractor::NOT_CLAB);
    }

    /** The contractor they are with now (CLAB included), or else the one when the renewal was opened. */
    public function currentContractor(): ?Contractor
    {
        return $this->labourWorker?->contractor ?? $this->contractor;
    }

    /** "Mega Bina Sdn. Bhd.", "CLAB", or "—". */
    public function contractorName(): string
    {
        $contractor = $this->currentContractor();

        return $contractor?->isClab() ? 'CLAB' : ($contractor?->name ?? '—');
    }

    public function paymentRequests(): BelongsToMany
    {
        return $this->belongsToMany(PaymentRequest::class, 'payment_request_workers')->using(PaymentRequestWorker::class);
    }

    public function outcomeLabel(): ?string
    {
        return self::OUTCOMES[$this->outcome]['label'] ?? null;
    }

    public function outcomeColor(): string
    {
        return self::OUTCOMES[$this->outcome]['color'] ?? 'zinc';
    }

    /** "Suitable", "Unfit after appeal"… or "Not registered" before FOMEMA. */
    public function fomemaLabel(): string
    {
        return match (true) {
            $this->fomema_status === null => 'Not registered',
            $this->fomema_status === 'unfit' && $this->fomema_appealed_at !== null => 'Unfit after appeal',
            $this->fomema_status === 'suitable' && $this->fomema_appealed_at !== null => 'Suitable on appeal',
            default => OutsourceRenewal::FOMEMA_STATUSES[$this->fomema_status]['label'],
        };
    }

    public function fomemaColor(): string
    {
        return OutsourceRenewal::FOMEMA_STATUSES[$this->fomema_status]['color'] ?? 'zinc';
    }

    /** "Registered 03 Dec 2026 · Klinik Mesra", "Result 10 Dec 2026 · Tuberculosis"…, or null: unfit with why. */
    public function fomemaDetail(): ?string
    {
        $why = $this->fomema_unfit_reason ? ' · '.$this->fomema_unfit_reason : '';

        return match ($this->fomema_status) {
            'registered' => 'Registered '.$this->fomema_registered_at?->format('d M Y').($this->fomema_clinic ? ' · '.$this->fomema_clinic : ''),
            'appealed' => 'Appealed '.$this->fomema_appealed_at?->format('d M Y').$why,
            'unfit' => 'Result '.$this->fomema_result_at?->format('d M Y').$why,
            'suitable' => 'Result '.$this->fomema_result_at?->format('d M Y'),
            default => null,
        };
    }

    public function isFomemaSuitable(): bool
    {
        return $this->fomema_status === 'suitable';
    }

    /** Still before FWCMS and in the renewal: FOMEMA can be recorded for them. */
    public function isBeforeFwcms(): bool
    {
        return $this->outcome === null && in_array($this->stage, [null, 'approved'], true);
    }

    /** Whether FOMEMA's $action (OutsourceRenewal::FOMEMA_ACTIONS) can be recorded for them now. */
    public function canRecordFomema(string $action): bool
    {
        return $this->isBeforeFwcms() && in_array($this->fomema_status, OutsourceRenewal::FOMEMA_ACTIONS[$action]['from'] ?? [], true)
            && ! ($action === 'appealed' && $this->fomema_appealed_at !== null);
    }

    /** Unfit and not yet appealing, still before FWCMS: they can be sent home (COM). */
    public function canBeSentHome(): bool
    {
        return $this->isBeforeFwcms() && $this->fomema_status === 'unfit';
    }

    /** Still to submit on FWCMS while Immigration hold them up (OutsourceRenewal::HOLD_REASONS). */
    public function isOnHold(): bool
    {
        return $this->stage === 'approved' && $this->hold_reason !== null;
    }

    public function holdLabel(): ?string
    {
        return OutsourceRenewal::HOLD_REASONS[$this->hold_reason] ?? null;
    }

    /**
     * Whether the next step at $stage can be taken for them: to FWCMS once FOMEMA found them suitable; a payment
     * request once none is open for them (an open one is paid first); any other step, yes.
     */
    public function isReadyFor(string $stage): bool
    {
        return match ($stage) {
            'approved' => $this->isFomemaSuitable(),
            'submitted' => ! $this->hasPaymentFor('lanjutan'),
            default => true,
        };
    }

    /** Whether a payment request for $purpose (PaymentRequest::PURPOSES) is on them, not cancelled. */
    public function hasPaymentFor(string $purpose): bool
    {
        return $this->paymentRequests->contains(fn (PaymentRequest $request) => $request->purpose === $purpose && $request->status !== 'cancelled');
    }

    /** The latest request for $purpose not cancelled, if any. */
    public function paymentFor(string $purpose): ?PaymentRequest
    {
        return $this->paymentRequests->filter(fn (PaymentRequest $request) => $request->purpose === $purpose && $request->status !== 'cancelled')->sortByDesc('id')->first();
    }

    /**
     * A FOMEMA checkup for a worker still before FWCMS once FOMEMA started for them, registered on it; an appeal once
     * FOMEMA found them unfit, before or after the appeal is recorded (the user, 23 Dec 2026); Lanjutan once submitted
     * on FWCMS. Never twice for one purpose.
     */
    public function canBeInPaymentFor(string $purpose): bool
    {
        return ! $this->hasPaymentFor($purpose) && match ($purpose) {
            'fomema' => $this->isBeforeFwcms() && $this->fomema_registered_at !== null,
            'fomema_appeal' => $this->isBeforeFwcms() && ($this->fomema_status === 'unfit' || $this->fomema_appealed_at !== null),
            'lanjutan' => $this->stage === 'submitted' && $this->outcome === null,
            default => false,
        };
    }

    /** Whether they are back with CLAB now: CLAB keeps their ePass and TP, with no upload to e-CLAB. */
    public function isWithClab(): bool
    {
        return (bool) $this->labourWorker?->contractor?->isClab();
    }

    /** Where the worker stands: what is next for them, or how they ended. */
    public function progressLabel(): ?string
    {
        if ($this->outcome && $this->outcome !== 'renewed') {
            return $this->outcomeLabel();
        }

        return match ($this->stage) {
            null => null,
            'approved' => match (true) {
                $this->isOnHold() => 'On hold · '.$this->holdLabel(),
                ! $this->isFomemaSuitable() => 'Waiting for FOMEMA',
                default => 'To submit on FWCMS',
            },
            'submitted' => match ($this->paymentFor('lanjutan')?->status) {
                null => 'To request payment',
                'approved' => 'Payment to make',
                default => 'Payment in approval',
            },
            'paid' => 'Waiting for the ePass',
            'epass_received' => 'To record TP CIDB',
            'tp_received' => $this->isWithClab() ? 'To complete (with CLAB)' : 'To upload to e-CLAB',
            default => 'Done',
        };
    }

    public function progressColor(): string
    {
        return match (true) {
            $this->outcome !== null && $this->outcome !== 'renewed' => $this->outcomeColor(),
            $this->isOnHold() => 'amber',
            default => OutsourceRenewal::STAGES[$this->stage]['color'] ?? 'zinc',
        };
    }

    /** "Since 03 Dec 2026", "Uploaded 20 Dec 2026"…: when the worker reached where they stand, or null. */
    public function progressDetail(): ?string
    {
        $on = fn (?CarbonInterface $date, string $what) => $date ? $what.' '.$date->format('d M Y') : null;

        return match ($this->stage) {
            'approved' => $this->isOnHold() ? $on($this->held_at, 'Since') : null,
            'submitted' => $on($this->fwcms_submitted_at, 'Submitted'),
            'paid' => $on($this->paid_at, 'Paid'),
            'completed' => match ($this->completed_via) {
                'eclab' => $on($this->completed_at, 'Uploaded'),
                'clab' => $on($this->completed_at, 'Kept by CLAB'),
                default => null,
            },
            default => null,
        };
    }

    /** Where the worker stands on their way to a new permit (an OutsourceRenewal::JOURNEY key), in a renewal still being worked on. */
    public function journeyStep(): string
    {
        return match (true) {
            $this->renewal->status === 'draft' => 'draft',
            $this->renewal->status === 'fomema' => 'fomema_started',
            $this->renewal->status === 'in_approval' => 'in_approval',
            $this->stage === 'approved' => match (true) {
                $this->isOnHold() => 'held',
                ! $this->isFomemaSuitable() => 'fomema',
                default => 'fwcms',
            },
            $this->stage === 'submitted' => 'lanjutan',
            $this->stage === 'paid' => 'epass',
            $this->stage === 'epass_received' => 'tp',
            default => 'eclab',
        };
    }

    /** The passport the worker brought for the renewal, if any, or else the one on their record: when it expires. */
    public function passportExpiry(): ?CarbonInterface
    {
        return $this->new_passport_no ? $this->new_passport_expires_at : $this->labourWorker?->passport_expires_at;
    }
}
