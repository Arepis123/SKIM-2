<?php

namespace App\Livewire\Concerns;

use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Support\StatusLists;
use Carbon\CarbonInterface;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;

/**
 * On a renewal's page (PLKS or outsource; its $renewal is ProcessedThenApproved): those on its status list tick
 * Processed on the draft, which sends it for approval, and whoever did takes it back to draft while no one has decided
 * it for good. Its approval is decided in Notifications; the page shows it (renewals.partials.approval).
 */
trait ProcessesRenewals
{
    /** Closing it: each worker still Renewal In-Progress has the status from before the renewal again, if ticked. */
    public bool $putStatusBack = false;

    /** @return Collection<int, string> those who can tick Processed on it, by name (StatusLists) */
    #[Computed]
    public function processors(): Collection
    {
        return StatusLists::members($this->renewal::processedList())->pluck('name')->toBase();
    }

    /** @return Collection<int, string> the approval steps it goes through once processed, as set up now: "Verified by Finance (Chong Mei Ling)" */
    #[Computed]
    public function stepsAhead(): Collection
    {
        return ApprovalFlow::with('steps.approver')->firstWhere('type', $this->renewal->approvalFlowType())?->steps
            ->map(fn (ApprovalFlowStep $step) => $step->name.($step->approver ? " ({$step->approver->name})" : ''))->toBase() ?? collect();
    }

    /** Asks first, before Processed is ticked. */
    public function startProcess(): void
    {
        abort_unless($this->renewal->canProcess(auth()->user()), 403);
        abort_if((bool) $this->renewal->processProblem(), 400);
        Flux::modal('renewal-process')->show();
    }

    /** Processed: whoever ticks it is the person in charge, and it is sent for approval in their name. */
    public function markProcessed(): void
    {
        $why = $this->renewal->markProcessed(auth()->user());
        $this->processAnswered('renewal-process', $why ?? "Renewal {$this->renewal->workorder_no} processed and sent for approval. Next: {$this->renewal->approvalRequest->sentToLabel()}.", $why === null);
    }

    public function startTakeBack(): void
    {
        abort_unless((bool) $this->renewal->approvalRequest?->canBeTakenBackBy(auth()->user()), 403);
        Flux::modal('renewal-take-back')->show();
    }

    /** Whoever ticked Processed (or a Super Admin) takes it back: a draft, to change and tick again. */
    public function takeBack(): void
    {
        $request = $this->renewal->approvalRequest;
        abort_unless($request !== null, 403);
        $why = $request->takeBack(auth()->user());
        $this->processAnswered('renewal-take-back', $why ?? "Renewal {$this->renewal->workorder_no} taken back. Put it right, then mark it as processed again.", $why === null);
    }

    /** Closed for $reason on $on: its workers can be in another renewal, their status put back if ticked. @return string what was done */
    private function closeWith(string $reason, CarbonInterface $on): string
    {
        $putBack = $this->renewal->close(auth()->user(), $reason, $on, $this->putStatusBack);

        return "Renewal {$this->renewal->workorder_no} closed. Its workers can be in another renewal."
            .($putBack ? " Status put back for {$putBack} ".str('worker')->plural($putBack).'.' : '');
    }

    /** Load each round it was sent for approval in, with its steps and their approvers, and the latest as its approvalRequest. */
    private function loadApproval(): void
    {
        $this->renewal->load('approvalRequests.requester', ...array_map(fn (string $relation) => "approvalRequests.{$relation}", ApprovalRequest::WITH_APPROVERS));
        $this->renewal->setRelation('approvalRequest', $this->renewal->approvalRequests->last());
    }

    /** Closes the question asked, and says it is done, or why it wasn't: someone else was first. */
    private function processAnswered(string $modal, string $text, bool $done): void
    {
        Flux::modal($modal)->close();
        $this->renewal->refresh();
        Flux::toast(variant: $done ? 'success' : 'warning', text: $text);
    }
}
