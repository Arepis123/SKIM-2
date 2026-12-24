{{-- Local Transfer > All local transfers: one row per transfer, in All, Normal and Outsource tabs. Same layout as the other list pages. --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Local Transfer'],
        ['label' => 'All Local Transfers', 'href' => route('local-transfers.index')],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">All Local Transfers</flux:heading>
            <flux:subheading>Move workers from one CLAB contractor to another. Each transfer is approved first, then staff do the handover.</flux:subheading>
        </div>

        @can('edit-module', 'local-transfer')
            <flux:button variant="primary" :href="route('local-transfers.create')" wire:navigate>New transfer</flux:button>
        @endcan
    </div>

    @include('livewire.local-transfers.partials.stat-strip')

    {{-- Outsourced workers CLAB must get back: contracts ending within 60 days, or already ended --}}
    @if ($dueBack = $this->dueBackCounts['total'])
        @php $overdueBack = $this->dueBackCounts['overdue']; @endphp
        <flux:callout :color="$overdueBack ? 'red' : 'amber'" icon="undo-2" inline>
            <flux:callout.heading>
                {{ $dueBack }} outsource {{ str('transfer')->plural($dueBack) }} due back to CLAB{{ $overdueBack ? ', '.$overdueBack.' overdue' : '' }}
            </flux:callout.heading>
            <flux:callout.text>The contracts end within 60 days or have ended. Arrange for the workers to return to CLAB.</flux:callout.text>
            <x-slot name="actions">
                <flux:button size="sm" wire:click="showDueBack">Show them</flux:button>
            </x-slot>
        </flux:callout>
    @endif

    {{-- Normal and Outsource transfers never mix, as on All VDRs --}}
    <div>
        <flux:tabs wire:model.live="workerType" scrollable>
            <flux:tab name="all">
                All
                <flux:badge size="sm" class="tab-count">{{ $this->typeCounts['all'] }}</flux:badge>
            </flux:tab>
            @foreach (\App\Models\Worker::TYPES as $key => $label)
                <flux:tab :name="$key">
                    {{ $label }}
                    <flux:badge size="sm" class="tab-count">{{ $this->typeCounts[$key] ?? 0 }}</flux:badge>
                </flux:tab>
            @endforeach
        </flux:tabs>
        <div class="tab-note">
            <flux:text>{{ \App\Models\LocalTransfer::WORKER_TYPE_NOTES[$workerType] ?? 'Each transfer is for Normal or Outsource workers, never both.' }}</flux:text>
        </div>
    </div>

    {{-- The Workers and Activity tabs (tabs/workers, tabs/activity) are hidden for now --}}
    @include('livewire.local-transfers.tabs.transfers')

    <x-save-view-modal example="Outsource, due back" />
    <x-arrange-columns-modal :list="\App\Support\Lists\LocalTransferList::class" :order="$arranging" />
</div>
