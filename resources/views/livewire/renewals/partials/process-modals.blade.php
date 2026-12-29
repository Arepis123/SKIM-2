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
        <form wire:submit="takeBack" class="modal-form">
            <x-take-back-text :request="$renewal->approvalRequest" :what="'renewal '.$renewal->workorder_no">
                It can then be changed. Mark it as processed again to send it for approval.
            </x-take-back-text>

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Keep waiting</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Take back</flux:button>
            </div>
        </form>
    @endif
</flux:modal>
