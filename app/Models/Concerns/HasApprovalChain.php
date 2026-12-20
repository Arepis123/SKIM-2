<?php

namespace App\Models\Concerns;

use App\Models\ApprovalRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as Notifier;

/**
 * CLAB's approval chain for an application (a VDR batch, a renewal, a payment request): its chainSteps(), in order,
 * the class's APPROVAL_STEPS unless it has more than one chain. Each staff position does its step on the application's
 * page; the CEO's step (position null, last when there is one) is an ApprovalRequest that Management decide in
 * Notifications. A chain without it is approved once its last step is done. Any step can send the application back to
 * Operation, which makes it a draft again; sending it again starts a new round from the first step.
 *
 * The model has MODULE (whose staff do the steps: User::MODULES), STAGES (with draft, in_approval and approved), status, approval_step and approval_round, an
 * approvalSteps() relation (oldest first, with round, step, outcome, by_name, comment and acted_at) and an
 * approvalRequest() relation, and says below what is particular to it.
 */
trait HasApprovalChain
{
    /** Why the draft can't be sent for approval, or null. */
    abstract public function sendProblem(): ?string;

    /** What the application is called in notices: "Batch 569". */
    abstract public function approvalName(): string;

    /** One line about what is being approved, in notices. */
    abstract public function summaryLine(): string;

    /** What Operation do once the CEO approves, in the notice: "Next: submit it to FWCMS." */
    abstract protected function approvedNext(): string;

    /** Record an event in the application's tracking log. */
    abstract protected function logEvent(string $remarks, string $by): void;

    /** A notice to staff about the application (kind "task"). */
    abstract protected function approvalNotice(string $title, string $text, string $color): Notification;

    /**
     * The notices sent about this application, to mark them read once someone acts.
     *
     * @return Builder<Model>
     */
    abstract protected function noticesAboutThis(): Builder;

    /**
     * The steps of this application's chain, in order: key => label, holder, position (User::POSITIONS, null for the
     * CEO's) and action.
     *
     * @return array<string, array{label: string, holder: string, position: ?string, action: string}>
     */
    public function chainSteps(): array
    {
        return static::APPROVAL_STEPS;
    }

    /**
     * Applications whose waiting step $user can do: their position's if they may change the module (open it, not view
     * only), or any step but the CEO's for Super Admin.
     */
    public function scopeWaitingFor(Builder $query, User $user): Builder
    {
        $steps = collect(static::APPROVAL_STEPS)
            ->filter(fn (array $step) => $step['position'] !== null && ($user->isSuperAdmin() || $step['position'] === $user->position))
            ->keys()->all();

        if (! $user->canEdit(static::MODULE)) {
            $steps = [];
        }

        return $query->where($query->qualifyColumn('status'), 'in_approval')->whereIn($query->qualifyColumn('approval_step'), $steps);
    }

    /** In approval, the step waiting: "Waiting for HOU Operation". */
    public function stageLabel(): string
    {
        if ($this->isInApproval() && isset($this->chainSteps()[$this->approval_step])) {
            return 'Waiting for '.$this->chainSteps()[$this->approval_step]['holder'];
        }

        return static::STAGES[$this->status]['label'] ?? ucfirst($this->status);
    }

    public function stageColor(): string
    {
        return static::STAGES[$this->status]['color'] ?? 'zinc';
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isInApproval(): bool
    {
        return $this->status === 'in_approval';
    }

    /** From draft to the first step. */
    public function sendForApproval(User $by): void
    {
        abort_if((bool) $this->sendProblem(), 400);

        DB::transaction(function () use ($by) {
            $this->update(['status' => 'in_approval', 'approval_step' => array_key_first($this->chainSteps()), 'approval_round' => $this->approval_round + 1]);
            $this->logEvent($this->approval_round > 1 ? "Sent for approval again (round {$this->approval_round})." : 'Sent for approval.', $by->name);
        });

        $this->notifyStepHolders($by);
    }

    /**
     * Whether $user can do the waiting step here: their position's step if they may change the module (not view only),
     * or any for Super Admin. The CEO's step is decided in Notifications.
     */
    public function canActOnStep(User $user): bool
    {
        $position = $this->chainSteps()[$this->approval_step]['position'] ?? null;

        return $this->isInApproval() && $position !== null
            && ($user->isSuperAdmin() || ($user->position === $position && $user->canEdit(static::MODULE)));
    }

    /**
     * The waiting step is done: on to the next. Before the CEO's step, the approval is asked from Management; after the
     * last step of a chain without one, the application is approved.
     */
    public function completeStep(User $by, ?string $comment = null): void
    {
        abort_unless($this->canActOnStep($by), 403);
        $step = $this->approval_step;
        $next = $this->stepAfter($step);
        $comment = trim((string) $comment) ?: null;

        DB::transaction(function () use ($by, $comment, $step, $next) {
            $this->recordStep($step, 'done', $by, $comment);
            $this->update(['approval_step' => $next] + ($next === null ? ['status' => 'approved'] : []));
            $this->logEvent($this->chainSteps()[$step]['label'].'.'.($comment ? ' '.$comment : ''), $by->name);
            $this->stepDone($step, $by);
        });

        $this->closeNotices();
        if ($next === null) {
            $this->notifyApproved($this->chainSteps()[$step]['holder']);
        } elseif ($this->chainSteps()[$next]['position'] === null) {
            ApprovalRequest::submit($this, $by);
        } else {
            $this->notifyStepHolders($by);
        }
    }

    /** What follows from a step done, for the application to add (nothing by default). */
    protected function stepDone(string $step, User $by): void {}

    /** Sent back to Operation from the waiting step: a draft again, to put right and send again. */
    public function returnToOperation(User $by, string $reason): void
    {
        abort_unless($this->canActOnStep($by), 403);
        $this->sendBack($this->approval_step, $by, $reason);
    }

    /** Management decided the CEO's step (called by ApprovalRequest). Rejected: back to Operation. */
    public function ceoDecided(User $by, string $status, ?string $note): void
    {
        if ($status !== 'approved') {
            $this->sendBack('ceo_approved', $by, (string) $note);

            return;
        }

        $this->recordStep('ceo_approved', 'done', $by, $note);
        $this->update(['status' => 'approved', 'approval_step' => null]);
        $this->stepDone('ceo_approved', $by);
        $this->logEvent('Approved by CEO.'.($note ? ' '.$note : ''), $by->name);
        $this->closeNotices();
        $this->notifyApproved('the CEO');
    }

    /** The staff position told once the application is approved, to take the next step. */
    protected function approvedPosition(): string
    {
        return 'operation';
    }

    /**
     * The steps of the current round, by step key.
     *
     * @return Collection<string, Model>
     */
    public function roundSteps(): Collection
    {
        return $this->approvalSteps->where('round', $this->approval_round)->keyBy('step');
    }

    /** The last time a step sent the application back to Operation. */
    public function lastReturn(): ?Model
    {
        return $this->approvalSteps->where('outcome', 'returned')->last();
    }

    private function sendBack(string $step, User $by, string $reason): void
    {
        $reason = trim($reason);

        DB::transaction(function () use ($step, $by, $reason) {
            $this->recordStep($step, 'returned', $by, $reason);
            $this->update(['status' => 'draft', 'approval_step' => null]);
            $this->logEvent('Returned to Operation at “'.$this->chainSteps()[$step]['label'].'”: '.$reason, $by->name);
        });

        $this->closeNotices();
        $this->notifyPosition('operation', "{$this->approvalName()} returned to Operation",
            'Returned by '.$by->name.' at “'.$this->chainSteps()[$step]['label'].'”: '.$reason, 'red', $by);
    }

    private function recordStep(string $step, string $outcome, User $by, ?string $comment): void
    {
        $this->approvalSteps()->create([
            'round' => $this->approval_round, 'step' => $step, 'outcome' => $outcome,
            'user_id' => $by->id, 'by_name' => $by->name, 'comment' => trim((string) $comment) ?: null, 'acted_at' => now(),
        ]);
    }

    private function stepAfter(string $step): ?string
    {
        $keys = array_keys($this->chainSteps());

        return $keys[array_search($step, $keys, true) + 1] ?? null;
    }

    /** Tell the staff whose step is waiting now. */
    private function notifyStepHolders(User $by): void
    {
        $step = $this->chainSteps()[$this->approval_step];
        $this->notifyPosition($step['position'], "{$this->approvalName()} is waiting for you: {$step['label']}",
            $this->summaryLine().' Sent on by '.$by->name.'.', 'amber', $by);
    }

    /** Tell the staff who take the next step that it is approved ("approved by the CEO"). */
    private function notifyApproved(string $byWhom): void
    {
        $this->notifyPosition($this->approvedPosition(), "{$this->approvalName()} approved by {$byWhom}", $this->summaryLine().' '.$this->approvedNext(), 'green');
    }

    private function notifyPosition(string $position, string $title, string $text, string $color, ?User $except = null): void
    {
        $users = User::inPosition($position, static::MODULE)->when($except, fn ($q) => $q->whereKeyNot($except->id))->get();
        Notifier::send($users, $this->approvalNotice($title, $text, $color));
    }

    /** Once someone acts, the notices about the step that was waiting are done with. */
    private function closeNotices(): void
    {
        $this->noticesAboutThis()->whereNull('read_at')->update(['read_at' => now()]);
    }
}
