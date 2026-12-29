<?php

namespace App\Models\Concerns;

use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\User;
use App\Support\StatusLists;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification as Notifier;

/**
 * A renewal (PLKS or outsource): Operation tick Processed on its draft, which sends it for approval (GoesForApproval).
 * Those on its Processed list tick it (StatusLists), and whoever does is its person in charge, sends it in their name,
 * and makes its workers Renewal In-Progress. Its approvers decide it step by step in Notifications. Returned for
 * correction, or taken back by whoever ticked it, it is a draft again with Processed no longer ticked: ticking it again
 * starts a new round. Once its last step is approved, each worker goes on alone. Rejected for good, whoever ticked
 * Processed chooses what to undo, and it ends as Rejected (ClosesOffRejection).
 *
 * The model has STAGES (with draft, in_approval, approval_rejected, approved and rejected), status, person_in_charge, and processed_at, _by_id and
 * _by, and says below what is particular to it.
 */
trait ProcessedThenApproved
{
    use ClosesOffRejection;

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

    /** What Operation do once it is approved, in the notice: "Next: submit it to FWCMS/JIM." */
    abstract protected function approvedNext(): string;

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

    /**
     * Renewals waiting for $user: drafts ready to process (scopeReadyToProcess), when they are on the Processed list or a
     * Super Admin, and rejected ones to close off.
     */
    public function scopeWaitingFor(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $q) => $q->toCloseOffBy($user)
            ->when(StatusLists::allows(static::processedList(), $user), fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q->readyToProcess())));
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

    /**
     * As the renewal ends without a new permit for anyone: each worker still Renewal In-Progress has the status from
     * before it again, with $reason on their status history. One staff changed since keeps theirs.
     *
     * @return int how many were put back
     */
    protected function putStatusesBack(string $reason, User $by): int
    {
        $workers = $this->workersToRenew()->with('labourWorker')->get()->filter->canBePutBack();
        $workers->each(fn (Model $worker) => $worker->putBackStatus($reason, $by->name));

        if ($workers->isNotEmpty()) {
            $this->logEvent('Status from before the renewal put back for '.$workers->count().' '.str('worker')->plural($workers->count()).'.', $by->name);
        }

        return $workers->count();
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

    // ----- Rejected in approval (ClosesOffRejection) -----

    protected function rejectedStatus(): string
    {
        return 'rejected';
    }

    /** Putting each worker's status back, while some are still Renewal In-Progress with an earlier status kept. */
    public function undoChoices(): array
    {
        $workers = $this->inProgressWorkers()->filter->canBePutBack();

        return $workers->isEmpty() ? [] : ['statuses' => [
            'label' => "Put each worker's status back",
            'text' => ($workers->count() === 1 ? $workers->first()->name.' is' : $workers->count().' workers are').' still Renewal In-Progress: '
                .($workers->count() === 1 ? 'they get' : 'each gets').' the status from before the renewal again.',
            'otherwise' => 'Its workers stay Renewal In-Progress.',
        ]];
    }

    /** @return list<string> */
    public function undoNotes(): array
    {
        $unknown = $this->inProgressWorkers()->reject->canBePutBack();

        return $unknown->isEmpty() ? [] : [($unknown->count() === 1 ? $unknown->first()->name.' was' : $unknown->count().' workers were')
            .' Renewal In-Progress before this renewal, and will stay so: change it in Labour if needed.'];
    }

    protected function undo(array $ticked, User $by): void
    {
        if (in_array('statuses', $ticked, true)) {
            $this->putStatusesBack("{$this->approvalName()} rejected in approval.", $by);
        }
    }

    /** @return Collection<int, Model> its workers to renew who are still Renewal In-Progress */
    private function inProgressWorkers(): Collection
    {
        return $this->workersToRenew()->with('labourWorker')->get()->filter->needsStatusChoice()->values()->toBase();
    }

    protected function operation(): Collection
    {
        return StatusLists::members(static::processedList())->toBase();
    }

    /** Tell those who tick Processed (StatusLists), but for the users $except (who did it, or who hears otherwise). */
    private function notifyProcessors(string $title, string $text, string $color, ?int ...$except): void
    {
        $users = $this->operation()->reject(fn (User $user) => in_array($user->id, $except, true))->values();
        Notifier::send($users, $this->approvalNotice($title, $text, $color));
    }

    /** Once someone acts, the notices about what was waiting are done with. */
    protected function closeNotices(): void
    {
        $this->noticesAboutThis()->whereNull('read_at')->update(['read_at' => now()]);
    }
}
