{{-- Employment tab: current employer and terms, the VDR application, every employer the worker has had (local transfers), then CLAB's outsource contracts --}}
@php
    $employer = $worker->contractor;
    $employments = $worker->employments;
    $current = $employments->first(fn ($e) => $e->isCurrent());
    $first = $employments->sortBy('started_at')->first();
    $previous = $employments->reject(fn ($e) => $e->isCurrent())->sortByDesc('started_at')->first();
    // An outsourced worker placed by local transfer or brought in by VDR goes back to CLAB when the contract ends.
    $placement = $worker->outsourcePlacement();
    $backTone = \App\Models\Contractor::expiryTone($placement?->contract_ends_at);
@endphp

<flux:card size="sm">
    <div class="card-header">
        <flux:heading>Current employment</flux:heading>
        @can('staff')
            <flux:button size="sm" variant="ghost" icon="pencil" inset="top bottom" wire:click="edit('employment')" aria-label="Edit current employment">Edit</flux:button>
        @endcan
    </div>
    <div>
        <div class="sm:col-span-2">
            <flux:text>Employer</flux:text>
            <flux:heading>
                <flux:link :href="route('contractors.show', $employer)" wire:navigate>{{ $employer->name }}</flux:link>{{ $employer->isClab() ? ' · held until a new contractor takes them' : '' }}
            </flux:heading>
        </div>

        <div>
            <flux:text>CLAB ID</flux:text>
            <flux:heading>{{ $employer->clab_id }}</flux:heading>
        </div>

        <div>
            <flux:text>Location (state)</flux:text>
            <flux:heading>{{ $employer->state }}</flux:heading>
        </div>

        <div>
            <flux:text>Date assigned</flux:text>
            <flux:heading>{{ $current?->started_at->format('d M Y') ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Contract expiry</flux:text>
            <x-expiry-date :date="$worker->contract_expires_at" field />
        </div>

        @if ($placement)
            <div>
                <flux:text>Due back to CLAB</flux:text>
                <flux:heading>
                    <span @class(['tabular', 'expiry-'.$backTone => $backTone]) title="Outsource contract {{ $placement->contract_no }}">
                        @if ($backTone === 'expired') Overdue @endif {{ $placement->contract_ends_at->format('d M Y') }}
                    </span>
                </flux:heading>
            </div>
        @endif

        <div>
            <flux:text>Salary</flux:text>
            <flux:heading>{{ $worker->salary ? 'RM '.number_format($worker->salary, 2) : '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Worker type</flux:text>
            <flux:heading>{{ $worker->typeLabel() }}</flux:heading>
        </div>

        <div>
            <flux:text>Recruiter</flux:text>
            <flux:heading>{{ $worker->recruiter?->name ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Person in charge (CLAB)</flux:text>
            <flux:heading>{{ $worker->person_in_charge ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>JTK submission</flux:text>
            <flux:heading>{{ $worker->jtk_submitted ? 'Submitted' : 'Not submitted' }}</flux:heading>
        </div>

        <div>
            <flux:text>JTK reference no.</flux:text>
            <flux:heading>{{ $worker->jtk_reference_no ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>First employer</flux:text>
            <flux:heading>{{ $first?->contractor->name ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Previous employer</flux:text>
            <flux:heading>{{ $previous?->contractor->name ?? '—' }}</flux:heading>
        </div>
    </div>
</flux:card>

{{-- How the worker was applied for, as on the legacy "Add Labour in Batch" form: from a SKIM VDR batch, or with the worker's record from another system --}}
@php
    $vdrBatch = $worker->vdrBatchWorker?->batch;
    $vdrDate = fn ($date) => $date?->format('d M Y') ?? '—';
@endphp
<flux:card size="sm">
    <div>
        <flux:heading>VDR application</flux:heading>
        <flux:text class="card-header-text">The quota the worker was applied for under, the FWCMS application and the Calling Visa.</flux:text>
    </div>
    <div>
        <div>
            <flux:text>Workorder</flux:text>
            <flux:heading>
                @if ($vdrBatch && auth()->user()->can('staff'))
                    <flux:link :href="route('vdr.workorders.show', $vdrBatch->workorder)" wire:navigate>{{ $vdrBatch->workorder->workorder_no }}</flux:link>
                @else
                    {{ $vdrBatch?->workorder->workorder_no ?? '—' }}
                @endif
            </flux:heading>
        </div>

        <div>
            <flux:text>Batch</flux:text>
            <flux:heading>
                @if ($vdrBatch && auth()->user()->can('staff'))
                    <flux:link :href="route('vdr.batches.show', $vdrBatch)" wire:navigate>{{ $vdrBatch->batch_no }}</flux:link>
                @else
                    {{ $vdrBatch?->batch_no ?? '—' }}
                @endif
            </flux:heading>
        </div>

        <div>
            <flux:text>Biodata type</flux:text>
            <flux:heading>{{ \App\Models\VdrBiodata::TYPES[$worker->biodata_type] ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Source country</flux:text>
            <flux:heading>{{ $worker->source_country ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Quota approval no.</flux:text>
            <flux:heading>{{ $worker->quota_approval_no ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>FWCMS reference no.</flux:text>
            <flux:heading>{{ $worker->fwcms_ref ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Calling Visa receipt no.</flux:text>
            <flux:heading>{{ $worker->cv_receipt_no ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Calling Visa expiry</flux:text>
            <flux:heading>{{ $vdrDate($worker->cv_expires_at) }}</flux:heading>
        </div>

        <div>
            <flux:text>Calling Visa fee paid</flux:text>
            <flux:heading>{{ $vdrDate($worker->cv_fee_paid_at) }}</flux:heading>
        </div>
    </div>
</flux:card>

<flux:card size="sm" class="table-card">
    <div>
        <flux:heading>Employer history</flux:heading>
        <flux:text class="card-header-text">
            @if ($employments->count() > 1)
                {{ $employments->count() }} employers. Moves between CLAB contractors are made by local transfer.
            @else
                One employer since entering Malaysia. Moves between CLAB contractors are made by local transfer.
            @endif
        </flux:text>
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column align="end">No.</flux:table.column>
            <flux:table.column>Company name</flux:table.column>
            <flux:table.column>CLAB ID</flux:table.column>
            <flux:table.column>Location (state)</flux:table.column>
            <flux:table.column>Date assigned</flux:table.column>
            <flux:table.column>Until</flux:table.column>
            <flux:table.column>Local transfer</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($employments as $employment)
                <flux:table.row :key="'employment-'.$employment->id" class="hover-row">
                    <flux:table.cell align="end" class="tabular">{{ $employments->count() - $loop->index }}</flux:table.cell>
                    <flux:table.cell variant="strong">
                        <flux:link :href="route('contractors.show', $employment->contractor)" variant="ghost" wire:navigate>{{ $employment->contractor->name }}</flux:link>
                    </flux:table.cell>
                    <flux:table.cell>{{ $employment->contractor->clab_id }}</flux:table.cell>
                    <flux:table.cell>{{ $employment->contractor->state }}</flux:table.cell>
                    <flux:table.cell>{{ $employment->started_at->format('d M Y') }}</flux:table.cell>
                    <flux:table.cell>
                        @if ($employment->isCurrent())
                            <flux:badge size="sm" color="green" inset="top bottom">Current</flux:badge>
                        @else
                            {{ $employment->ended_at->format('d M Y') }}
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>
                        {{-- The Local Transfer page is for staff; Management see the reference only --}}
                        @if ($employment->localTransfer && auth()->user()->can('staff'))
                            <flux:link :href="route('local-transfers.show', $employment->local_transfer_id)" variant="ghost" wire:navigate>{{ $employment->localTransfer->reference_no }}</flux:link>
                        @else
                            {{ $employment->localTransfer?->reference_no ?? '—' }}
                        @endif
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="7">
                        <div class="table-empty">
                            <flux:heading>No employer history recorded</flux:heading>
                            <flux:text>Employers and local transfers for this worker will appear here.</flux:text>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>

{{-- CLAB's outsource contracts (WorkerContract): the contractor pays the salary through e-Salary while one runs --}}
@if ($worker->contracts->isNotEmpty() || $worker->type === 'outsource')
    <flux:card size="sm" class="table-card">
        <div>
            <flux:heading>Outsource contracts</flux:heading>
            <flux:text class="card-header-text">
                CLAB's contracts placing the worker with a contractor, usually for a year. The contractor pays the salary through e-Salary while one runs.
            </flux:text>
        </div>

        <flux:table bleed container:class="directors-table" class="table-compact">
            <flux:table.columns>
                <flux:table.column>Contract no.</flux:table.column>
                <flux:table.column>Contractor</flux:table.column>
                <flux:table.column>Period</flux:table.column>
                <flux:table.column>Length</flux:table.column>
                <flux:table.column>Status</flux:table.column>
                <flux:table.column>Source</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($worker->contracts as $contract)
                    <flux:table.row :key="'contract-'.$contract->id" class="hover-row">
                        <flux:table.cell variant="strong" class="tabular">{{ $contract->contract_no }}</flux:table.cell>
                        <flux:table.cell>{{ $contract->contractor->name }}</flux:table.cell>
                        <flux:table.cell class="tabular">{{ $contract->starts_at->format('d M Y') }} – {{ $contract->ends_at->format('d M Y') }}</flux:table.cell>
                        <flux:table.cell>{{ \App\Support\OutsourceContract::periodLabel($contract->period_months) }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$contract->statusColor()" inset="top bottom">{{ $contract->statusLabel() }}</flux:badge>
                            @if ($contract->ended_at)
                                <flux:text size="sm">{{ $contract->ended_at->format('d M Y') }}: {{ $contract->end_reason }}</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            {{-- The source pages are for staff; Management see the reference only --}}
                            @if ($contract->localTransfer)
                                @can('staff')
                                    <flux:link :href="route('local-transfers.show', $contract->local_transfer_id)" variant="ghost" wire:navigate>{{ $contract->localTransfer->reference_no }}</flux:link>
                                @else
                                    {{ $contract->localTransfer->reference_no }}
                                @endcan
                            @elseif ($contract->batch)
                                @can('staff')
                                    <flux:link :href="route('vdr.batches.show', $contract->vdr_batch_id)" variant="ghost" wire:navigate>VDR batch {{ $contract->batch->batch_no }}</flux:link>
                                @else
                                    VDR batch {{ $contract->batch->batch_no }}
                                @endcan
                            @else
                                —
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6">
                            <div class="table-empty">
                                <flux:heading>No contract on record</flux:heading>
                                <flux:text>Contracts are made by an outsource local transfer or VDR batch.</flux:text>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>
@endif
