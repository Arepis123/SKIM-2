<?php

namespace App\Models\Concerns;

use App\Models\PermitRenewal;
use App\Support\OptionLists;

/**
 * A worker in a renewal (PLKS or outsource) and their status in Labour: Renewal In-Progress
 * (PermitRenewal::IN_PROGRESS_SUBSTATUS) once Operation process the renewal, and the status they had before put back,
 * or the one staff choose, if they leave it without a new permit. The model has a labourWorker relation and
 * status_before and substatus_before columns.
 */
trait KeepsRenewalStatus
{
    /**
     * Operation processed the renewal ($renewalName, "PLKS renewal 100250/12/26"): the worker is Renewal In-Progress
     * until Immigration's result, Active or Inactive as they were (kept, with the substatus, to put back). Once only: a
     * worker already Renewal In-Progress is left as they are.
     */
    public function markInProgress(string $renewalName, string $by): void
    {
        $worker = $this->labourWorker;

        if (! $worker || $worker->substatus === PermitRenewal::IN_PROGRESS_SUBSTATUS) {
            return;
        }

        $this->update(['status_before' => $worker->status, 'substatus_before' => $worker->substatus]);
        $worker->changeSubstatus(PermitRenewal::IN_PROGRESS_SUBSTATUS, "In {$renewalName}, processed by Operation.", $by,
            keepContract: true, status: $worker->status);
    }

    /** Still Renewal In-Progress: as the worker leaves the renewal without a new permit, staff choose their status. */
    public function needsStatusChoice(): bool
    {
        return $this->labourWorker?->substatus === PermitRenewal::IN_PROGRESS_SUBSTATUS;
    }

    /** Still Renewal In-Progress, with the status from before the renewal kept: putBackStatus gives it back without a choice. */
    public function canBePutBack(): bool
    {
        return $this->needsStatusChoice() && $this->substatus_before !== null;
    }

    /**
     * The substatuses staff may choose as the worker leaves the renewal (Configuration's, and the one from before the
     * renewal even if hidden since), Renewal In-Progress left out.
     *
     * @return list<string>
     */
    public function substatusChoices(): array
    {
        return array_values(array_diff(OptionLists::values('substatuses', $this->substatus_before), [PermitRenewal::IN_PROGRESS_SUBSTATUS]));
    }

    /**
     * Out of the renewal without a new permit (taken out, or not renewed): the substatus and status staff chose, or else
     * the ones from before markInProgress. Only while the worker is still Renewal In-Progress: a change staff made since
     * stands. Closing the renewal does it for all its workers, if whoever closes it asks for it.
     */
    public function putBackStatus(string $reason, string $by, ?string $substatus = null, ?string $status = null): void
    {
        if (! $this->needsStatusChoice()) {
            return;
        }

        if ($substatus === null) {
            [$substatus, $status] = [$this->substatus_before, $this->status_before];
        }

        if ($substatus !== null) {
            $this->labourWorker->changeSubstatus($substatus, $reason, $by, keepContract: true, status: $status);
        }
    }
}
