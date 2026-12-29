{{-- PLKS renewal's workers (the legacy "List of FCL"), each with their Special Pass: the Workers tab of the renewal and
     the full-page list in its own browser tab ($standalone = true there: no row actions, no Open in new tab). Searched,
     sorted and exported as on a contractor's Workers tab (ListsPermitRenewalWorkers). From the renewal page: $editable
     and $canLeaveOut, what staff may do to a worker there. --}}
@php
    $standalone ??= false;
    $editable ??= false;
    $canLeaveOut ??= false;
    $hasActions = ! $standalone && ($editable || $canLeaveOut);
    $contractor = $renewal->contractor;
    $specialPasses = $this->specialPasses;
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
                {{ $all->count() }} {{ str('worker')->plural($all->count()) }}. Each new permit runs a year from the last one unless changed.@if ($afterApproval) Since the approval each worker goes on alone: a worker Immigration hold up waits on hold, and the others don't wait.@endif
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
                        <flux:menu.item icon="external-link" :href="route('renewals.workers', $renewal)" target="_blank">Open in new tab</flux:menu.item>
                    @endif
                </flux:menu>
            </flux:dropdown>
        </div>
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column align="end">No.</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'name'" :direction="$workerSortDirection" wire:click="sortWorkers('name')">Worker</flux:table.column>
            {{-- Where each worker stands comes first, while the renewal is past the approval --}}
            @if ($afterApproval)
                <flux:table.column sortable :sorted="$workerSort === 'progress'" :direction="$workerSortDirection" wire:click="sortWorkers('progress')">Progress</flux:table.column>
            @endif
            @if ($hasResult)
                <flux:table.column sortable :sorted="$workerSort === 'outcome'" :direction="$workerSortDirection" wire:click="sortWorkers('outcome')">JIM result</flux:table.column>
            @endif
            <flux:table.column sortable :sorted="$workerSort === 'passport_no'" :direction="$workerSortDirection" wire:click="sortWorkers('passport_no')">Passport no.</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'new_passport_no'" :direction="$workerSortDirection" wire:click="sortWorkers('new_passport_no')">New passport no.</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'date_of_birth'" :direction="$workerSortDirection" wire:click="sortWorkers('date_of_birth')">Date of birth</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'nationality'" :direction="$workerSortDirection" wire:click="sortWorkers('nationality')">Nationality</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'next_of_kin_name'" :direction="$workerSortDirection" wire:click="sortWorkers('next_of_kin_name')">Next of kin</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'permit_expires_at'" :direction="$workerSortDirection" wire:click="sortWorkers('permit_expires_at')">Last permit date</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'new_permit_expires_at'" :direction="$workerSortDirection" wire:click="sortWorkers('new_permit_expires_at')">New permit date</flux:table.column>
            <flux:table.column align="end" sortable :sorted="$workerSort === 'renewal_year'" :direction="$workerSortDirection" wire:click="sortWorkers('renewal_year')">Year of renewal</flux:table.column>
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
                        {{-- Their Special Pass, so it isn't missed: opens the application in the contractor's Special Pass tab --}}
                        @if ($pass = $specialPasses->get($worker->id))
                            <a href="{{ route('contractors.show', [$contractor, 'application' => $pass->application_id]) }}" wire:navigate class="special-pass-link" title="{{ $pass->application->reference_no }}">
                                <flux:badge size="sm" :color="$pass->statusColor()" icon="id-card-lanyard">Special Pass · {{ $pass->statusLabel() }}</flux:badge>
                            </a>
                        @endif
                    </flux:table.cell>
                    @if ($afterApproval)
                        <flux:table.cell class="cell-wrap">
                            @if ($worker->stage)
                                <flux:badge size="sm" :color="$worker->progressColor()" :inset="$worker->progressDetail() ? null : 'top bottom'">{{ $worker->progressLabel() }}</flux:badge>
                                @if ($detail = $worker->progressDetail())
                                    <flux:text size="sm">{{ $detail }}</flux:text>
                                @endif
                            @else
                                —
                            @endif
                        </flux:table.cell>
                    @endif
                    @if ($hasResult)
                        <flux:table.cell class="cell-wrap">
                            @if ($worker->outcome)
                                <flux:badge size="sm" :color="$worker->outcomeColor()" inset="top bottom">{{ $worker->outcomeLabel() }}</flux:badge>
                            @else
                                —
                            @endif
                            @if ($worker->outcome_note)
                                <flux:text size="sm">{{ $worker->outcome_note }}</flux:text>
                            @endif
                        </flux:table.cell>
                    @endif
                    <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                    <flux:table.cell>
                        {{ $worker->new_passport_no ?? '—' }}
                        @if ($worker->new_passport_expires_at)
                            <flux:text size="sm">Until {{ $worker->new_passport_expires_at->format('d M Y') }}</flux:text>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>{{ $worker->date_of_birth?->format('d M Y') ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $worker->nationality }}</flux:table.cell>
                    <flux:table.cell>
                        {{ $worker->next_of_kin_name ?? '—' }}
                        @if ($worker->next_of_kin_relationship)
                            <flux:text size="sm">{{ $worker->next_of_kin_relationship }}</flux:text>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>
                        <span @class(['tabular', 'expiry-expired' => $worker->wasExpired()])>{{ $worker->permit_expires_at?->format('d M Y') ?? 'Not on record' }}</span>
                    </flux:table.cell>
                    <flux:table.cell class="tabular">{{ $worker->new_permit_expires_at->format('d M Y') }}</flux:table.cell>
                    <flux:table.cell align="end" class="tabular">{{ $worker->renewal_year ?? '—' }}</flux:table.cell>
                    @if ($hasActions)
                        @php $canLeave = ! $editable && $canLeaveOut && $worker->stage === 'approved'; @endphp
                        <flux:table.cell sticky align="end" class="sticky-col">
                            {{-- What staff may do to this worker, in one menu: nothing shown when there is nothing to do --}}
                            @if ($editable || $canLeave)
                                <flux:dropdown position="bottom" align="end">
                                    <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $worker->name }}" />
                                    <flux:menu>
                                        @if ($editable)
                                            <flux:menu.item icon="pencil" wire:click="editWorker({{ $worker->id }})">Change details</flux:menu.item>
                                            <flux:menu.separator />
                                        @endif
                                        <flux:menu.item icon="user-minus" variant="danger" wire:click="confirmRemove({{ $worker->id }})">
                                            {{ $editable ? 'Take out of the renewal' : 'Leave out: not submitted to FWCMS/JIM' }}
                                        </flux:menu.item>
                                    </flux:menu>
                                </flux:dropdown>
                            @endif
                        </flux:table.cell>
                    @endif
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell :colspan="10 + ($hasResult ? 1 : 0) + ($afterApproval ? 1 : 0) + ($hasActions ? 1 : 0)">
                        <div class="table-empty">
                            @if ($searching)
                                <flux:heading>No workers match "{{ trim($workerSearch) }}"</flux:heading>
                                <flux:text>Try another name, passport no., nationality or next of kin.</flux:text>
                            @else
                                <flux:heading>No workers in this renewal</flux:heading>
                                <flux:text>{{ $editable ? 'Close this draft and start a new renewal with the workers due.' : 'The workers in this renewal will appear here.' }}</flux:text>
                            @endif
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>
