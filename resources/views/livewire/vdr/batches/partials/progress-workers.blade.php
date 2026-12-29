{{-- A step's window on the batch page: the workers it is for, every one ticked at first, as on a PLKS renewal. Untick a
     worker not ready yet: they wait at the step. Each says when they arrived (or, once handed over, since when), and how
     long their contract is when they differ. The group shows its own error. --}}
@php $lengthsDiffer = $stepWorkers->pluck('contract_months')->filter()->unique()->count() > 1; @endphp
<flux:checkbox.group wire:model="progressIds" label="Workers" :description="$stepWorkers->count() > 1 ? 'Untick a worker not ready yet: they can be recorded later.' : null">
    @if ($stepWorkers->count() > 1)
        <div class="progress-workers-all">
            <flux:checkbox.all :label="'All '.$stepWorkers->count().' workers'" />
        </div>
    @endif
    <div @class(['item-list progress-workers', 'progress-workers-grid' => $stepWorkers->count() > 4])>
        @foreach ($stepWorkers as $worker)
            <div class="item-row" wire:key="progress-{{ $worker->id }}">
                <flux:checkbox :value="(string) $worker->id" :label="$worker->name"
                    :description="$worker->passport_no.' · '.($worker->handed_over_at ? 'handed over '.$worker->handed_over_at->format('d M Y') : 'arrived '.$worker->entry_date->format('d M Y')).($lengthsDiffer && ! $worker->handed_over_at ? ' · contract: '.\App\Support\OutsourceContract::periodLabel($worker->contract_months) : '')" />
            </div>
        @endforeach
    </div>
</flux:checkbox.group>
