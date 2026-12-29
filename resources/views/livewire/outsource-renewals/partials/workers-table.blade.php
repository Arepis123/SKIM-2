{{-- Outsource renewal's workers, with FOMEMA and where each stands: the Workers tab of the renewal and the full-page
     list in its own browser tab ($standalone = true there: no row actions, no Open in new tab). Searched, sorted and
     exported as on a contractor's Workers tab (ListsOutsourceRenewalWorkers). From the renewal page: $hasActions,
     $editable and $canLeaveOut, what staff may do to a worker there. --}}
@php
    $standalone ??= false;
    $hasActions = ! $standalone && ($hasActions ?? false);
    $editable ??= false;
    $canLeaveOut ??= false;
    $all = $renewal->workers;
    $shown = $this->shownWorkers();
    $searching = trim($workerSearch) !== '';
    $afterApproval = $renewal->isAfterApproval();
    $hasResult = $all->whereNotNull('outcome')->isNotEmpty();
@endphp

<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Workers</flux:heading>
            <flux:text class="card-header-text">
                {{ $all->count() }} {{ str('worker')->plural($all->count()) }}.@if ($afterApproval) Each goes on alone: one waiting for FOMEMA or on hold doesn't hold up the others.@endif
                @if ($searching)
                    Showing {{ $shown->count() }} matching "{{ trim($workerSearch) }}".
                @endif
            </flux:text>
        </div>

        <div class="flex items-center gap-2">
            <div class="w-64">
                <flux:input size="sm" icon="search" placeholder="Search workers" wire:model.live.debounce.300ms="workerSearch" clearable />
            </div>

            <flux:dropdown position="bottom" align="end">
                <flux:button icon:trailing="chevron-down" variant="primary" size="sm">Actions</flux:button>
                <flux:menu>
                    <flux:menu.item icon="download" wire:click="exportWorkers">Export</flux:menu.item>
                    @if (! $standalone)
                        <flux:menu.item icon="external-link" :href="route('outsource-renewals.workers', $renewal)" target="_blank">Open in new tab</flux:menu.item>
                    @endif
                </flux:menu>
            </flux:dropdown>
        </div>
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column align="end">No.</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'name'" :direction="$workerSortDirection" wire:click="sortWorkers('name')">Worker</flux:table.column>
            @if ($afterApproval || $hasResult)
                <flux:table.column sortable :sorted="$workerSort === 'progress'" :direction="$workerSortDirection" wire:click="sortWorkers('progress')">Progress</flux:table.column>
            @endif
            <flux:table.column sortable :sorted="$workerSort === 'fomema'" :direction="$workerSortDirection" wire:click="sortWorkers('fomema')">FOMEMA</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'passport_no'" :direction="$workerSortDirection" wire:click="sortWorkers('passport_no')">Passport no.</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'contractor'" :direction="$workerSortDirection" wire:click="sortWorkers('contractor')">Contractor</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'permit_expires_at'" :direction="$workerSortDirection" wire:click="sortWorkers('permit_expires_at')">Last permit date</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'new_permit_expires_at'" :direction="$workerSortDirection" wire:click="sortWorkers('new_permit_expires_at')">New permit date</flux:table.column>
            <flux:table.column align="end" sortable :sorted="$workerSort === 'renewal_year'" :direction="$workerSortDirection" wire:click="sortWorkers('renewal_year')">Year</flux:table.column>
            @if ($hasActions)
                <flux:table.column sticky class="sticky-col"><span class="sr-only">Actions</span></flux:table.column>
            @endif
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($shown as $worker)
                <flux:table.row :key="'w-'.$worker->id" class="hover-row">
                    <flux:table.cell align="end" class="tabular">{{ $loop->iteration }}</flux:table.cell>
                    <flux:table.cell variant="strong">
                        @if ($worker->labourWorker)
                            <flux:link :href="route('labour.workers.show', $worker->labourWorker)" wire:navigate>{{ $worker->name }}</flux:link>
                        @else
                            {{ $worker->name }}
                        @endif
                    </flux:table.cell>
                    @if ($afterApproval || $hasResult)
                        <flux:table.cell class="cell-wrap">
                            @if ($label = $worker->progressLabel())
                                <flux:badge size="sm" :color="$worker->progressColor()" :inset="$worker->progressDetail() || $worker->outcome_note ? null : 'top bottom'">{{ $label }}</flux:badge>
                                @if ($detail = $worker->progressDetail() ?? $worker->outcome_note)
                                    <flux:text size="sm">{{ $detail }}</flux:text>
                                @endif
                            @else
                                —
                            @endif
                        </flux:table.cell>
                    @endif
                    <flux:table.cell class="cell-wrap">
                        <flux:badge size="sm" :color="$worker->fomemaColor()" :inset="$worker->fomemaDetail() ? null : 'top bottom'">{{ $worker->fomemaLabel() }}</flux:badge>
                        @if ($detail = $worker->fomemaDetail())
                            <flux:text size="sm">{{ $detail }}</flux:text>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>
                        {{ $worker->passport_no }}
                        @if ($worker->new_passport_no)
                            <flux:text size="sm">New: {{ $worker->new_passport_no }}</flux:text>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell class="cell-name">
                        {{ $worker->contractorName() }}
                    </flux:table.cell>
                    <flux:table.cell>
                        <span @class(['tabular', 'expiry-expired' => $worker->permit_expires_at?->isPast() && ! in_array($worker->stage, ['completed'], true)])>{{ $worker->permit_expires_at?->format('d M Y') ?? 'Not on record' }}</span>
                    </flux:table.cell>
                    <flux:table.cell class="tabular">{{ $worker->new_permit_expires_at->format('d M Y') }}</flux:table.cell>
                    <flux:table.cell align="end" class="tabular">{{ $worker->renewal_year ?? '—' }}</flux:table.cell>
                    @if ($hasActions)
                        @php
                            $canSendHome = $worker->canBeSentHome();
                            $onHold = $worker->isOnHold();
                            $canLeave = ! $editable && $canLeaveOut && $worker->stage === 'approved';
                        @endphp
                        <flux:table.cell sticky align="end" class="sticky-col">
                            {{-- What staff may do to this worker, in one menu: nothing shown when there is nothing to do --}}
                            @if ($editable || $onHold || $canSendHome || $canLeave)
                                <flux:dropdown position="bottom" align="end">
                                    <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $worker->name }}" />
                                    <flux:menu>
                                        @if ($editable)
                                            <flux:menu.item icon="pencil" wire:click="editWorker({{ $worker->id }})">Change details</flux:menu.item>
                                        @endif
                                        @if ($onHold)
                                            <flux:menu.item icon="undo-2" wire:click="releaseHold({{ $worker->id }})">Lift the hold</flux:menu.item>
                                        @endif
                                        @if ($canSendHome)
                                            <flux:menu.item icon="plane-takeoff" wire:click="confirmRemove({{ $worker->id }}, true)">Unfit: send home (COM)</flux:menu.item>
                                        @endif
                                        @if ($editable || $canLeave)
                                            @if ($editable || $onHold || $canSendHome)
                                                <flux:menu.separator />
                                            @endif
                                            <flux:menu.item icon="user-minus" variant="danger" wire:click="confirmRemove({{ $worker->id }})">
                                                {{ $editable ? 'Take out of the renewal' : 'Leave out: not submitted to FWCMS/JIM' }}
                                            </flux:menu.item>
                                        @endif
                                    </flux:menu>
                                </flux:dropdown>
                            @endif
                        </flux:table.cell>
                    @endif
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="11">
                        <div class="table-empty">
                            @if ($searching)
                                <flux:heading>No workers match "{{ trim($workerSearch) }}"</flux:heading>
                                <flux:text>Try another name, passport no., permit no. or contractor.</flux:text>
                            @else
                                <flux:heading>No workers in this renewal</flux:heading>
                                <flux:text>Close this draft and open a new renewal.</flux:text>
                            @endif
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>
