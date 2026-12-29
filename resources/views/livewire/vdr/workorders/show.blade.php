{{-- VDR > Workorder details: the quota, the batches under it, the contractor --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'VDR'],
        ['label' => 'All VDRs', 'href' => route('vdr.workorders.index')],
        ['label' => 'Workorder Details'],
    ]" />

    @php
        $contractor = $workorder->contractor;
        $quota = $workorder->quota;
        $approved = $workorder->quotaApproved();
        $used = $workorder->quotaUsed();
        $left = $workorder->quotaLeft();
        $problem = $workorder->quotaProblem();
        $expiryTone = $quota?->expiryTone();
        $ptm = $workorder->batches->sum('ptm_count');
        // A rejected batch that gave its places back no longer counts
        $batchCount = $workorder->batches->whereNull('places_released_at')->count();
    @endphp

    {{-- Header --}}
    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Workorder Details</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">{{ $workorder->workorder_no }}</flux:text>
                <x-tag-dots :tags="$tags" />
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text variant="strong">{{ $contractor->name }}</flux:text>
                <flux:badge size="sm" :color="$workorder->isOutsource() ? 'sky' : null">{{ $workorder->workerTypeLabel() }} workers</flux:badge>
                @if ($quota?->isExpired())
                    <flux:badge size="sm" color="red">Quota expired</flux:badge>
                @elseif ($left === 0)
                    <flux:badge size="sm" color="zinc">Quota used up</flux:badge>
                @else
                    <flux:badge size="sm" color="green">{{ $left }} {{ str('place')->plural($left) }} left</flux:badge>
                @endif
            </div>
        </div>

        <div class="detail-actions">
            @can('edit-module', 'vdr')
                @if ($problem)
                    <flux:tooltip :content="$problem">
                        <div>
                            <flux:button variant="primary" disabled>Register batch</flux:button>
                        </div>
                    </flux:tooltip>
                @else
                    <flux:button variant="primary" :href="route('vdr.batches.create', $workorder)" wire:navigate>Register batch</flux:button>
                @endif
            @endcan

            <flux:dropdown position="bottom" align="end">
                <flux:button icon="ellipsis" aria-label="More actions" />
                <flux:menu>
                    <x-tag-menu model="tags" :$tags />
                </flux:menu>
            </flux:dropdown>
        </div>
    </div>

    {{-- The quota: approved, applied for, left, and until when --}}
    <flux:card class="stat-strip">
        <x-stat label="Workers approved" icon="ticket" color="teal" :value="$approved">
            @if ($workorder->isLimitedBy446())
                Act 446 allows {{ $approved }} of the quota's {{ $quota->approved_count }}
            @else
                {{ $quota?->approved_at ? 'Approved '.$quota->approved_at->format('d M Y') : 'Approval date not recorded' }}
            @endif
        </x-stat>

        <x-stat label="Applied for" icon="user-plus" color="blue" :value="$used">
            In {{ $batchCount }} {{ str('batch')->plural($batchCount) }}{{ $ptm ? ' · '.$ptm.' did not turn up' : '' }}
        </x-stat>

        <x-stat label="Places left" icon="layers" color="violet" :value="$left" :tone="$quota?->isExpired() && $left ? 'expired' : null">
            {{ match (true) { $quota?->isExpired() => 'Can no longer be used', $left === 0 => 'The quota is used up', default => 'Can still be applied for' } }}
        </x-stat>

        <x-stat label="Quota expires" icon="calendar-clock" color="amber" :value="$quota?->expires_at->format('d M Y') ?? '—'" :tone="$expiryTone">
            @if ($quota)
                @php $days = (int) abs(today()->diffInDays($quota->expires_at)); @endphp
                {{ $quota->isExpired() ? 'Expired '.$days.' '.str('day')->plural($days).' ago' : ($days === 0 ? 'Last day today' : 'In '.$days.' '.str('day')->plural($days)) }}
            @endif
        </x-stat>
    </flux:card>

    @if ($problem)
        <flux:callout :color="$quota?->isExpired() ? 'red' : 'amber'" icon="ticket" :heading="$problem"
            text="No more batches can be registered under this workorder. A new quota approval needs a new workorder." />
    @endif

    {{-- Batches, in the order they were registered --}}
    @php
        $leftAfter = $workorder->quotaLeftAfterEachBatch();
        $found = $this->found;
        $foundIn = $found ? $found['workers']->countBy('vdr_batch_id') : collect();
    @endphp
    <flux:card size="sm" class="table-card">
        <div class="card-header">
            <div>
                <flux:heading>Batches</flux:heading>
                <flux:text class="card-header-text">Each worker in a batch uses one place in the quota, including workers who did not turn up (PTM).</flux:text>
            </div>
            @if ($workorder->batches->isNotEmpty())
                <flux:input wire:model.live.debounce.300ms="workerSearch" icon="search" size="sm" placeholder="Find a worker: passport no. or name" clearable class="worker-search" aria-label="Find a worker in these batches" />
            @endif
        </div>

        {{-- The worker looked for: their batch and where they stand. Their batch is marked in the list below --}}
        @if ($found)
            <div class="found-workers">
                @forelse ($found['workers'] as $worker)
                    @php $standing = $worker->standing($worker->batch); @endphp
                    <div class="found-worker" wire:key="found-{{ $worker->id }}">
                        <flux:icon.map-pin variant="micro" class="text-amber-500" />
                        <flux:text variant="strong">{{ $worker->name }}</flux:text>
                        <flux:text class="tabular">{{ $worker->passport_no }}{{ $worker->labourWorker && $worker->labourWorker->passport_no !== $worker->passport_no ? ', now '.$worker->labourWorker->passport_no : '' }}</flux:text>
                        <flux:text>Batch <flux:link :href="route('vdr.batches.show', $worker->batch)" wire:navigate>{{ $worker->batch->batch_no }}</flux:link></flux:text>
                        <flux:badge size="sm" :color="$standing['color'] ?? $worker->batch->stageColor()">{{ $standing['label'] ?? $worker->batch->stageLabel() }}</flux:badge>
                    </div>
                @empty
                    <flux:text>No worker in these batches has a passport no. or name like "{{ trim($workerSearch) }}".</flux:text>
                @endforelse
                @if ($found['total'] > $found['workers']->count())
                    <flux:text size="sm">{{ $found['total'] - $found['workers']->count() }} more. Type more of the passport no. or name to find one.</flux:text>
                @endif
            </div>
        @endif

        <flux:table bleed container:class="directors-table" class="table-compact">
            <flux:table.columns>
                <flux:table.column>Batch no.</flux:table.column>
                <flux:table.column>Submitted</flux:table.column>
                <flux:table.column>Country</flux:table.column>
                <flux:table.column>Receipt no.</flux:table.column>
                <flux:table.column align="end">Workers</flux:table.column>
                <flux:table.column>Biodata</flux:table.column>
                <flux:table.column align="end">Left after</flux:table.column>
                <flux:table.column>Status</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($workorder->batches as $batch)
                    <flux:table.row :key="'b-'.$batch->id" @class(['hover-row', 'found-row' => $foundIn->has($batch->id)])>
                        <flux:table.cell variant="strong">
                            <flux:link :href="route('vdr.batches.show', $batch)" variant="ghost" wire:navigate>{{ $batch->batch_no }}</flux:link>
                            <flux:button :href="route('vdr.batches.full-page', $batch)" target="_blank" variant="ghost" size="xs" icon="external-link" inset="top bottom" class="open-tab-button"
                                tooltip="Open in new tab" aria-label="Open batch {{ $batch->batch_no }} in a new tab" />
                            @if ($batch->is_replacement)
                                <flux:badge size="sm" color="sky" inset="top bottom">Replacement</flux:badge>
                            @endif
                            @if ($here = $foundIn->get($batch->id))
                                <flux:badge size="sm" color="amber" icon="map-pin" inset="top bottom">{{ $here === 1 ? 'Worker here' : $here.' workers here' }}</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>{{ $batch->submitted_at->format('d M Y') }}</flux:table.cell>
                        <flux:table.cell>{{ $batch->country }}</flux:table.cell>
                        <flux:table.cell>{{ $batch->receipt_no ?? '—' }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular">
                            {{ $batch->workers_count }}
                            @if ($batch->places_released_at)
                                <flux:text size="sm">Places given back</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            {{ \App\Support\VdrBiodata::typeCountsLine(collect(\App\Support\VdrBiodata::typesFor($workorder))->map(fn ($label, $type) => (int) $batch->{$type.'_count'})) }}
                            @if ($batch->ptm_count)
                                <flux:badge size="sm" color="red" inset="top bottom">{{ $batch->ptm_count }} PTM</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ $leftAfter[$batch->id] }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$batch->stageColor()" inset="top bottom">{{ $batch->stageLabel() }}</flux:badge>
                            @if ($batch->to_arrive_count && in_array($batch->status, \App\Models\VdrBatch::ARRIVED_STAGES, true))
                                <flux:badge size="sm" color="amber" inset="top bottom">{{ $batch->to_arrive_count }} still to arrive</flux:badge>
                            @endif
                            <x-done-badge :record="$batch" inset="top bottom" />
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="8">
                            <div class="table-empty">
                                <flux:heading>No batches yet</flux:heading>
                                <flux:text>Register a batch to apply for the first workers under this quota.</flux:text>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    {{-- The contractor, and the workorder with its quota approval --}}
    <div class="grid gap-4 lg:grid-cols-2 items-start">
        <flux:card size="sm">
            <div class="card-header">
                <flux:heading>Contractor</flux:heading>
                @can('module', 'contractor')
                    <flux:button size="xs" variant="subtle" inset="top bottom right" :href="route('contractors.show', $contractor)" wire:navigate>View contractor</flux:button>
                @endcan
            </div>
            <div>
                <div>
                    <flux:text>Company name</flux:text>
                    <flux:heading>{{ $contractor->name }}</flux:heading>
                </div>
                <div>
                    <flux:text>CLAB ID</flux:text>
                    <flux:heading>{{ $contractor->clab_id }}</flux:heading>
                </div>
                <div>
                    <flux:text>CIDB grade</flux:text>
                    <flux:heading>{{ $contractor->cidb_grade }}</flux:heading>
                </div>
                <div>
                    <flux:text>Person in charge</flux:text>
                    <flux:heading>{{ $contractor->pic_name }}</flux:heading>
                </div>
                <div>
                    <flux:text>Phone</flux:text>
                    <flux:heading>{{ $contractor->phone }}</flux:heading>
                </div>
                <div>
                    <flux:text>Email</flux:text>
                    <flux:heading>{{ $contractor->email ?? '—' }}</flux:heading>
                </div>
            </div>
        </flux:card>

        <flux:card size="sm">
            <flux:heading>Workorder</flux:heading>
            <div>
                <div>
                    <flux:text>Workorder no.</flux:text>
                    <flux:heading>{{ $workorder->workorder_no }}</flux:heading>
                </div>
                <div>
                    <flux:text>Worker type</flux:text>
                    <flux:heading>{{ $workorder->workerTypeLabel() }}</flux:heading>
                </div>
                <div>
                    <flux:text>Acknowledgement no.</flux:text>
                    <flux:heading>{{ $workorder->ack_no ?? '—' }}</flux:heading>
                </div>
                <div>
                    <flux:text>Date submitted</flux:text>
                    <flux:heading>{{ $workorder->submitted_at->format('d M Y') }}</flux:heading>
                </div>
                <div>
                    <flux:text>Created by</flux:text>
                    <flux:heading>{{ $workorder->created_by ?? '—' }}</flux:heading>
                </div>
                <div class="sm:col-span-2">
                    <flux:text>Quota approval no.</flux:text>
                    <flux:heading>{{ $quota?->approval_no ?? '—' }}</flux:heading>
                </div>
                <div>
                    <flux:text>Approval date</flux:text>
                    <flux:heading>{{ $quota?->approved_at?->format('d M Y') ?? '—' }}</flux:heading>
                </div>
                <div>
                    <flux:text>Expiry date</flux:text>
                    <flux:heading>
                        <span @class(['expiry-'.$expiryTone => $expiryTone])>{{ $quota?->expires_at->format('d M Y') ?? '—' }}</span>
                    </flux:heading>
                </div>
                @php $act446 = $workorder->act446Quota; @endphp
                <div class="sm:col-span-2">
                    <flux:text>Act 446 approval</flux:text>
                    <flux:heading>{{ $act446 ? $act446->approval_no.' · '.$act446->approved_count.' '.str('worker')->plural($act446->approved_count).', until '.$act446->expires_at->format('d M Y') : '—' }}</flux:heading>
                </div>
            </div>
        </flux:card>
    </div>

    {{-- Basic required documents from the company: picking the date received ticks one off --}}
    @php $receivedCount = collect(\App\Models\VdrWorkorder::REQUIRED_DOCUMENTS)->keys()->filter(fn ($key) => $workorder->documentReceived($key))->count(); @endphp
    <flux:card size="sm">
        <div class="card-header">
            <div>
                <flux:heading>Basic required documents</flux:heading>
                <flux:text class="card-header-text">From the company. Pick the date each was received to tick it off; clear the date to undo.</flux:text>
            </div>
            <flux:badge size="sm" :color="$receivedCount === count(\App\Models\VdrWorkorder::REQUIRED_DOCUMENTS) ? 'green' : 'zinc'">{{ $receivedCount }} of {{ count(\App\Models\VdrWorkorder::REQUIRED_DOCUMENTS) }} received</flux:badge>
        </div>

        <div class="item-list">
            @foreach (\App\Models\VdrWorkorder::REQUIRED_DOCUMENTS as $key => $document)
                @php $got = $workorder->documentReceived($key); @endphp
                <div class="item-row" wire:key="required-{{ $key }}">
                    <div class="item-row-text">
                        <flux:text variant="strong">{{ $loop->iteration }}. {{ $document['label'] }}</flux:text>
                        @if ($document['note'])
                            <flux:text size="sm">{{ $document['note'] }}</flux:text>
                        @endif
                        @if ($got)
                            <div class="item-row-badge">
                                <flux:badge size="sm" color="green" icon="check">Received · ticked off by {{ $got['by'] }}</flux:badge>
                            </div>
                        @endif
                    </div>
                    <div class="item-row-value">
                        @can('edit-module', 'vdr')
                            <flux:date-picker wire:model.live="received.{{ $key }}" size="sm" placeholder="Not received" :max="today()->toDateString()" clearable aria-label="Date received: {{ $document['label'] }}" />
                            <flux:error name="received.{{ $key }}" />
                        @else
                            <flux:text>{{ $got ? \Illuminate\Support\Carbon::parse($got['on'])->format('d M Y') : 'Not received' }}</flux:text>
                        @endcan
                    </div>
                </div>
            @endforeach
        </div>
    </flux:card>

    @include('livewire.vdr.partials.documents', ['documents' => $workorder->documents, 'what' => 'workorder'])

    @include('livewire.vdr.partials.tracking-log', ['logs' => $workorder->logs, 'what' => 'workorder'])
</div>
