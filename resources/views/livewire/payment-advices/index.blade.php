{{-- Renewal > Payment Advices, VDR > Payment Advices: one row per advice of the module's payment type --}}
<div class="list-page">
    @php
        $vdr = $module === 'vdr';
        $work = $vdr ? 'VDR' : 'PLKS renewals';
        $edits = auth()->user()->can('edit-module', $module);
    @endphp

    <x-breadcrumbs :items="[
        ['label' => $vdr ? 'VDR' : 'Renewal'],
        ['label' => 'Payment Advices'],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Payment Advices</flux:heading>
            <flux:subheading>
                What contractors are asked to pay for {{ $work }}. For an application already in SKIM, issue it from the {{ $vdr ? 'batch' : 'renewal' }}'s Documents &amp; Payment tab.
                @unless ($vdr)
                    What CLAB pays out is a <flux:link :href="route('payment-requests.index')" wire:navigate>payment request</flux:link>.
                @endunless
            </flux:subheading>
        </div>

        @if ($edits)
            <flux:button variant="primary" :href="$this->formUrl()" wire:navigate>New payment advice</flux:button>
        @endif
    </div>

    <div class="filter-area">
        <div class="list-filters">
            <flux:input wire:model.live.debounce.300ms="search" icon="search" placeholder="Search P.A. no., contractor, CLAB ID or receipt no...." clearable class="list-search" />

            <flux:select wire:model.live="status" variant="listbox" placeholder="All statuses" class="list-status" clearable>
                @foreach (\App\Models\PaymentAdvice::STATUSES as $key => $meta)
                    <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                @endforeach
            </flux:select>

            @if ($search !== '' || $status !== '')
                <flux:button variant="filled" wire:click="clearFilters">Clear filters</flux:button>
            @endif
        </div>
    </div>

    <flux:card class="table-card">
        <flux:table :paginate="$this->advices" bleed>
            <flux:table.columns>
                <flux:table.column>P.A. no.</flux:table.column>
                <flux:table.column>Issued</flux:table.column>
                <flux:table.column>Issued to</flux:table.column>
                <flux:table.column>Workers</flux:table.column>
                <flux:table.column align="end">Total (RM)</flux:table.column>
                <flux:table.column>Status</flux:table.column>
                <flux:table.column>Application</flux:table.column>
                <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->advices as $advice)
                    <flux:table.row :key="$advice->id" class="hover-row">
                        <flux:table.cell variant="strong">
                            <flux:link :href="route('finance.advices.print', [$advice, 'view' => 1])" variant="ghost" target="_blank">{{ $advice->advice_no }}</flux:link>
                        </flux:table.cell>
                        <flux:table.cell class="tabular">
                            {{ $advice->issued_on->format('d M Y') }}
                            <flux:text size="sm">{{ $advice->created_by_name }}{{ $advice->module === 'finance' ? ', Finance' : '' }}</flux:text>
                        </flux:table.cell>
                        <flux:table.cell class="cell-name">{{ $advice->issued_to }}</flux:table.cell>
                        <flux:table.cell>{{ $advice->workersLabel() ?? '–' }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ number_format((float) $advice->total, 2) }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$advice->statusColor()" :title="$advice->withdraw_reason">{{ $advice->statusLabel() }}</flux:badge>
                            @if ($advice->receipt)
                                <flux:text size="sm">{{ $advice->receipt->receipt_no }}</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($advice->subject)
                                <flux:link :href="$advice->subjectUrl()" variant="ghost" wire:navigate>{{ $vdr ? "Batch {$advice->subject->batch_no}" : $advice->subject->workorder_no }}</flux:link>
                            @else
                                {{ $advice->status() === 'withdrawn' ? '–' : 'None yet' }}
                            @endif
                        </flux:table.cell>
                        <flux:table.cell sticky align="end" class="sticky-col">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $advice->advice_no }}" />
                                <flux:menu>
                                    <flux:menu.item icon="printer" :href="route('finance.advices.print', $advice)" target="_blank">Print payment advice</flux:menu.item>
                                    @if ($advice->canBeChangedInModuleBy(auth()->user()))
                                        <flux:menu.item icon="pencil" :href="$this->formUrl($advice)" wire:navigate>Edit</flux:menu.item>
                                        <flux:menu.separator />
                                        <flux:menu.item icon="undo-2" variant="danger" wire:click="startWithdrawAdvice({{ $advice->id }})">Withdraw</flux:menu.item>
                                    @endif
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="8">
                            <div class="table-empty">
                                <flux:heading>No payment advices found</flux:heading>
                                <flux:text>{{ $search !== '' || $status !== '' ? 'Try a different search or clear the filters.' : 'The first one issued shows here.' }}</flux:text>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    @include('livewire.payment-advices.partials.withdraw-modal')
</div>
