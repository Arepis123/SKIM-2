<?php

namespace App\Models\Concerns;

use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * An application that needs approval (ApprovalFlow::TYPES): sent with ApprovalRequest::send, it
 * goes through its kind's approval steps, each decided by its approver in Notifications. Returned for correction, or
 * taken back by whoever sent it, it is a draft, put right and sent again for a new round. Says what is particular to it:
 * what is checked before each approval, what its final approval or a rejection does to it, and what its draft is.
 */
trait GoesForApproval
{
    /** Why it can't be approved as it stands, or null: checked before every step's approval. */
    abstract public function approvalCheck(): ?string;

    /** Its last step is approved by $by: what follows, such as the passes issued. */
    abstract public function approvedByAll(User $by, ?string $note): void;

    /** Rejected for good at a step by $by. */
    abstract public function rejectedInApproval(User $by, string $note): void;

    /** Whether it is a draft: returned for correction, or taken back, and not sent again yet. */
    abstract public function isDraft(): bool;

    /** Returned for correction, or taken back: a draft again, to put right and send again. */
    abstract public function backToDraft(): void;

    /** Whether whoever sent it may take it back while it waits, to change its draft. */
    public function canBeTakenBack(): bool
    {
        return true;
    }

    /** One of its steps was decided, whatever the outcome: for one that keeps its own tracking log, or tells others too. */
    public function stepDecided(ApprovalRequestStep $step): void {}

    /** Taken back by $by, a draft again already: for one that keeps its own tracking log. */
    public function takenBack(User $by): void {}

    /** What is done with its draft to send it for approval again, as said to whoever sent it. */
    public function howToSendAgain(): string
    {
        return 'edit it and send it for approval again';
    }

    /** What whoever sent it can do once it is rejected, as said to them, or null when nothing more is to do. */
    public function onceRejected(): ?string
    {
        return null;
    }

    /** The kind of application (an ApprovalFlow::TYPES key): its approval steps are that kind's. */
    public function approvalFlowType(): string
    {
        return $this->getMorphClass();
    }

    /** The request for approval (the last round's, if it was ever sent again: one made later for earlier history isn't). */
    public function approvalRequest(): MorphOne
    {
        return $this->morphOne(ApprovalRequest::class, 'subject')->ofMany(['round' => 'max', 'id' => 'max']);
    }

    /** Every request for its approval, one for each round it was sent in, oldest first. */
    public function approvalRequests(): MorphMany
    {
        return $this->morphMany(ApprovalRequest::class, 'subject')->orderBy('round')->orderBy('id');
    }
}
