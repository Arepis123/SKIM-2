{{-- A step's form after the CEO's approval: the workers it is for, every one ticked at first. Untick a worker not ready yet: they wait at the step.
     Tick-all stays in view above the list; more than 4 workers go in two columns, in a wider modal. --}}
<flux:field>
    <flux:checkbox.group wire:model="progressIds" label="Workers" :description="$stepWorkers->count() > 1 ? 'Untick a worker not ready yet: they wait for a later visit.' : null">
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
    </flux:checkbox.group>
    <flux:error name="progressIds" />
</flux:field>
