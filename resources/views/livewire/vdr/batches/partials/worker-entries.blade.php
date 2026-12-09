{{-- One entry per worker (an FWCMS reference or a CV receipt), in the batch page's stage forms. Needs $label, $placeholder and $workers. --}}
<div class="worker-entries">
    @foreach ($workers as $worker)
        <div class="worker-entry" wire:key="entry-{{ $worker->id }}">
            <div class="worker-entry-name">
                <flux:text variant="strong">{{ $worker->name }}</flux:text>
                <flux:text size="sm">{{ $worker->passport_no }} · {{ $worker->biodataTypeLabel() }}</flux:text>
            </div>
            <div>
                <flux:input wire:model="entries.{{ $worker->id }}" :placeholder="$placeholder" :aria-label="$label.' for '.$worker->name" />
                <flux:error name="entries.{{ $worker->id }}" />
            </div>
        </div>
    @endforeach
</div>
