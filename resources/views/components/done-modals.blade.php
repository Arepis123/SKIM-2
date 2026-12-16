{{--
    The "Mark as done" (again, once a Super Admin undid it) and "Undo done" modals (MarksDone). locks: what being done stops.
    <x-done-modals :record="$batch" what="batch" locks="no more changes, documents or tracking log notes" placeholder="e.g. Missing FCL copies uploaded." />
--}}
@props(['record', 'what', 'locks' => 'no more changes', 'placeholder' => null])

<flux:modal name="mark-done" class="save-view-modal">
    @if ($record->canMarkDone(auth()->user()))
        <form wire:submit="markDone" class="modal-form">
            <div>
                <flux:heading size="lg">Mark {{ $record->doneName() }} as done?</flux:heading>
                <flux:text class="card-header-text">Check it is put right first. The {{ $what }} is then locked for audit again: {{ $locks }}. A Super Admin can undo it.</flux:text>
            </div>

            <flux:textarea wire:model="doneRemark" label="Remark (optional)" rows="2" :placeholder="$placeholder" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" icon="check-check">Mark as done</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

<flux:modal name="undo-done" class="save-view-modal">
    @if ($record->canUndoDone(auth()->user()))
        <form wire:submit="undoDone" class="modal-form">
            <div>
                <flux:heading size="lg">Undo done for {{ $record->doneName() }}?</flux:heading>
                <flux:text class="card-header-text">The {{ $what }} is unlocked so it can be put right, then marked as done again. Your reason is kept for the audit.</flux:text>
            </div>

            <flux:textarea wire:model="undoDoneReason" label="Reason" rows="2" placeholder="e.g. The handover date was keyed in wrongly." />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="danger" icon="lock-open">Undo done</flux:button>
            </div>
        </form>
    @endif
</flux:modal>
