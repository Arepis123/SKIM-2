<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

/**
 * One step of an application's approval round, copied from its kind's setup (ApprovalFlowStep) when it was sent: its
 * name then, when it was reached, and its decision with who made it, for whom (on_behalf_of: the step's approver, when
 * someone else decided it) and as what (capacity). Its approver is read live from the setup step, so a new approver
 * takes over a step not decided yet. A decided step never changes.
 */
class ApprovalRequestStep extends Model
{
    protected $guarded = [];

    /** How a decision was made: by the step's approver, their stand-in, or a Super Admin for them. */
    public const CAPACITIES = ['approver' => 'Approver', 'stand_in' => 'Stand-in', 'super_admin' => 'Super Admin'];

    protected function casts(): array
    {
        return ['reached_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    /** @return MorphTo<Model, $this> the application it is a step of */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<ApprovalRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(ApprovalRequest::class, 'approval_request_id');
    }

    /** @return BelongsTo<ApprovalFlowStep, $this> the setup step, retired or not: its approver is the step's approver */
    public function flowStep(): BelongsTo
    {
        return $this->belongsTo(ApprovalFlowStep::class, 'approval_flow_step_id');
    }

    /** The user who approves it now (null: none picked, or history with no setup step). */
    public function approver(): ?User
    {
        return $this->flowStep?->approver;
    }

    /** Whoever stands in for its approver today and may decide it, or null (ApprovalFlowStep::standIn). */
    public function standIn(): ?User
    {
        return $this->flowStep?->standIn();
    }

    public function isDecided(): bool
    {
        return $this->outcome !== null;
    }

    /** Reached and not decided: the step an open request waits at. */
    public function isWaiting(): bool
    {
        return $this->reached_at !== null && $this->outcome === null;
    }

    /** Who it is done by, as the chain names them: "CEO" for "Approved by CEO"; the whole name when it has no "by". */
    public function holder(): string
    {
        return Str::contains($this->name, ' by ') ? Str::after($this->name, ' by ') : $this->name;
    }

    /** Where a request waiting at it stands: "Pending HOU Operation", or by the whole name when it has no "by" ("Pending: Final check"). */
    public function waitingLabel(): string
    {
        return Str::contains($this->name, ' by ') ? 'Pending '.$this->holder() : 'Pending: '.$this->name;
    }

    /**
     * Its decision, by who the step is done by: its name once approved ("Verified by HOU Operation"), otherwise
     * "Rejected by HOU Operation" or "Returned by CEO" ("Rejected at “Final check”" when its name has no "by").
     */
    public function decisionLabel(): string
    {
        return match (true) {
            $this->outcome === 'approved' => $this->name,
            Str::contains($this->name, ' by ') => $this->outcomeWord().' by '.$this->holder(),
            default => $this->outcomeWord()." at “{$this->name}”",
        };
    }

    /** Who decided it, and for whom: "Lim Siew Peng", "Nor Azman for Datuk Hamid". */
    public function deciderLabel(): ?string
    {
        return $this->decided_by_name === null ? null : $this->decided_by_name.($this->on_behalf_of_name ? ' for '.$this->on_behalf_of_name : '');
    }

    /** Its decision said short, as a part in the request: "Verified" for "Verified by HOU Operation". */
    public function outcomeWord(): string
    {
        return match ($this->outcome) {
            'approved' => Str::contains($this->name, ' by ') ? Str::before($this->name, ' by ') : 'Approved',
            'rejected' => 'Rejected',
            'returned' => 'Returned',
            default => '',
        };
    }
}
