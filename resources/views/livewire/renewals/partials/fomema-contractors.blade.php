{{-- PLKS tab of the Renewal dashboard: the contractors with workers due who have no FOMEMA request and no workorder yet, the
     first permit to end first, with who to call, as they pay first in e-CLAB, and a button to ask for it for those who can
     change renewals --}}
@php $contractors = $this->fomemaContractors; @endphp
<flux:card size="sm" class="table-card dashboard-span-2">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <div class="flex items-center gap-2">
                <flux:heading>Contractors to request FOMEMA for</flux:heading>
                <flux:badge size="sm" :color="$contractors->total() ? 'amber' : 'zinc'">{{ number_format($contractors->total()) }}</flux:badge>
            </div>
            <flux:text class="card-header-text">Workers' permits expired or ending within {{ \App\Models\PermitRenewal::FOMEMA_WITHIN_MONTHS }} months, with no FOMEMA request and no workorder yet.</flux:text>
        </div>

        <flux:input size="sm" class="max-w-64" icon="magnifying-glass" wire:model.live.debounce.300ms="fomemaSearch" placeholder="Name or CLAB ID" aria-label="Search contractors to request FOMEMA for" clearable />
    </div>

    @if ($contractors->isEmpty())
        <flux:text class="mt-3">{{ trim($fomemaSearch) !== '' ? 'No contractor found.' : 'Nothing to request.' }}</flux:text>
    @else
        <flux:table :paginate="$contractors" bleed class="table-compact">
            <flux:table.columns>
                <flux:table.column>Contractor</flux:table.column>
                <flux:table.column>Contact</flux:table.column>
                <flux:table.column align="end">Workers due</flux:table.column>
                <flux:table.column align="end">Expired</flux:table.column>
                <flux:table.column>First permit to end</flux:table.column>
                @can('edit-module', 'renewal')
                    <flux:table.column sticky class="sticky-col"><span class="sr-only">Request</span></flux:table.column>
                @endcan
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($contractors as $contractor)
                    <flux:table.row :key="'fomema-'.$contractor->id" class="hover-row">
                        <flux:table.cell variant="strong" class="cell-name">
                            {{-- A link for those who open Contractor --}}
                            @if (auth()->user()->canOpen('contractor'))
                                <flux:link :href="route('contractors.show', $contractor)" wire:navigate variant="ghost">{{ $contractor->name }}</flux:link>
                            @else
                                {{ $contractor->name }}
                            @endif
                            <flux:text size="sm">{{ $contractor->clab_id }}</flux:text>
                        </flux:table.cell>
                        <flux:table.cell>
                            {{ $contractor->pic_name ?: '—' }}
                            <flux:text size="sm">{{ $contractor->phone }}</flux:text>
                        </flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ number_format($contractor->due) }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ $contractor->expired ? number_format($contractor->expired) : '—' }}</flux:table.cell>
                        <flux:table.cell><x-expiry-date :date="\Illuminate\Support\Carbon::parse($contractor->earliest)" :prefix="false" /></flux:table.cell>
                        @can('edit-module', 'renewal')
                            <flux:table.cell sticky class="sticky-col" align="end">
                                <flux:button size="sm" :href="route('payment-requests.create', ['type' => 'plks', 'for' => 'fomema', 'contractor' => $contractor->id])" :aria-label="'Request FOMEMA payment for '.$contractor->name" wire:navigate>Request</flux:button>
                            </flux:table.cell>
                        @endcan
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif
</flux:card>
