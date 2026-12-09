<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * A special pass application for one or more of a contractor's workers. Management approve it in SKIM
 * (approval_status); staff then upload the CEO's signed letter, which issues the passes as of its date.
 */
class SpecialPassApplication extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'applied_at' => 'date',
            'approved_at' => 'date',
            'cancelled' => 'boolean',
            'approval_letter_uploaded_at' => 'datetime',
        ];
    }

    /** Standard reasons offered on the form (free text is also allowed). */
    public const REASONS = ['Pending repatriation', 'Change of employer', 'Pending permit renewal', 'Court proceedings', 'Medical treatment'];

    /** Days a special pass is valid from approval. */
    public const VALID_DAYS = 30;

    public const STATUSES = [
        'pending' => ['label' => 'Pending approval', 'color' => 'amber'],
        'awaiting_letter' => ['label' => 'Approved, awaiting letter', 'color' => 'blue'],
        'rejected' => ['label' => 'Rejected', 'color' => 'red'],
        'active' => ['label' => 'Active', 'color' => 'green'],
        'expiring' => ['label' => 'Expiring', 'color' => 'amber'],
        'expired' => ['label' => 'Expired', 'color' => 'zinc'],
        'cancelled' => ['label' => 'Cancelled', 'color' => 'red'],
    ];

    protected static function booted(): void
    {
        static::created(fn (self $app) => $app->assignReferenceNo());
    }

    /** SPA-YYYY-#####. Called on create; seeders call it directly because they run without model events. */
    public function assignReferenceNo(): void
    {
        $this->updateQuietly(['reference_no' => sprintf('SPA-%d-%05d', $this->applied_at->year, $this->id)]);
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }

    /** The request to Management. */
    public function approvalRequest(): MorphOne
    {
        return $this->morphOne(ApprovalRequest::class, 'subject')->latestOfMany();
    }

    public function passes(): HasMany
    {
        return $this->hasMany(SpecialPass::class, 'application_id')->orderBy('worker_name');
    }

    public function expiresAt()
    {
        return $this->approved_at?->copy()->addDays(self::VALID_DAYS);
    }

    /** pending (Management), awaiting_letter, rejected, active, expiring (7 days or less), expired or cancelled. */
    public function status(): string
    {
        $expires = $this->expiresAt();

        return match (true) {
            $this->cancelled => 'cancelled',
            $this->approval_status === 'rejected' => 'rejected',
            ! $this->approved_at && $this->approval_status === 'approved' => 'awaiting_letter',
            ! $this->approved_at => 'pending',
            $expires->lt(today()) => 'expired',
            $expires->lte(today()->addDays(7)) => 'expiring',
            default => 'active',
        };
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status()]['label'];
    }

    public function statusColor(): string
    {
        return self::STATUSES[$this->status()]['color'];
    }

    /** Pending, or approved and still in force. */
    public function isOpen(): bool
    {
        return in_array($this->status(), ['pending', 'awaiting_letter', 'active', 'expiring'], true);
    }

    /** Approve as of the CEO's letter date: every worker on the application gets a pass valid from that date. */
    public function approve(?CarbonInterface $on = null): void
    {
        $on = ($on ?? today())->copy()->startOfDay();
        $this->update(['approved_at' => $on, 'approval_status' => 'approved']);

        foreach ($this->passes as $pass) {
            $pass->update([
                'issued_at' => $on,
                'expires_at' => $on->copy()->addDays(self::VALID_DAYS),
                'pass_no' => sprintf('SP%02d%06d', $on->year % 100, $pass->id),
            ]);
        }
    }

    public function hasApprovalLetter(): bool
    {
        return $this->approval_letter_path !== null;
    }
}
