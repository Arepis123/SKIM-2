<?php

namespace App\Models\Concerns;

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Notifications\SystemAlert;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as Notifier;

/**
 * An application that needs approval (GoesForApproval) and leaves something to undo once it is rejected for good: a VDR
 * batch's quota places, the status of a renewal's workers. Rejected, it waits as "Rejected: to close off"
 * (approval_rejected), and its workers can't be in another one meanwhile. Whoever sent it for approval chooses what to
 * undo (undoChoices), and confirms: that is undone, and it ends, ticked as done (CanBeMarkedDone). Once they have left, or
 * can no longer change the module, anyone who can does it instead; a Super Admin always can. A reminder goes out each
 * morning until someone does (skim:alerts).
 */
trait ClosesOffRejection
{
    use GoesForApproval;

    /**
     * What there is to undo, each a tick as it is closed off: what it does (text), what happens if it is left unticked
     * (otherwise), and what to check first (warning), if anything.
     *
     * @return array<string, array{label: string, text: string, otherwise: string, warning?: ?string}>
     */
    abstract public function undoChoices(): array;

    /**
     * Undo what was ticked, each kept on its tracking log.
     *
     * @param  list<string>  $ticked  undoChoices keys
     */
    abstract protected function undo(array $ticked, User $by): void;

    /** The status it ends in once it is closed off, one of its ENDED_STAGES. */
    abstract protected function rejectedStatus(): string;

    abstract public function approvalName(): string;

    /** Record an event in its tracking log. */
    abstract protected function logEvent(string $remarks, string $by): void;

    /** A notice to staff about it (kind "task"). */
    abstract protected function approvalNotice(string $title, string $text, string $color): Notification;

    /** Once someone acts, the notices about what was waiting are done with. */
    abstract protected function closeNotices(): void;

    /**
     * Operation: those who tick its statuses.
     *
     * @return SupportCollection<int, User>
     */
    abstract protected function operation(): SupportCollection;

    /** @return list<string> what stays as it is, to know before it is closed off */
    public function undoNotes(): array
    {
        return [];
    }

    /** Locks what undo() changes that others change before the application itself, so neither waits on the other. */
    protected function lockWhatItUndoes(): void {}

    /** Rejected in approval, and waiting for someone to choose what to undo. */
    public function isToCloseOff(): bool
    {
        return $this->status === 'approval_rejected';
    }

    /** Whether $user may choose what to undo, and close it off. */
    public function canCloseOff(User $user): bool
    {
        return $this->isToCloseOff() && ($user->isSuperAdmin()
            || ($user->canTickIn(static::MODULE) && in_array($this->requesterToCloseOff()?->id, [null, $user->id], true)));
    }

    /**
     * Who is asked to close it off: whoever sent it for approval, or all who may change its module once they can't.
     *
     * @return SupportCollection<int, User>
     */
    public function closers(): SupportCollection
    {
        $requester = $this->requesterToCloseOff();

        return $requester ? collect([$requester])
            : User::active()->orderBy('name')->get()->filter(fn (User $user) => $user->canTickIn(static::MODULE))->values()->toBase();
    }

    /** Rejected ones waiting for $user to close them off. */
    public function scopeToCloseOffBy(Builder $query, User $user): Builder
    {
        return $query->whereKey(static::toCloseOff()->filter(fn (self $record) => $record->canCloseOff($user))->modelKeys());
    }

    /** @return Collection<int, static> every rejected one still to close off */
    public static function toCloseOff(): Collection
    {
        return static::query()->where('status', 'approval_rejected')->with('approvalRequest.requester')->orderBy('id')->get();
    }

    /** It waits to be closed off. Whoever sent it hears from the approval request itself; Operation are told too. */
    public function rejectedInApproval(User $by, string $note): void
    {
        $this->update(['status' => 'approval_rejected']);
        $this->closeNotices();

        $requester = $this->requesterToCloseOff();
        $told = ($requester ? $this->operation() : $this->closers())->reject(fn (User $user) => $user->is($by) || $user->is($requester))->values();
        Notifier::send($told, $this->approvalNotice("{$this->approvalName()} rejected", str("Rejected by {$by->name}: {$note}")->finish('.')
            .' '.($requester ? "{$requester->name} chooses" : 'Choose').' what to undo, then it is closed off.', 'red'));
    }

    public function onceRejected(): ?string
    {
        return $this->isToCloseOff() ? 'Choose what to undo on its page, so it can be closed off.' : null;
    }

    /**
     * Closed off by $by after its rejection, with what is ticked in $undo (undoChoices keys) undone. Checked under the
     * lock, so it is closed off once, and all of it is undone or none.
     *
     * @param  list<string>  $undo
     * @return ?string why it wasn't (someone was first), or null once it is
     */
    public function closeOffRejection(User $by, array $undo): ?string
    {
        $why = DB::transaction(function () use ($by, $undo): ?string {
            $this->lockWhatItUndoes();

            return ApprovalRequest::locking($this, function (self $record) use ($by, $undo): ?string {
                if (! $record->isToCloseOff()) {
                    return "{$record->approvalName()} is “{$record->stageLabel()}” now.";
                }
                abort_unless($record->canCloseOff($by), 403);

                $choices = $record->undoChoices();
                $left = array_diff_key($choices, array_flip($undo));
                $record->undo(array_keys(array_diff_key($choices, $left)), $by);

                $event = collect(['Closed off after its rejection in approval.', ...array_column($left, 'otherwise')])->join(' ');
                $record->update(['status' => $record->rejectedStatus()]);
                $record->logEvent($event, $by->name);
                $record->closeNotices();
                $record->closeOff($by, $event);

                return null;
            });
        });
        $this->refresh();

        return $why;
    }

    /** Sent each morning to those who are asked to close it off (closers), until someone does. */
    public function closeOffReminder(): SystemAlert
    {
        $request = $this->approvalRequest;

        return new SystemAlert(
            key: "close-off:{$this->getMorphClass()}:{$this->id}:".today()->toDateString(),
            title: "{$this->approvalName()} was rejected: to close off",
            text: str("Rejected by {$request?->deciderLabel()} on {$request?->decided_at?->format('d M Y')}: {$request?->decision_note}")->finish('.').' '.$this->onceRejected(),
            url: ApprovalRequest::pageOf($this),
            action: 'Choose what to undo',
            color: 'red',
        );
    }

    /** Whoever sent it for approval, while they can still change the module. */
    private function requesterToCloseOff(): ?User
    {
        $requester = $this->approvalRequest?->requester;

        return $requester?->canTickIn(static::MODULE) ? $requester : null;
    }
}
