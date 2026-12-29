<?php

namespace App\Models;

use App\Models\Concerns\GoesForApproval;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * A special pass application for one or more of a contractor's workers. It goes through the Special Pass approval
 * steps (Configuration > Approval Steps: the CEO's, as it starts), each decided in Notifications (approval_status);
 * the last approval issues the passes as of that day (the user, 19 Dec 2026: no signed letter to print and upload any
 * more). Returned for correction, or taken back by whoever sent it, it is a draft: only then can it be edited, and it is
 * sent again from there; its workers can't be put on another application meanwhile. Applications approved before 19 Dec
 * may keep the letter that was uploaded (approval_letter_*).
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
        'draft' => ['label' => 'Draft', 'color' => 'zinc'],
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

    /** Checked before each step's approval: it still waits for it. */
    public function approvalCheck(): ?string
    {
        return match (true) {
            $this->cancelled => 'The application was withdrawn.',
            $this->approval_status !== 'pending' => 'The application is no longer waiting for approval.',
            default => null,
        };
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

    public function isDraft(): bool
    {
        return $this->status() === 'draft';
    }

    /** Its passes stay, and with them the renewals they are linked to. */
    public function backToDraft(): void
    {
        $this->update(['approval_status' => 'draft']);
    }

    /**
     * A draft put right, with $changes and for $workers, and sent for approval again by $by, from the first step. False
     * if it is no longer a draft (sent or withdrawn meanwhile by someone else).
     *
     * @param  array<string, mixed>  $changes
     * @param  Collection<int, Worker>  $workers
     */
    public function sendAgain(User $by, array $changes, Collection $workers): bool
    {
        $sent = ApprovalRequest::locking($this, function (self $application) use ($by, $changes, $workers): bool {
            if (! $application->isDraft()) {
                return false;
            }
            $application->update($changes + ['approval_status' => 'pending']);
            $application->putOn($workers, $by->name);
            ApprovalRequest::send($application, $by);

            return true;
        });
        $this->refresh();

        return $sent;
    }

    /**
     * It is for $workers, and no one else: a pass for each, to be issued on approval, with their name and passport as
     * they are now, and linked to the renewal they are in (SpecialPass::linkToRenewals).
     *
     * @param  Collection<int, Worker>  $workers
     */
    public function putOn(Collection $workers, string $by): void
    {
        $passes = $this->passes()->get();
        $passes->reject(fn (SpecialPass $pass) => $workers->contains('id', $pass->worker_id))->each(fn (SpecialPass $pass) => $pass->leaveOut($by));

        foreach ($workers as $worker) {
            $details = ['worker_name' => $worker->name, 'passport_no' => $worker->passport_no, 'nationality' => $worker->nationality];

            if ($pass = $passes->firstWhere('worker_id', $worker->id)) {
                $pass->update($details);
            } else {
                $this->passes()->create($details + ['contractor_id' => $this->contractor_id, 'worker_id' => $worker->id])->linkToRenewals($by);
            }
        }
        $this->unsetRelation('passes');
    }

    public function passes(): HasMany
    {
        return $this->hasMany(SpecialPass::class, 'application_id')->orderBy('worker_name');
    }

    public function expiresAt()
    {
        return $this->approved_at?->copy()->addDays(self::VALID_DAYS);
    }

    /** draft, pending (approval), rejected, active, expiring (7 days or less), expired or cancelled. */
    public function status(): string
    {
        $expires = $this->expiresAt();

        return match (true) {
            $this->cancelled => 'cancelled',
            in_array($this->approval_status, ['rejected', 'draft'], true) => $this->approval_status,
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

    /** These hold their workers: no other application can have them. */
    public const OPEN_STATUSES = ['draft', 'pending', 'active', 'expiring'];

    /** A draft, pending, or approved and still in force. */
    public function isOpen(): bool
    {
        return in_array($this->status(), self::OPEN_STATUSES, true);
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
