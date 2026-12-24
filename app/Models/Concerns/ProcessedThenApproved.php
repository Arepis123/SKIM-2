<?php

namespace App\Models\Concerns;

use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\User;
use App\Support\StatusLists;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notifier;
use LogicException;

/**
 * A renewal (PLKS or outsource): Operation tick Processed on its draft, which sends it for approval (GoesForApproval).
 * Those on its Processed list tick it (StatusLists), and whoever does is its person in charge, sends it in their name,
 * and makes its workers Renewal In-Progress. Its approvers decide it step by step in Notifications. Returned for
 * correction, or taken back by whoever ticked it, it is a draft again with Processed no longer ticked: ticking it again
 * starts a new round. Once its last step is approved, each worker goes on alone.
 *
 * The model has STAGES (with draft, in_approval and approved), status, person_in_charge, and processed_at, _by_id and
 * _by, and says below what is particular to it.
 */
trait ProcessedThenApproved
{
    use GoesForApproval;

    /** Why its draft can't be processed as it stands, or null. */
    abstract public function processProblem(): ?string;

    /** Drafts with all they need, only waiting for someone to tick Processed. */
    abstract public function scopeReadyToProcess(Builder $query): Builder;

    /** What the renewal is called in notices: "PLKS renewal 100250/12/26". */
    abstract public function approvalName(): string;

    /** One line about what is being approved, in notices. */
    abstract public function summaryLine(): string;

    /** Its workers still to renew. */
    abstract protected function workersToRenew(): HasMany;

    /** What Operation do once it is approved, in the notice: "Next: submit it to JIM." */
    abstract protected function approvedNext(): string;

    /** Record an event in its tracking log. */
    abstract protected function logEvent(string $remarks, string $by): void;

    /** A notice to staff about it (kind "task"). */
    abstract protected function approvalNotice(string $title, string $text, string $color): Notification;

    /**
     * The notices sent about it, to mark them read once someone acts.
     *
     * @return Builder<Model>
     */
    abstract protected function noticesAboutThis(): Builder;

    /** The list whose members tick Processed on it (a StatusLists::LISTS key). */
    public static function processedList(): string
    {
        return (string) StatusLists::keyFor(static::class, 'processed');
    }

    /** Drafts ready to process (scopeReadyToProcess), for $user to tick Processed: on the Processed list, or a Super Admin. */
    public function scopeWaitingFor(Builder $query, User $user): Builder
    {
        return StatusLists::allows(static::processedList(), $user) ? $query->readyToProcess() : $query->whereRaw('1 = 0');
    }

    /** Renewals in approval that wait for $user's decision, as an approver or their stand-in. */
    public function scopeWaitingForDecisionBy(Builder $query, User $user): Builder
    {
        return $query->where($query->qualifyColumn('status'), 'in_approval')
            ->whereHas('approvalRequests', fn (Builder $request) => $request->waitingForDecisionBy($user));
    }

    /** In approval, by the step it waits at: "Pending HOU Operation". */
    public function stageLabel(): string
    {
        $step = $this->isInApproval() ? $this->approvalRequest?->currentStep() : null;

        return $step?->waitingLabel() ?? static::STAGES[$this->status]['label'] ?? ucfirst($this->status);
    }

    public function stageColor(): string
    {
        return static::STAGES[$this->status]['color'] ?? 'zinc';
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    /** The status its draft has. */
    protected function draftStatus(): string
    {
        return 'draft';
    }

    public function isInApproval(): bool
    {
        return $this->status === 'in_approval';
    }

    /** Whether $user may tick Processed on it now. */
    public function canProcess(User $user): bool
    {
        return $this->isDraft() && StatusLists::allows(static::processedList(), $user);
    }

    /**
     * Processed by Operation: $by is its person in charge, its workers are Renewal In-Progress from now, and it goes for
     * approval in $by's name. Checked again under the lock, so it is ticked once.
     *
     * @return ?string Why it wasn't processed, or null once it is.
     */
    public function markProcessed(User $by): ?string
    {
        abort_unless(StatusLists::allows(static::processedList(), $by), 403);

        $why = ApprovalRequest::locking($this, function (self $renewal) use ($by): ?string {
            if (! $renewal->isDraft()) {
                return "{$renewal->approvalName()} is “{$renewal->stageLabel()}” now.";
            }
            if ($problem = $renewal->processProblem()) {
                return $problem;
            }

            $renewal->update(['status' => 'in_approval', 'processed_at' => now(), 'processed_by_id' => $by->id, 'processed_by' => $by->name, 'person_in_charge' => $by->name]);
            foreach ($renewal->workersToRenew()->with('labourWorker')->get() as $worker) {
                $worker->markInProgress($renewal->approvalName(), $by->name);
            }
            $request = ApprovalRequest::send($renewal, $by);
            $renewal->logEvent('Processed by Operation. Sent for approval'.($request->round > 1 ? " again (round {$request->round})." : '.'), $by->name);
            $renewal->closeNotices();

            return null;
        });

        $this->refresh();

        return $why;
    }

    // ----- Approval (GoesForApproval) -----

    public function approvalCheck(): ?string
    {
        return $this->isInApproval() ? null : 'The renewal is no longer waiting for approval.';
    }

    /** Each decision is kept on its tracking log; one that returns it is told to those who process it. */
    public function stepDecided(ApprovalRequestStep $step): void
    {
        $this->logEvent($step->decisionLabel().($step->note ? ($step->outcome === 'approved' ? '. ' : ': ').$step->note : '.'), (string) $step->deciderLabel());

        if ($step->outcome === 'returned') {
            $this->notifyProcessors("{$this->approvalName()} returned for correction",
                str("Returned by {$step->deciderLabel()}: {$step->note}")->finish('.').' It is a draft again: '.$this->howToSendAgain().'.', 'red', $step->decided_by_id, $step->request->requested_by);
        }
    }

    /** Each worker goes on alone from here. Whoever processed it hears from the approval request itself. */
    public function approvedByAll(User $by, ?string $note): void
    {
        $this->update(['status' => 'approved']);
        $this->workersToRenew()->whereNull('stage')->get()->each->update(['stage' => 'approved']);
        $this->notifyProcessors("{$this->approvalName()} approved", "{$this->summaryLine()} {$this->approvedNext()}", 'green', $by->id, $this->processed_by_id);
    }

    /** Rejecting a renewal for good comes with closing it off (its workers' status): its approvers return it until then. */
    public function rejectedInApproval(User $by, string $note): void
    {
        throw new LogicException("A renewal can't be rejected in approval yet: it is returned for correction.");
    }

    public function hasDraft(): bool
    {
        return true;
    }

    /** Its workers stay Renewal In-Progress, and its person in charge the same, until it is processed again. */
    public function backToDraft(): void
    {
        $this->update(['status' => $this->draftStatus(), 'processed_at' => null, 'processed_by_id' => null, 'processed_by' => null]);
    }

    public function takenBack(User $by): void
    {
        $this->logEvent('Taken back to draft, to change it.', $by->name);
    }

    public function howToSendAgain(): string
    {
        return 'put it right, then mark it as processed again';
    }

    /** Tell those who tick Processed (StatusLists), but for the users $except (who did it, or who hears otherwise). */
    private function notifyProcessors(string $title, string $text, string $color, ?int ...$except): void
    {
        $users = StatusLists::members(static::processedList())->reject(fn (User $user) => in_array($user->id, $except, true))->values();
        Notifier::send($users, $this->approvalNotice($title, $text, $color));
    }

    /** Once someone acts, the notices about what was waiting are done with. */
    private function closeNotices(): void
    {
        $this->noticesAboutThis()->whereNull('read_at')->update(['read_at' => now()]);
    }
}
