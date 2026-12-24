<?php

namespace App\Models;

use App\Models\Concerns\GoesForApproval;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A special pass application for one or more of a contractor's workers. It goes through the Special Pass approval
 * steps (Configuration > Approval Steps: the CEO's, as it starts), each decided in Notifications (approval_status);
 * the last approval issues the passes as of that day (the user, 19 Dec 2026: no signed letter to print and upload any
 * more). Applications approved before then may keep the letter that was uploaded (approval_letter_*).
 */
class SpecialPassApplication extends Model
{
    use GoesForApproval;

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

    /** Days a special pass is valid from approval. */
    public const VALID_DAYS = 30;

    public const STATUSES = [
        'pending' => ['label' => 'Pending approval', 'color' => 'amber'],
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

    /** Checked before each step's approval: not withdrawn meanwhile. */
    public function approvalCheck(): ?string
    {
        return $this->cancelled ? 'The application was withdrawn.' : null;
    }

    /** Approved at its last step: the passes are issued, valid from today. */
    public function approvedByAll(User $by, ?string $note): void
    {
        $this->approve();
    }

    public function rejectedInApproval(User $by, string $note): void
    {
        $this->update(['approval_status' => 'rejected']);
    }

    public function passes(): HasMany
    {
        return $this->hasMany(SpecialPass::class, 'application_id')->orderBy('worker_name');
    }

    public function expiresAt()
    {
        return $this->approved_at?->copy()->addDays(self::VALID_DAYS);
    }

    /** pending (approval), rejected, active, expiring (7 days or less), expired or cancelled. */
    public function status(): string
    {
        $expires = $this->expiresAt();

        return match (true) {
            $this->cancelled => 'cancelled',
            $this->approval_status === 'rejected' => 'rejected',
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
        return in_array($this->status(), ['pending', 'active', 'expiring'], true);
    }

    /** Approved in SKIM: every worker on the application gets a pass valid from $on (today). */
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

    /** A signed letter uploaded before approvals moved into SKIM. */
    public function hasApprovalLetter(): bool
    {
        return $this->approval_letter_path !== null;
    }
}
