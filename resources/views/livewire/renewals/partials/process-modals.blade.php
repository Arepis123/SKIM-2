{{-- A renewal's questions before it is marked as processed, or taken back to draft (Concerns\ProcessesRenewals).
     note: what else to know before processing it. --}}
<flux:modal name="renewal-process" class="save-view-modal">
    @if ($canProcess && ! $processProblem)
        <form wire:submit="markProcessed" class="modal-form">
            <div>
                <flux:heading size="lg">Mark renewal {{ $renewal->workorder_no }} as processed?</flux:heading>
                <flux:text class="card-header-text">
                    You become its person in charge, and it is sent for approval: {{ $this->stepsAhead->join(', then ') }}. {{ $note }}
                </flux:text>
            </div>

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Mark as processed</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

<flux:modal name="renewal-take-back" class="save-view-modal">
    @if ($canTakeBack)
        @php $doneSteps = $renewal->approvalRequest->steps->filter->isDecided()->pluck('name'); @endphp
        <form wire:submit="takeBack" class="modal-form">
            <div>
                <flux:heading size="lg">Take back renewal {{ $renewal->workorder_no }}?</flux:heading>
                <flux:text class="card-header-text">
                    It can then be changed. Mark it as processed again to send it for approval.
                    @if ($doneSteps->isNotEmpty())
                        It then starts again from the first step, so {{ $doneSteps->join(', ', ' and ') }} {{ $doneSteps->count() === 1 ? 'is' : 'are' }} done again.
                    @endif
                </flux:text>
            </div>

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Keep waiting</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Take back</flux:button>
            </div>
        </form>
    @endif
</flux:modal>
