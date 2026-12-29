{{-- In a step's window on the batch page, open while someone else recorded the last workers waiting for it, or ($one = true) the worker it is about; $text says something else --}}
<div class="modal-form">
    <div>
        <flux:heading size="lg">Already recorded</flux:heading>
        <flux:text class="card-header-text">{{ $text ?? (($one ?? false) ? 'Someone else has just recorded something for this worker.' : 'No worker waits for this step any more: someone else has just recorded it.') }} The page shows where each worker is now.</flux:text>
    </div>

    <div class="modal-actions">
        <flux:modal.close>
            <flux:button variant="filled">Close</flux:button>
        </flux:modal.close>
    </div>
</div>
