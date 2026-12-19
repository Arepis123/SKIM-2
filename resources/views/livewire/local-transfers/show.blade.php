{{-- Local Transfer > Transfer details: same layout as Contractor details --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Local Transfer'],
        ['label' => 'All local transfers', 'href' => route('local-transfers.index')],
        ['label' => 'Transfer details'],
    ]" />

    @php
        $request = $transfer->approvalRequest;
        $from = $transfer->fromContractor;
        $to = $transfer->toContractor;
        $requester = $transfer->requestedBy?->name ?? $request?->requester?->name;
        $myStep = $transfer->canActOnStep(auth()->user());
        $houRejected = $transfer->hou_outcome === 'rejected';
        $canMarkDone = $transfer->canMarkDone(auth()->user());
        // View only in Local Transfer (Super Admin > Users): no cancelling, contract or handover
        $editsTransfers = auth()->user()->can('edit-module', 'local-transfer');
    @endphp

    {{-- Header --}}
    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Transfer details</flux:heading>
            {{-- Which transfer this is: visible on every tab --}}
            <div class="identity-line">
                <flux:text variant="strong">{{ $transfer->reference_no }}</flux:text>
                <x-tag-dots :tags="$tags" />
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text variant="strong">{{ $from->name }} → {{ $to->name }}</flux:text>
                <flux:badge size="sm" :color="$transfer->stageColor()">{{ $transfer->stageLabel() }}</flux:badge>
                <x-done-badge :record="$transfer" />
                <flux:badge size="sm" :color="$transfer->isOutsource() ? 'sky' : null">{{ $transfer->workerTypeLabel() }} workers</flux:badge>
                @if ($transfer->isReturn())
                    <flux:badge size="sm" color="teal" icon="undo-2">Return to CLAB</flux:badge>
                @elseif ($transfer->isFromClab())
                    <flux:badge size="sm" color="teal" icon="building">From CLAB</flux:badge>
                @endif
                @if ($transfer->isOverdue())
                    <flux:badge size="sm" color="amber" icon="clock">Open {{ $transfer->submitted_at->diffInDays(today()) }} days</flux:badge>
                @endif
            </div>
        </div>

        {{-- Outsource: generate the contract, then hand over. Normal: hand over. --}}
        @php $needsContract = $editsTransfers && $transfer->canGenerateContract() && ! $transfer->hasContract(); @endphp
        <div class="detail-actions">
            @if ($editsTransfers && $transfer->canCancel())
                <flux:button icon="undo-2" wire:click="startCancel">Cancel transfer</flux:button>
            @endif
            @if ($myStep)
                <flux:button icon="x" wire:click="startReject">Reject</flux:button>
                <flux:button variant="primary" icon="check" wire:click="startVerify">Verify</flux:button>
            @endif
            @if ($transfer->hasContract())
                <flux:button icon="printer" :href="route('local-transfers.contract', $transfer)" target="_blank">Print contract</flux:button>
            @endif
            @if ($needsContract)
                <flux:button variant="primary" icon="file-text" wire:click="startContract">Generate Contract</flux:button>
            @elseif ($editsTransfers && $transfer->canHandOver())
                <flux:button variant="primary" icon="handshake" wire:click="startHandover">Handover</flux:button>
            @elseif ($canMarkDone)
                <flux:button variant="primary" icon="check-check" wire:click="startMarkDone">Mark as done</flux:button>
            @endif

            <flux:dropdown position="bottom" align="end">
                <flux:button icon="ellipsis" aria-label="More actions" />
                <flux:menu>
                    <x-tag-menu model="tags" :$tags />
                </flux:menu>
            </flux:dropdown>
        </div>
    </div>

    {{-- Key figures: how far the transfer has gone --}}
    @php
        [$decision, $decisionNote] = match (true) {
            $transfer->isWaitingForHou() => ['HOU Operation', 'Waiting for them to verify it'],
            $houRejected => ['Rejected', $transfer->hou_at->format('d M Y').' by '.$transfer->hou_by.', HOU Operation'],
            $request?->status === 'pending' => ['The CEO', ($transfer->hou_by ? 'Verified by '.$transfer->hou_by : 'Sent').' '.$request->requested_at->format('d M Y')],
            in_array($request?->status, ['approved', 'rejected'], true) => [$request->statusLabel(), $request->decided_at->format('d M Y').' by '.($request->decider?->name ?? 'the CEO')],
            $request?->status === 'withdrawn' => ['Withdrawn', 'When the transfer was cancelled'],
            $transfer->status === 'cancelled' => ['—', 'Cancelled before it was verified'],
            default => ['—', 'No request on record'],
        };
        [$moved, $movedNote] = match ($transfer->status) {
            'completed' => [$transfer->completed_at->format('d M Y'), $transfer->completed_by ? 'By '.$transfer->completed_by : 'Handed over'],
            'cancelled' => ['Not moved', 'Cancelled '.$transfer->cancelled_at->format('d M Y')],
            'rejected' => ['Not moved', 'Rejected'],
            'approved' => ['Not yet', 'Ready for handover'],
            default => ['Not yet', 'Waiting for approval'],
        };
    @endphp
    {{-- Outsource: the last stat is when the workers are due back to CLAB --}}
    @php
        $returnTone = $transfer->returnTone();
        $contractEnd = $transfer->contract_ends_at;
        if ($transfer->needsContract()) {
            $days = $contractEnd ? (int) abs(today()->diffInDays($contractEnd)) : 0;
            $inDays = $days.' '.str('day')->plural($days);
            [$moved, $movedNote] = match (true) {
                $transfer->returnDueAt() !== null => [$contractEnd->format('d M Y'), $returnTone === 'overdue' ? 'Overdue by '.$inDays : 'In '.$inDays.' · '.$transfer->contract_no],
                $transfer->status === 'completed' => [$contractEnd?->format('d M Y') ?? '—', 'Workers no longer on the contract'],
                $transfer->status === 'approved' && $transfer->hasContract() => [$contractEnd->format('d M Y'), 'If handed over on '.$transfer->contract_starts_at->format('d M Y')],
                $transfer->status === 'approved' => ['—', 'Generate the contract first'],
                $transfer->status === 'requested' => ['—', 'Usually a year from the handover'],
                default => ['—', 'No contract'],
            };
        }
    @endphp
    <flux:card class="stat-strip">
        <x-stat :label="$transfer->workerTypeLabel().' workers'" icon="users" color="blue" :value="$transfer->workers_count">
            {{ match ($transfer->status) { 'completed' => $transfer->isReturn() ? 'Now held by CLAB' : 'Now with the receiving contractor', 'requested', 'approved' => 'Still with the sending contractor', default => 'Stayed with the sending contractor' } }}
        </x-stat>

        <x-stat label="Submitted" icon="send" color="amber" :value="$transfer->submitted_at->format('d M Y')">
            {{ $requester ? 'By '.$requester : 'Requester not on record' }}
        </x-stat>

        <x-stat :label="$transfer->status === 'requested' ? 'Waiting for' : 'Approval'" icon="clipboard-check" color="teal" :value="$decision">
            {{ $decisionNote }}
        </x-stat>

        <x-stat :label="$transfer->needsContract() ? 'Due back to CLAB' : ($transfer->isReturn() ? 'Returned' : 'Transferred')" icon="handshake" color="violet" :value="$moved"
            :tone="match ($returnTone) { 'overdue' => 'expired', 'soon' => 'soon', default => null }">
            {{ $movedNote }}
        </x-stat>
    </flux:card>

    {{-- Where it stands, while there is something to act on or explain. Staff can close it for this visit. --}}
    @if ($transfer->status === 'cancelled')
        <div class="approval-callout" x-data="{ open: true }" x-show="open">
            <flux:callout icon="undo-2" :heading="'Cancelled by '.$transfer->cancelled_by.' on '.$transfer->cancelled_at->format('d M Y')" :text="'Reason: '.$transfer->cancel_reason">
                <x-slot name="controls">
                    <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
                </x-slot>
            </flux:callout>
        </div>
    @elseif ($transfer->isWaitingForHou())
        {{-- HOU Operation's step, then the CEO's --}}
        @php $holders = \App\Models\User::inPosition('hou_operation', \App\Models\LocalTransfer::MODULE)->orderBy('name')->pluck('name'); @endphp
        <div class="approval-callout">
            <flux:callout :color="$myStep ? 'sky' : 'amber'" :icon="$myStep ? 'user-check' : 'clock'"
                :heading="($myStep ? 'Your step: ' : 'Waiting for HOU Operation: ').'verify the transfer (step 1 of 2)'">
                <flux:callout.text>
                    @if ($myStep)
                        Check the contractors and the workers, then verify it.
                        <x-info about="your step">
                            <p>The CEO approves it next.</p>
                            <p>If something is wrong, reject it with the reason.</p>
                        </x-info>
                    @elseif ($holders->isNotEmpty())
                        {{ $holders->join(', ', ' or ') }} can do this step.
                        <x-info about="this step">
                            <p>They have been notified. The CEO approves it next.</p>
                        </x-info>
                    @else
                        No one holds the HOU Operation approval step yet.
                        <x-info about="this step">
                            <p>A Super Admin can do it, or give the approval step to someone in Super Admin > Users.</p>
                            <p>The CEO approves it next.</p>
                        </x-info>
                    @endif
                </flux:callout.text>
            </flux:callout>
        </div>
    @elseif ($houRejected)
        <div class="approval-callout">
            <flux:callout color="red" icon="circle-x" :heading="'Rejected by '.$transfer->hou_by.' (HOU Operation) on '.$transfer->hou_at->format('d M Y')"
                :text="'Reason: '.$transfer->hou_note" />
        </div>
    @elseif ($transfer->status !== 'completed')
        <x-approval-callout :request="$request" :next="$transfer->status === 'approved'" closable />
    @elseif ($transfer->needsContract() && $returnTone)
        {{-- Outsourced workers must come back to CLAB when the contract ends --}}
        @php $onContract = $transfer->workersOnContract(); @endphp
        <div class="approval-callout" x-data="{ open: true }" x-show="open">
            <flux:callout :color="$returnTone === 'overdue' ? 'red' : 'amber'" icon="calendar"
                :heading="($returnTone === 'overdue' ? 'Overdue: workers were due back to CLAB on ' : 'Workers due back to CLAB by ').$contractEnd->format('d M Y')"
                :text="$onContract->count().' outsourced '.str('worker')->plural($onContract->count()).' still with the receiving contractor on contract '.$transfer->contract_no.'. Arrange their return to CLAB.'">
                <x-slot name="controls">
                    <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
                </x-slot>
            </flux:callout>
        </div>
    @endif

    {{-- Once it has ended: marked as done for audit, or to mark --}}
    <x-done-callout :record="$transfer" what="transfer" />

    {{-- Tabs --}}
    <flux:tab.group class="detail-tabs">
        <flux:tabs wire:model.live="tab" scrollable>
            <flux:tab name="contractors">Contractors</flux:tab>
            <flux:tab name="workers">Workers</flux:tab>
            <flux:tab name="approval">Approval</flux:tab>
            <flux:tab name="activity">Activity</flux:tab>
        </flux:tabs>

        {{-- The two contractors, then the transfer itself --}}
        <flux:tab.panel name="contractors" class="tab-panel">
            <div class="grid gap-4">
                @foreach (['Sending contractor' => $from, 'Receiving contractor' => $to] as $role => $contractor)
                    <flux:card size="sm" wire:key="contractor-{{ $contractor->id }}">
                        <div class="card-header">
                            <flux:heading>{{ $role }}</flux:heading>
                            @can('module', 'contractor')
                                <flux:button size="xs" variant="subtle" icon:trailing="chevron-right" inset="top bottom right" :href="route('contractors.show', $contractor)" wire:navigate>View contractor</flux:button>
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
                                <flux:text>Status</flux:text>
                                <flux:badge size="sm" :color="$contractor->statusColor()">{{ $contractor->statusLabel() }}</flux:badge>
                            </div>
                            <div>
                                <flux:text>CIDB grade</flux:text>
                                <flux:heading>{{ $contractor->cidb_grade }}</flux:heading>
                            </div>
                            <div>
                                <flux:text>Workers on record</flux:text>
                                <flux:heading>{{ number_format($contractor->workers) }}</flux:heading>
                            </div>
                            <div>
                                <flux:text>Person in charge</flux:text>
                                <flux:heading>{{ $contractor->pic_name }}</flux:heading>
                            </div>
                            <div>
                                <flux:text>PIC phone</flux:text>
                                <flux:heading>{{ $contractor->phone }}</flux:heading>
                            </div>
                            <div class="sm:col-span-2">
                                <flux:text>Address</flux:text>
                                <flux:heading>{{ implode(', ', $contractor->hqAddressLines()) ?: '—' }}</flux:heading>
                            </div>
                        </div>
                    </flux:card>
                @endforeach
            </div>

            <flux:card size="sm">
                <flux:heading>Transfer</flux:heading>
                <div>
                    <div>
                        <flux:text>Reference</flux:text>
                        <flux:heading>{{ $transfer->reference_no }}</flux:heading>
                    </div>
                    <div>
                        <flux:text>Requested by</flux:text>
                        <flux:heading>{{ $requester ?? '—' }}</flux:heading>
                    </div>
                    @if ($transfer->hou_outcome)
                        <div>
                            <flux:text>{{ $houRejected ? 'Rejected by HOU Operation' : 'Verified by HOU Operation' }}</flux:text>
                            <flux:heading>{{ $transfer->hou_by }}, {{ $transfer->hou_at->format('d M Y') }}{{ $transfer->hou_note ? ' · '.$transfer->hou_note : '' }}</flux:heading>
                        </div>
                    @endif
                    <div>
                        <flux:text>Worker type</flux:text>
                        <flux:heading>{{ $transfer->workerTypeLabel() }} · {{ match (true) { $transfer->isReturn() => 'returned to CLAB', $transfer->needsContract() => $transfer->contractPeriodLabel().' contract', default => 'moved for good' } }}</flux:heading>
                    </div>
                    @if ($transfer->hasContract())
                        <div>
                            <flux:text>Contract no.</flux:text>
                            <flux:heading>
                                <flux:link :href="route('local-transfers.contract', $transfer)" target="_blank">{{ $transfer->contract_no }}</flux:link>
                            </flux:heading>
                        </div>
                        <div>
                            <flux:text>Contract period</flux:text>
                            <flux:heading>{{ $transfer->contract_starts_at->format('d M Y') }} – {{ $transfer->contract_ends_at->format('d M Y') }}{{ $transfer->status === 'completed' ? '' : ' (planned)' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Contract generated</flux:text>
                            <flux:heading>{{ $transfer->contract_generated_at?->format('d M Y') ?? '—' }}{{ $transfer->contract_generated_by ? ' by '.$transfer->contract_generated_by : '' }}</flux:heading>
                        </div>
                    @endif
                    <div>
                        <flux:text>Reason</flux:text>
                        <flux:heading>{{ $transfer->reason ?? '—' }}</flux:heading>
                    </div>
                    @if ($request?->decision_note)
                        <div>
                            <flux:text>Note from the CEO</flux:text>
                            <flux:heading>{{ $request->decision_note }}</flux:heading>
                        </div>
                    @endif
                    @if ($transfer->status === 'cancelled')
                        <div>
                            <flux:text>Why it was cancelled</flux:text>
                            <flux:heading>{{ $transfer->cancel_reason }}</flux:heading>
                        </div>
                    @endif
                </div>
            </flux:card>
        </flux:tab.panel>

        {{-- The workers in the transfer, and where each one is now --}}
        <flux:tab.panel name="workers" class="tab-panel">
            <flux:card size="sm" class="table-card">
                <div class="card-header">
                    <div>
                        <flux:heading>Workers</flux:heading>
                        <flux:text class="card-header-text">
                            @switch ($transfer->status)
                                @case('completed')
                                    {{ $transfer->workersLabel() }} moved on {{ $transfer->completed_at->format('d M Y') }}.
                                    @break
                                @case('requested')
                                @case('approved')
                                    {{ $transfer->workersLabel() }} in this transfer. Each one's employment changes at handover.
                                    @break
                                @default
                                    {{ $transfer->workersLabel() }} in this transfer. They stayed where they were.
                            @endswitch
                        </flux:text>
                    </div>
                </div>

                <flux:table bleed container:class="directors-table" class="table-compact">
                    <flux:table.columns>
                        <flux:table.column>Worker</flux:table.column>
                        <flux:table.column>Passport no.</flux:table.column>
                        <flux:table.column>Nationality</flux:table.column>
                        <flux:table.column>Permit expiry</flux:table.column>
                        <flux:table.column>Status</flux:table.column>
                        <flux:table.column>Now with</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @forelse ($transfer->workers as $worker)
                            @php $tone = \App\Models\Contractor::expiryTone($worker->permit_expires_at); @endphp
                            <flux:table.row :key="'w-'.$worker->id" class="hover-row">
                                <flux:table.cell variant="strong">
                                    <flux:link :href="route('labour.workers.show', $worker)" variant="ghost" wire:navigate>{{ $worker->name }}</flux:link>
                                </flux:table.cell>
                                <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                                <flux:table.cell>{{ $worker->nationality }}</flux:table.cell>
                                <flux:table.cell>
                                    <span @class(['expiry-'.$tone => $tone])>{{ $worker->permit_expires_at?->format('d M Y') ?? '—' }}</span>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge size="sm" :color="$worker->statusColor()" inset="top bottom">{{ $worker->statusLabel() }}</flux:badge>
                                </flux:table.cell>
                                <flux:table.cell>{{ $worker->contractor?->name ?? '—' }}</flux:table.cell>
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell colspan="6">
                                    <div class="table-empty">
                                        <flux:heading>No workers on record</flux:heading>
                                        <flux:text>The workers in this transfer will appear here.</flux:text>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </flux:card>
        </flux:tab.panel>

        {{-- The approval chain: HOU Operation, then the CEO, as on VDR and Renewal --}}
        <flux:tab.panel name="approval" class="tab-panel">
            <flux:card size="sm" class="table-card">
                <div class="card-header">
                    <div>
                        <flux:heading>Approval</flux:heading>
                        <flux:text class="card-header-text">The steps are done in this order; either step can reject the transfer, which ends it.</flux:text>
                    </div>
                </div>

                <flux:table bleed container:class="directors-table" class="table-compact">
                    <flux:table.columns>
                        <flux:table.column>Step</flux:table.column>
                        <flux:table.column>Status</flux:table.column>
                        <flux:table.column>Processed by</flux:table.column>
                        <flux:table.column>Date</flux:table.column>
                        <flux:table.column>Comment</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($transfer->approvalRows() as $key => $row)
                            <flux:table.row :key="'step-'.$key">
                                <flux:table.cell variant="strong">{{ $loop->iteration }}. {{ $row['label'] }}</flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge size="sm" :color="$row['color']" inset="top bottom">{{ $row['status'] }}</flux:badge>
                                </flux:table.cell>
                                <flux:table.cell>{{ $row['by'] ?? '—' }}</flux:table.cell>
                                <flux:table.cell class="tabular">{{ $row['at']?->format('d M Y, g:i a') ?? '—' }}</flux:table.cell>
                                <flux:table.cell class="cell-wrap">{{ $row['comment'] ?? '—' }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </flux:card>
        </flux:tab.panel>

        {{-- What has happened to the transfer, newest first --}}
        <flux:tab.panel name="activity" class="tab-panel">
            <flux:card size="sm">
                <flux:heading>Activity</flux:heading>
                <flux:text class="card-header-text">The request, HOU Operation's check, the CEO's decision, and the handover or cancellation.</flux:text>

                <flux:timeline align="start" class="activity-full">
                    @foreach (array_reverse($transfer->activity()) as $event)
                        <flux:timeline.item>
                            <flux:timeline.indicator :color="$event['type'] === 'rejected' ? 'red' : null">
                                <flux:icon :name="$event['icon']" variant="micro" />
                            </flux:timeline.indicator>
                            <flux:timeline.content>
                                <flux:heading>{{ $event['label'] }}{{ $event['by'] ? ' by '.$event['by'] : '' }}</flux:heading>
                                @if ($event['text'])
                                    <flux:text>{{ $event['text'] }}</flux:text>
                                @endif
                                <flux:text size="sm" class="activity-date tabular">{{ $event['at']->format($event['timed'] ? 'd M Y, g:i a' : 'd M Y') }}</flux:text>
                            </flux:timeline.content>
                        </flux:timeline.item>
                    @endforeach
                </flux:timeline>
            </flux:card>
        </flux:tab.panel>
    </flux:tab.group>

    {{-- Handover: move the workers --}}
    <flux:modal name="transfer-handover" class="save-view-modal">
        @if ($transfer->canHandOver())
            <form wire:submit="handOver" class="modal-form">
                <div>
                    <flux:heading size="lg">Handover {{ $transfer->reference_no }}</flux:heading>
                    <flux:text class="card-header-text">
                        @if ($transfer->isReturn())
                            On the handover date, each worker's employment with {{ $from->name }} ends and CLAB holds them until a new contractor takes them. Any contract they are on ends that day. Workers whose permit is still valid stay Hired; any whose permit has expired become Permit Expired.
                        @else
                            On the handover date, each worker's employment with {{ $from->name }} ends and a new one with {{ $to->name }} starts.
                        @endif
                    </flux:text>
                </div>

                <flux:date-picker wire:model.live="handoverDate" label="Handover date" :min="$transfer->earliestHandoverDate()->toDateString()" :max="today()->toDateString()" />

                @php $handoverOn = $handoverDate ? \Illuminate\Support\Carbon::parse($handoverDate) : null; @endphp
                @if ($transfer->needsContract() && $transfer->hasContract() && $handoverOn)
                    <flux:callout icon="file-text" color="sky" :heading="'Contract '.$transfer->contract_no.': '.$handoverOn->format('d M Y').' to '.\App\Models\LocalTransfer::contractEnd($handoverOn, $transfer->contractMonths())->format('d M Y')"
                        :text="'The contract runs '.$transfer->contractPeriodLabel().' from the handover date. The workers must be back with CLAB when it ends.'" />
                @endif

                @if ($problem = $transfer->handoverProblem($handoverOn))
                    <flux:callout variant="danger" icon="circle-exclamation-point" heading="Can't be handed over as it stands" :text="$problem" />
                @endif

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" :disabled="(bool) $problem">Hand over {{ $transfer->workersLabel() }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- Outsource: CLAB's contract (usually a year) for the receiving contractor, generated before the handover --}}
    <flux:modal name="transfer-contract" class="save-view-modal">
        @if ($transfer->canGenerateContract())
            <form wire:submit="generateContract" class="modal-form">
                <div>
                    <flux:heading size="lg">Generate contract for {{ $transfer->reference_no }}</flux:heading>
                    <flux:text class="card-header-text">
                        CLAB places {{ $transfer->workersLabel() }} with {{ $to->name }}, usually for a year. They must come back to CLAB when the contract ends.
                    </flux:text>
                </div>

                <flux:date-picker wire:model.live="contractStart" label="Contract start" description="The planned handover date. The actual handover date sets the final dates."
                    :min="$transfer->earliestHandoverDate()->toDateString()" :max="today()->addDays(90)->toDateString()" />

                {{-- Usually 12 months; now and then shorter --}}
                <flux:select wire:model.live="contractMonths" label="Contract length">
                    @foreach (range(\App\Support\OutsourceContract::MAX_MONTHS, 1) as $months)
                        <flux:select.option :value="$months">{{ $months }} {{ str('month')->plural($months) }}{{ $months === \App\Support\OutsourceContract::MONTHS ? ' (usual)' : '' }}</flux:select.option>
                    @endforeach
                </flux:select>

                @if ($contractStart && (int) $contractMonths > 0)
                    @php
                        $startsOn = \Illuminate\Support\Carbon::parse($contractStart);
                        $endsOn = \App\Models\LocalTransfer::contractEnd($startsOn, min((int) $contractMonths, \App\Support\OutsourceContract::MAX_MONTHS));
                    @endphp
                    <flux:callout icon="calendar" color="sky" :heading="\App\Support\OutsourceContract::periodLabel((int) $contractMonths).': '.$startsOn->format('d M Y').' to '.$endsOn->format('d M Y')"
                        :text="'The workers are due back with CLAB by '.$endsOn->format('d M Y').'.'" />
                @endif

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" icon="file-text">Generate Contract</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- HOU Operation's step: verify, then the CEO approves --}}
    <flux:modal name="transfer-verify" class="save-view-modal">
        @if ($myStep)
            <form wire:submit="verify" class="modal-form">
                <div>
                    <flux:heading size="lg">Verify transfer {{ $transfer->reference_no }}</flux:heading>
                    <flux:text class="card-header-text">Then it goes to the CEO for approval.</flux:text>
                </div>

                <flux:textarea wire:model="stepComment" label="Comment" badge="Optional" rows="2" placeholder="e.g. Quota and workers checked." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" icon="check">Verify</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    <flux:modal name="transfer-reject" class="save-view-modal">
        @if ($myStep)
            <form wire:submit="reject" class="modal-form">
                <div>
                    <flux:heading size="lg">Reject transfer {{ $transfer->reference_no }}?</flux:heading>
                    <flux:text class="card-header-text">It ends here and the workers stay where they are. {{ $requester ?? 'Whoever requested it' }} is told why.</flux:text>
                </div>

                <flux:textarea wire:model="rejectReason" label="Reason" rows="2" placeholder="e.g. The receiving contractor has no quota for these workers." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger" icon="x">Reject transfer</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- Cancel before the handover --}}
    <flux:modal name="transfer-cancel" class="save-view-modal">
        @if ($transfer->canCancel())
            <form wire:submit="cancel" class="modal-form">
                <div>
                    <flux:heading size="lg">Cancel transfer {{ $transfer->reference_no }}?</flux:heading>
                    <flux:text class="card-header-text">
                        {{ $request?->status === 'pending' ? "The request for the CEO's approval is withdrawn, and the workers stay where they are." : 'The workers stay where they are.' }}
                    </flux:text>
                </div>

                <flux:textarea wire:model="cancelReason" label="Reason" rows="2" placeholder="e.g. The receiving contractor no longer needs the workers." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="ghost">Keep transfer</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">Cancel transfer</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
    <x-done-modals :record="$transfer" what="transfer" placeholder="e.g. Checked after the correction." />
</div>
