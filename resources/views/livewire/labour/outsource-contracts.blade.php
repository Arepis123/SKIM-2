{{-- Labour > Outsource Contracts: outsource workers with a contractor or about to go to one, by where their contract stands; those without one are ticked and their contracts made here --}}
<div class="list-page">
    @php
        $user = auth()->user();
        $edits = $user->can('edit-module', 'labour');
        $making = $edits && in_array($tab, \App\Support\PlacementContracts::TO_MAKE, true);
        $rows = $this->rows;
        $counts = $this->counts;
        $yearFromToday = \App\Support\OutsourceContract::end(today());
        $ends = ['ended' => 'Ended', 'planned' => 'Planned'][$tab] ?? 'Contract until';
        $notes = [
            'none' => ['No contract yet, with the contractor or about to go there.', [
                'New workers are listed once they arrive (VDR), and transferred ones once the transfer is approved. Neither can be handed over without a contract.',
                'The rest are with the contractor already. A contract expiry keyed in on the worker is not a contract.',
            ]],
            'renewed' => ['Permit renewed, new contract still to make.', [
                'Listed once their ePass and TP are with the contractor (e-CLAB).',
                'The contract they are on now ends the day the new one starts.',
            ]],
            'ended' => ['Still with the contractor after their contract ended.', ['Make a new contract, or return them to CLAB by local transfer.']],
            'planned' => ['Contract made, handover still to come.', ['The dates are planned: the contract runs from the handover date.']],
            'running' => ['With the contractor on a contract still running.', ['Those ending within 60 days are in amber.', 'The contractor pays their salary through e-Salary while it runs.']],
        ][$tab];
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Labour'],
        ['label' => 'Outsource Contracts'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">Outsource Contracts</flux:heading>
        <flux:subheading>CLAB's contracts placing outsource workers with contractors, and who has none yet.</flux:subheading>
    </div>

    {{-- Just made: print them for both parties to sign --}}
    @if ($made !== [])
        <flux:callout color="green" icon="circle-check" :heading="count($made) === 1 ? 'Contract made' : count($made).' contracts made'">
            <flux:callout.text>Print {{ count($made) === 1 ? 'it' : 'each' }} for both parties to sign.</flux:callout.text>
            <div class="made-contracts">
                @foreach ($made as $contract)
                    <flux:button size="sm" :href="$contract['url']" target="_blank" wire:key="made-{{ $loop->index }}">
                        Print for {{ $contract['contractor'] }} ({{ $contract['workers'] }})
                    </flux:button>
                @endforeach
            </div>
        </flux:callout>
    @endif

    <div>
        <flux:tabs wire:model.live="tab" scrollable>
            @foreach (\App\Support\PlacementContracts::STATUSES as $key => $label)
                <flux:tab :name="$key">
                    {{ $label }}
                    @if ($counts[$key])
                        <flux:badge size="sm" :color="['none' => 'red', 'renewed' => 'amber', 'ended' => 'amber'][$key] ?? 'zinc'" class="tab-count">{{ number_format($counts[$key]) }}</flux:badge>
                    @endif
                </flux:tab>
            @endforeach
        </flux:tabs>
        <div class="tab-note card-header-text">
            <flux:text inline>{{ $notes[0] }}</flux:text>
            <x-info about="this tab">
                @foreach ($notes[1] as $note)
                    <p>{{ $note }}</p>
                @endforeach
            </x-info>
        </div>
    </div>

    <div class="filter-area">
        <div class="list-filters">
            <flux:input wire:model.live.debounce.300ms="search" icon="search" placeholder="Search worker, passport, contractor, batch, transfer or renewal no..." clearable class="list-search" />

            <flux:select wire:model.live="contractorId" variant="listbox" searchable placeholder="All contractors" class="worker-search" clearable wire:key="contractors-{{ $tab }}">
                @foreach ($this->contractors as $contractor)
                    <flux:select.option :value="(string) $contractor->id" wire:key="contractor-{{ $contractor->id }}">{{ $contractor->name }} ({{ $contractor->workers }})</flux:select.option>
                @endforeach
            </flux:select>

            @if ($this->hasFilters())
                <flux:button variant="filled" wire:click="clearFilters">Clear filters</flux:button>
            @endif
        </div>
    </div>

    <flux:card class="table-card">
        @if ($making && $rows->total() > 0)
            <div class="card-header">
                <flux:text>{{ count($picked) }} selected</flux:text>
                <div class="worker-tools">
                    @if ($picked !== [])
                        <flux:button size="sm" variant="filled" wire:click="clearPicked">Clear</flux:button>
                    @endif
                    @if ($rows->hasPages())
                        <flux:button size="sm" variant="filled" wire:click="pickAll">Select all {{ number_format($rows->total()) }}</flux:button>
                    @endif
                    <flux:button size="sm" variant="primary" wire:click="startMaking" :disabled="$picked === []">Make contracts{{ $picked !== [] ? ' ('.count($picked).')' : '' }}</flux:button>
                </div>
            </div>
        @endif

        <flux:checkbox.group wire:model.live="picked" wire:key="workers-{{ $tab }}">
            <flux:table :paginate="$rows" bleed>
                <flux:table.columns>
                    @if ($making)
                        <flux:table.column class="check-col"><flux:checkbox.all aria-label="Select all workers on this page" /></flux:table.column>
                    @endif
                    <flux:table.column sortable :sorted="$this->sortedBy() === 'name'" :direction="$sortDirection" wire:click="sort('name')">Worker</flux:table.column>
                    <flux:table.column sortable :sorted="$this->sortedBy() === 'contractor'" :direction="$sortDirection" wire:click="sort('contractor')">Contractor</flux:table.column>
                    <flux:table.column sortable :sorted="$this->sortedBy() === 'since'" :direction="$sortDirection" wire:click="sort('since')">{{ $making || $tab === 'planned' ? 'Where they are' : 'With the contractor' }}</flux:table.column>
                    @if ($tab !== 'none')
                        <flux:table.column sortable :sorted="$this->sortedBy() === 'ends_at'" :direction="$sortDirection" wire:click="sort('ends_at')">{{ $ends }}</flux:table.column>
                    @endif
                    <flux:table.column>Permit until</flux:table.column>
                    @if ($making)
                        <flux:table.column>Notes</flux:table.column>
                    @endif
                    <flux:table.column sticky class="sticky-col"><span class="sr-only">Actions</span></flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($rows as $row)
                        @php
                            $key = \App\Support\PlacementContracts::key($row);
                            $worker = $row->worker;
                            $contract = $row->contract;
                            $source = \App\Support\PlacementContracts::source($row, $user);
                            $printUrl = \App\Support\PlacementContracts::printUrl($row, $user);
                            $since = $row->since ? \Illuminate\Support\Carbon::parse($row->since)->format('d M Y') : null;
                            $where = match ($row->kind) {
                                'vdr' => "Arrived {$since}",
                                'transfer' => 'Transfer approved '.$row->transfer->earliestHandoverDate()->format('d M Y'),
                                'renewed' => 'ePass came '.$row->line->epass_received_at?->format('d M Y'),
                                default => $since ? ($tab === 'running' ? "Since {$since}" : "There since {$since}") : '—',
                            };
                            $limit = $making ? $worker?->workLimitProblem($yearFromToday) : null;
                            $keyedIn = $row->status === 'none' && $row->kind === 'placed' ? $worker?->contract_expires_at : null;
                            $renewing = $making && $row->kind === 'placed' && in_array($row->worker_id, $this->inRenewal, true);
                        @endphp
                        <flux:table.row :key="$key" class="hover-row">
                            @if ($making)
                                <flux:table.cell class="check-col">
                                    @if ($this->canMake($row))
                                        <flux:checkbox :value="$key" aria-label="Select {{ $row->name }}" />
                                    @endif
                                </flux:table.cell>
                            @endif
                            <flux:table.cell variant="strong" class="cell-name">
                                @if ($worker)
                                    <flux:link :href="route('labour.workers.show', $worker)" variant="ghost" wire:navigate>{{ $row->name }}</flux:link>
                                @else
                                    {{ $row->name }}
                                @endif
                                <flux:text size="sm">{{ $row->passport_no }}</flux:text>
                            </flux:table.cell>
                            <flux:table.cell class="cell-name">{{ $row->contractor }}</flux:table.cell>
                            <flux:table.cell>
                                {{ $where }}
                                @if ($source)
                                    <flux:text size="sm">
                                        @if ($source['url'])
                                            <flux:link :href="$source['url']" variant="ghost" wire:navigate>{{ $source['label'] }}</flux:link>
                                        @else
                                            {{ $source['label'] }}
                                        @endif
                                    </flux:text>
                                @endif
                            </flux:table.cell>
                            @if ($tab !== 'none')
                                <flux:table.cell>
                                    @if ($contract)
                                        <x-expiry-date :date="$contract->ends_at" :prefix="false" />
                                        <flux:text size="sm">{{ \App\Support\OutsourceContract::periodLabel($contract->period_months) }} from {{ $contract->starts_at->format('d M Y') }}</flux:text>
                                    @elseif ($row->starts_at)
                                        From {{ \Illuminate\Support\Carbon::parse($row->starts_at)->format('d M Y') }}
                                        <flux:text size="sm">{{ \App\Support\OutsourceContract::periodLabel($row->batchWorker?->contract_months ?? $row->transfer?->contractMonths()) }}</flux:text>
                                    @else
                                        —
                                    @endif
                                </flux:table.cell>
                            @endif
                            <flux:table.cell>
                                @if ($worker)
                                    <x-expiry-date :date="$worker->permit_expires_at" :prefix="false" />
                                @else
                                    —
                                @endif
                            </flux:table.cell>
                            @if ($making)
                                <flux:table.cell>
                                    <div class="flex flex-wrap gap-1">
                                        @if ($limit)
                                            <flux:badge size="sm" color="red" inset="top bottom">{{ str_starts_with($limit, 'Past') ? 'Past the 13-year limit' : '13-year limit '.$worker->workLimitDate()->format('d M Y') }}</flux:badge>
                                        @endif
                                        @if ($renewing)
                                            <flux:badge size="sm" color="amber" inset="top bottom">In renewal</flux:badge>
                                        @endif
                                        @if ($keyedIn)
                                            <flux:badge size="sm" color="zinc" inset="top bottom">Expiry keyed in: {{ $keyedIn->format('d M Y') }}</flux:badge>
                                        @endif
                                        @if ($row->kind === 'transfer' && $row->transfer->workers->count() > 1)
                                            <flux:badge size="sm" color="zinc" inset="top bottom">One contract for all {{ $row->transfer->workers->count() }}</flux:badge>
                                        @endif
                                    </div>
                                </flux:table.cell>
                            @endif
                            <flux:table.cell sticky align="end" class="sticky-col">
                                @if ($printUrl || $worker || ($source['url'] ?? null))
                                    <flux:dropdown position="bottom" align="end">
                                        <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $row->name }}" />
                                        <flux:menu>
                                            @if ($printUrl)
                                                <flux:menu.item icon="printer" :href="$printUrl" target="_blank">Print contract</flux:menu.item>
                                            @endif
                                            @if ($worker)
                                                <flux:menu.item icon="user" :href="route('labour.workers.show', ['worker' => $worker, 'tab' => 'employment'])" wire:navigate>View worker</flux:menu.item>
                                            @endif
                                            @if ($source['url'] ?? null)
                                                <flux:menu.item icon="eye" :href="$source['url']" wire:navigate>Open {{ lcfirst($source['label']) }}</flux:menu.item>
                                            @endif
                                        </flux:menu>
                                    </flux:dropdown>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="8">
                                <div class="table-empty">
                                    <flux:heading>{{ $this->hasFilters() ? 'No workers found' : ['none' => 'Every outsource worker has a contract', 'renewed' => 'No new contracts to make', 'ended' => 'No ended contracts', 'planned' => 'No one waits for a handover', 'running' => 'No contracts running'][$tab] }}</flux:heading>
                                    @if ($this->hasFilters())
                                        <flux:text>Try a different search or clear the filters.</flux:text>
                                    @endif
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </flux:checkbox.group>
    </flux:card>

    {{-- The start date and the length of the ticked workers' contracts --}}
    @if ($making)
        <flux:modal name="make-contracts" class="save-view-modal">
            @if ($this->pickedRows->isNotEmpty())
                @php
                    $papers = \App\Support\PlacementContracts::papers($this->pickedRows);
                    $end = $this->contractEnd;
                @endphp
                <form wire:submit="make" class="modal-form">
                    <div>
                        <flux:heading size="lg">Make {{ $papers->count() === 1 ? 'a contract' : $papers->count().' contracts' }}</flux:heading>
                        <div class="card-header-text">
                            <flux:text inline>For {{ count($picked) }} {{ str('worker')->plural(count($picked)) }}. Print and sign {{ $papers->count() === 1 ? 'it' : 'them' }} next.</flux:text>
                            <x-info about="how many contracts are made">
                                <p>Workers of one contractor share a contract. Each VDR batch and local transfer has its own.</p>
                            </x-info>
                        </div>
                    </div>

                    <div class="split-list">
                        @foreach ($papers->take(5) as $paper)
                            @php $from = in_array($paper[0]->kind, ['vdr', 'transfer'], true) ? \App\Support\PlacementContracts::source($paper[0], $user)['label'] : null; @endphp
                            <div wire:key="paper-{{ $loop->index }}">
                                <div class="split-list-title">
                                    <flux:heading>{{ $paper[0]->contractor }}</flux:heading>
                                    <flux:text size="sm">{{ $paper->count() }} {{ str('worker')->plural($paper->count()) }}</flux:text>
                                </div>
                                <flux:text size="sm">{{ $from ? $from.': ' : '' }}{{ $paper->count() <= 3 ? $paper->pluck('name')->join(', ', ' and ') : $paper->take(2)->pluck('name')->join(', ').' and '.($paper->count() - 2).' more' }}</flux:text>
                            </div>
                        @endforeach
                        @if ($papers->count() > 5)
                            <flux:text size="sm">And {{ $papers->count() - 5 }} more {{ str('contract')->plural($papers->count() - 5) }}.</flux:text>
                        @endif
                    </div>
                    <flux:error name="picked" />

                    <flux:date-picker wire:model.live="startsOn" label="Contract start"
                        :min="$this->earliestStart()?->toDateString()" :max="today()->addDays(\App\Support\PlacementContracts::STARTS_WITHIN_DAYS)->toDateString()" />

                    {{-- Usually 12 months; now and then shorter --}}
                    <flux:select wire:model.live="months" label="Contract length">
                        @foreach (range(\App\Support\OutsourceContract::MAX_MONTHS, 1) as $length)
                            <flux:select.option :value="(string) $length">{{ $length }} {{ str('month')->plural($length) }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    @if ($end)
                        <flux:callout icon="calendar" color="sky"
                            :heading="\App\Support\OutsourceContract::periodLabel((int) $months).': '.$this->startDate()->format('d M Y').' to '.$end->format('d M Y')"
                            :text="$this->pickedRows->contains(fn ($row) => in_array($row->kind, ['vdr', 'transfer'], true))
                                ? 'For workers still to be handed over the dates are planned: the handover date sets the final ones.'
                                : 'The workers are due back with CLAB by '.$end->format('d M Y').'.'" />
                    @endif

                    @if ($end && ($past = \App\Support\PlacementContracts::pastPermit($this->pickedRows, $end))->isNotEmpty())
                        <flux:callout icon="triangle-exclamation-point" color="amber" :heading="'Ends after the new permit of '.($past->count() <= 3 ? $past->pluck('name')->join(', ', ' and ') : $past->count().' workers')"
                            text="You can still make it, or pick a shorter length." />
                    @endif

                    <div class="modal-actions">
                        <flux:modal.close>
                            <flux:button variant="filled">Cancel</flux:button>
                        </flux:modal.close>
                        <flux:button type="submit" variant="primary">Make {{ $papers->count() === 1 ? 'contract' : 'contracts' }}</flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>
    @endif
</div>
