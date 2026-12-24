<?php

namespace App\Models;

use App\Notifications\ApproverChanged;
use Database\Factories\ApprovalFlowStepFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A step of a kind of application's approval (ApprovalFlow): its name, its place in the order, and the one user who
 * approves it (approver_id; a user named here can't be deleted), or while they are away, their stand-in too
 * (ApprovalDelegation). A step in use is retired, never deleted. legacy_key is its key in the chain before:
 * hou_verified, finance_verified, finance_approved, checked or ceo_approved.
 */
class ApprovalFlowStep extends Model
{
    /** @use HasFactory<ApprovalFlowStepFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['retired_at' => 'datetime'];
    }

    /** @return BelongsTo<ApprovalFlow, $this> */
    public function flow(): BelongsTo
    {
        return $this->belongsTo(ApprovalFlow::class, 'approval_flow_id');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    /** @return HasMany<ApprovalFlowStepChange, $this> each change of its approver, oldest first */
    public function changes(): HasMany
    {
        return $this->hasMany(ApprovalFlowStepChange::class)->orderBy('changed_at')->orderBy('id');
    }

    /** The CEO's step: its approver needs no module. */
    public function isCeoStep(): bool
    {
        return $this->legacy_key === 'ceo_approved';
    }

    /** Why its approver couldn't decide it, or null: none picked yet, or they no longer may (User::approvalProblem). */
    public function approverProblem(): ?string
    {
        return $this->approver ? self::problemFor($this->approver, $this->flow) : 'No approver picked yet.';
    }

    /** Why $user couldn't approve a step of $flow, or null. The CEO needs no module (User::approvalProblem). */
    public static function problemFor(User $user, ApprovalFlow $flow): ?string
    {
        return $user->approvalProblem($user->isCeo() ? null : $flow->module());
    }

    /**
     * As what $user may decide it now (an ApprovalRequestStep::CAPACITIES key), or null: as its approver while they may,
     * as the stand-in of its approver while they are away (ApprovalDelegation), or as a Super Admin.
     */
    public function capacityOf(User $user): ?string
    {
        return match (true) {
            $this->approver_id === $user->id && self::problemFor($user, $this->flow) === null => 'approver',
            (bool) $this->standIn()?->is($user) => 'stand_in',
            $user->isSuperAdmin() => 'super_admin',
            default => null,
        };
    }

    /** Whether it waits for $user: as its approver or their stand-in. A Super Admin may decide it, but it isn't theirs. */
    public function isDecidableBy(User $user): bool
    {
        return in_array($this->capacityOf($user), ['approver', 'stand_in'], true);
    }

    /** Its approver is away and someone stands in for them, who may decide it today: them, or null. */
    public function standIn(): ?User
    {
        $away = $this->approver?->awayNow;

        return $away?->covers($this->flow) ? $away->standIn : null;
    }

    /** @return HasMany<ApprovalRequestStep, $this> it in each round it was sent in */
    public function requestSteps(): HasMany
    {
        return $this->hasMany(ApprovalRequestStep::class);
    }

    /**
     * The open requests waiting at it now, retired or not.
     *
     * @return Builder<ApprovalRequest>
     */
    public function waitingRequests(): Builder
    {
        return ApprovalRequest::whereIn('status', ApprovalRequest::OPEN)
            ->whereHas('steps', fn (Builder $step) => $step->where('approval_flow_step_id', $this->id)->whereNotNull('reached_at')->whereNull('outcome'));
    }

    /** Its approver is $to from now on, named by $by: what is waiting at it now is theirs too (approverNamed). */
    public function nameApprover(User $to, User $by): void
    {
        $before = $this->approver;

        if (! $before?->is($to)) {
            DB::transaction(function () use ($before, $to, $by) {
                $this->update(['approver_id' => $to->id]);
                $this->approverNamed($before, $to, $by);
            });
        }
    }

    /**
     * Its approver was just named: the change is kept with the names as they are now (ApprovalFlowStepChange). The new
     * one is told they approve it, and of each request waiting at it; the one before, who does now.
     */
    public function approverNamed(?User $before, User $to, User $by): void
    {
        // The step's own entry in the Activity Logs says so already
        ActivityLog::withoutRecording(fn () => $this->changes()->create([
            'from_user_id' => $before?->id, 'from_name' => $before?->name, 'to_user_id' => $to->id, 'to_name' => $to->name,
            'changed_by_id' => $by->id, 'changed_by_name' => $by->name, 'changed_at' => now(),
        ]));
        $this->setRelation('approver', $to);

        $waiting = $this->waitingRequests()->with(ApprovalRequest::withDetails())->get();
        $waiting->each->handOver();
        $to->notify(new ApproverChanged($this, isNew: true, changedBy: $by->name, waiting: $waiting->count()));

        if ($before && ! $before->isDeactivated()) {
            $before->notify(new ApproverChanged($this, isNew: false, changedBy: $by->name));
        }
    }

    /**
     * Takes it off its kind's setup, by $by: requests sent from now on go without it. One a request was sent with is
     * retired rather than deleted, so those still finish on it, with its approver.
     */
    public function remove(User $by): void
    {
        $this->requestSteps()->exists() ? $this->update(['retired_at' => now(), 'retired_by_id' => $by->id]) : $this->delete();
    }
}
