{{-- VDR dashboard > Quota Approval CLAB, or Majikan (the contractors' own, a VdrQuota kind each): the valid quotas added
     up, then each of them, expiring soonest first. The Quota page has the expired ones too. --}}
@php
    $totals = $this->quotaTotals($kind);
    $isClab = $kind === 'clab';
@endphp

<flux:card class="stat-strip">
    <x-stat label="Total quota" icon="ticket" color="blue" :value="number_format($totals['total'])">
        In {{ number_format($totals['quotas']) }} valid {{ str('quota')->plural($totals['quotas']) }}
    </x-stat>
    <x-stat label="Used" icon="users" color="green" :value="number_format($totals['used'])">
        {{ $isClab ? 'Workers submitted to FWCMS' : 'Workers applied for' }}
    </x-stat>
    <x-stat label="Balance" icon="layers" color="amber" :value="number_format($totals['balance'])">
        Places left
    </x-stat>
    <x-stat label="Used so far" icon="chart-column" color="violet" :value="($totals['total'] ? round($totals['used'] / $totals['total'] * 100) : 0).'%'">
        Of the total quota
    </x-stat>
</flux:card>

<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Valid Quotas</flux:heading>
            <flux:text class="card-header-text">{{ \App\Models\VdrQuota::KINDS[$kind]['description'] }}</flux:text>
        </div>
        <flux:button size="sm" variant="filled" :href="route('vdr.quotas.index', ['kind' => $kind])" wire:navigate>View all</flux:button>
    </div>

    <flux:table :paginate="$this->quotas" bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column>Approval no.</flux:table.column>
            @unless ($isClab)
                <flux:table.column>Workorder</flux:table.column>
            @endunless
            <flux:table.column>{{ $isClab ? 'For' : 'Contractor' }}</flux:table.column>
            <flux:table.column align="end">Total quota</flux:table.column>
            <flux:table.column align="end">Used</flux:table.column>
            <flux:table.column align="end">Balance</flux:table.column>
            <flux:table.column>Approved</flux:table.column>
            <flux:table.column>Expiry</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->quotas as $quota)
                <flux:table.row :key="'quota-'.$quota->id" class="hover-row">
                    <flux:table.cell variant="strong" class="tabular">{{ $quota->approval_no }}</flux:table.cell>
                    @unless ($isClab)
                        <flux:table.cell class="tabular">
                            @if ($quota->workorder)
                                <flux:link :href="route('vdr.workorders.show', $quota->workorder)" wire:navigate>{{ $quota->workorder->workorder_no }}</flux:link>
                            @else
                                —
                            @endif
                        </flux:table.cell>
                    @endunless
                    <flux:table.cell class="cell-name">{{ $quota->forWhom() }}</flux:table.cell>
                    <flux:table.cell align="end" class="tabular">{{ number_format($quota->approved_count) }}</flux:table.cell>
                    <flux:table.cell align="end" class="tabular">{{ number_format($quota->used()) }}</flux:table.cell>
                    <flux:table.cell align="end" variant="strong" class="tabular">{{ number_format($quota->balance()) }}</flux:table.cell>
                    <flux:table.cell>{{ $quota->approved_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                    <flux:table.cell>
                        <x-expiry-date :date="$quota->expires_at" :prefix="false" />
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell :colspan="$isClab ? 7 : 8">
                        <div class="table-empty">
                            <flux:heading>No valid quota</flux:heading>
                            <flux:text>{{ $isClab ? "Add CLAB's quota approvals from KDN on the Quota page." : "A contractor's quota is added with a new workorder." }}</flux:text>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>
