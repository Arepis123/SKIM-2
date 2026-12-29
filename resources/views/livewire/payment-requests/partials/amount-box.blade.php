{{-- A worker's own amount on a new payment request, once they are ticked ($tickedIds): $id is what they are ticked by --}}
@if (in_array((string) $id, $tickedIds, true))
    <flux:input size="sm" wire:model.live.debounce.400ms="workerAmounts.{{ $id }}" type="number" step="0.01" min="0" placeholder="0.00" :aria-label="'Amount for '.$worker->name.' (RM)'" />
    <flux:error name="workerAmounts.{{ $id }}" />
@else
    <flux:text>—</flux:text>
@endif
