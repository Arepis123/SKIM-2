{{-- A step's form after the approval: the workers it is for, every one ticked at first. Untick a worker not ready yet: they wait at the step.
     Tick-all stays in view above the list; more than 4 workers go in two columns, in a wider modal. With $liveTicks, each
     tick is sent at once, for a form whose other fields follow the workers ticked. --}}
@php $ticksDescription = $stepWorkers->count() > 1 ? 'Untick a worker not ready yet: they wait for a later visit.' : null; @endphp
<flux:field>
    @if ($liveTicks ?? false)
        <flux:checkbox.group wire:model.live="progressIds" label="Workers" :description="$ticksDescription">
            @include('livewire.renewals.partials.progress-workers-list')
        </flux:checkbox.group>
    @else
        <flux:checkbox.group wire:model="progressIds" label="Workers" :description="$ticksDescription">
            @include('livewire.renewals.partials.progress-workers-list')
        </flux:checkbox.group>
    @endif
    <flux:error name="progressIds" />
</flux:field>
