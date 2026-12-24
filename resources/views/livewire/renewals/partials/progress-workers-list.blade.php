{{-- The workers of livewire.renewals.partials.progress-workers, inside its checkbox group --}}
@if ($stepWorkers->count() > 1)
    <div class="progress-workers-all">
        <flux:checkbox.all :label="'All '.$stepWorkers->count().' workers'" />
    </div>
@endif
<div @class(['item-list progress-workers', 'progress-workers-grid' => $stepWorkers->count() > 4])>
    @foreach ($stepWorkers as $worker)
        <div class="item-row" wire:key="progress-{{ $worker->id }}">
            <flux:checkbox :value="(string) $worker->id" :label="$worker->name"
                :description="$worker->passport_no.(in_array($worker->outcome, ['not_renewed', 'not_submitted'], true) ? ' · '.$worker->outcomeLabel().': the passport only' : '')" />
        </div>
    @endforeach
</div>
