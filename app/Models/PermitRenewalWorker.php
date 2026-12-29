<?php

namespace App\Models;

use App\Models\Concerns\KeepsRenewalStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A worker in a PLKS renewal, as they stood when the application was made (the legacy "List of FCL"), with a new
 * passport if they brought one, the permit date applied for, and what JIM decided (outcome: renewed or not_renewed;
 * not_submitted for one who never went). After the approval each worker goes on alone (stage, a
 * PermitRenewal::WORKER_STAGES key), with each step's date and who did it, and a hold while Immigration hold them up
 * (hold_reason, kept once they are submitted).
 */
class PermitRenewalWorker extends Model
{
    use KeepsRenewalStatus;

    protected $guarded = [];

    public const OUTCOMES = [
        'renewed' => ['label' => 'Renewed', 'color' => 'green'],
        'not_renewed' => ['label' => 'Not renewed', 'color' => 'red'],
        'not_submitted' => ['label' => 'Not submitted', 'color' => 'zinc'],
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date', 'new_passport_expires_at' => 'date', 'permit_expires_at' => 'date', 'new_permit_expires_at' => 'date',
            'held_at' => 'date', 'jim_submitted_at' => 'date', 'jim_received_at' => 'date', 'tp_received_at' => 'date',
            'contractor_told_at' => 'date', 'completed_at' => 'date',
        ];
    }

    public function renewal(): BelongsTo
    {
        return $this->belongsTo(PermitRenewal::class, 'permit_renewal_id');
    }

    /** The worker's record in Labour. */
    public function labourWorker(): BelongsTo
    {
        return $this->belongsTo(Worker::class, 'worker_id');
    }

    /** Their Special Pass, made in the contractor's Special Pass tab: the one they had when keyed in, or one made since. */
    public function specialPass(): BelongsTo
    {
        return $this->belongsTo(SpecialPass::class);
    }

    /** Whether the Special Pass linked is open (SpecialPass::isOpen), so a newer one isn't linked over it. */
    public function hasOpenSpecialPass(): bool
    {
        return (bool) $this->specialPass?->isOpen();
    }

    /** Until they go to JIM: in the draft, in approval, or still to submit after it. */
    public function isBeforeJim(): bool
    {
        return $this->renewal->isDraft() || $this->renewal->isInApproval() || ($this->renewal->isAfterApproval() && $this->stage === 'approved');
    }

    public function outcomeLabel(): ?string
    {
        return self::OUTCOMES[$this->outcome]['label'] ?? null;
    }

    public function outcomeColor(): string
    {
        return self::OUTCOMES[$this->outcome]['color'] ?? 'zinc';
    }

    /** Still to submit to JIM while Immigration hold them up (PermitRenewal::HOLD_REASONS). */
    public function isOnHold(): bool
    {
        return $this->stage === 'approved' && $this->hold_reason !== null;
    }

    public function holdLabel(): ?string
    {
        return PermitRenewal::HOLD_REASONS[$this->hold_reason] ?? null;
    }

    /** Where the worker stands after the approval: what is next for them, or Done. */
    public function progressLabel(): ?string
    {
        return match ($this->stage) {
            null => null,
            'approved' => $this->isOnHold() ? 'On hold · '.$this->holdLabel() : 'To submit to JIM',
            'submitted' => 'With JIM',
            'jim_received' => 'To record TP CIDB',
            'tp_received' => $this->renewal->isFromEclab() ? 'To upload to e-CLAB' : 'To notify contractor',
            'contractor_told' => 'Passport to collect',
            default => 'Done',
        };
    }

    public function progressColor(): string
    {
        return $this->isOnHold() ? 'amber' : (PermitRenewal::STAGES[$this->stage]['color'] ?? 'zinc');
    }

    /** "Since 03 Dec 2026", "Handed back 20 Dec 2026"…: when the worker reached where they stand, or null. */
    public function progressDetail(): ?string
    {
        $on = fn (?CarbonInterface $date, string $what) => $date ? $what.' '.$date->format('d M Y') : null;

        return match ($this->stage) {
            'approved' => $this->isOnHold() ? $on($this->held_at, 'Since') : null,
            'submitted' => $on($this->jim_submitted_at, 'Since'),
            'contractor_told' => $on($this->contractor_told_at, 'Notified'),
            'completed' => match (true) {
                $this->renewal->isFromEclab() => $this->outcome === 'renewed' ? $on($this->completed_at, 'Uploaded') : null,
                $this->handover_type === 'courier' => $on($this->completed_at, 'Sent by courier').($this->courier_tracking_no ? ' · '.$this->courier_tracking_no : ''),
                default => $on($this->completed_at, 'Handed back'),
            },
            default => null,
        };
    }

    public function toldViaLabel(): ?string
    {
        return PermitRenewal::TOLD_VIA[$this->contractor_told_via] ?? null;
    }

    public function handoverTypeLabel(): ?string
    {
        return PermitRenewal::HANDOVER_TYPES[$this->handover_type] ?? null;
    }

    /** The passport the worker brought for the renewal, if any, or else the one on their record: when it expires. */
    public function passportExpiry(): ?CarbonInterface
    {
        return $this->new_passport_no ? $this->new_passport_expires_at : $this->labourWorker?->passport_expires_at;
    }

    /** Whether the permit had already expired when the application was made. */
    public function wasExpired(): bool
    {
        return (bool) $this->permit_expires_at?->lt($this->renewal->submitted_at);
    }
}
