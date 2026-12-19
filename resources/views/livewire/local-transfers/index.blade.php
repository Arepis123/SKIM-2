{{-- Local Transfer > All local transfers: three tabs. Same layout as the other list pages. --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Local Transfer'],
        ['label' => 'All local transfers', 'href' => route('local-transfers.index')],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">All Local Transfers</flux:heading>
            <flux:subheading>Move workers from one CLAB contractor to another. HOU Operation verify each transfer and the CEO approves it; staff then do the handover.</flux:subheading>
        </div>

        @can('edit-module', 'local-transfer')
            <flux:button variant="primary" icon="plus" :href="route('local-transfers.create')" wire:navigate>New transfer</flux:button>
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

    {{-- Tabs. The Contractors badge flags work waiting on staff: approved transfers waiting for handover. --}}
    @php $toHandOver = $this->stats['approved']['count']; @endphp
    <flux:tab.group class="detail-tabs">
        <flux:tabs wire:model.live="tab" scrollable>
            <flux:tab name="contractors">
                Contractors
                @if ($toHandOver)
                    <flux:badge size="sm" color="amber" class="tab-count">{{ $toHandOver }}</flux:badge>
                @endif
            </flux:tab>
            <flux:tab name="workers">Workers</flux:tab>
            <flux:tab name="activity">Activity</flux:tab>
        </flux:tabs>

        {{-- Only the open tab is built, so each tab's queries run when it is shown --}}
        <flux:tab.panel name="contractors" class="tab-panel">
            @if ($tab === 'contractors')
                @include('livewire.local-transfers.tabs.contractors')
            @endif
        </flux:tab.panel>

        <flux:tab.panel name="workers" class="tab-panel">
            @if ($tab === 'workers')
                @include('livewire.local-transfers.tabs.workers')
            @endif
        </flux:tab.panel>

        <flux:tab.panel name="activity" class="tab-panel">
            @if ($tab === 'activity')
                @include('livewire.local-transfers.tabs.activity')
            @endif
        </flux:tab.panel>

    </flux:tab.group>

    <x-save-view-modal example="Outsource, due back" />
</div>
