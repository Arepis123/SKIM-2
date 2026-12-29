{{-- Local Transfer > Transfer details: same layout as Contractor details --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Local Transfer'],
        ['label' => 'All Local Transfers', 'href' => route('local-transfers.index')],
        ['label' => 'Transfer Details'],
    ]" />

    @php
        $request = $transfer->approvalRequest;
        $from = $transfer->fromContractor;
        $to = $transfer->toContractor;
        $requester = $transfer->requested_by_name ?? $transfer->requestedBy?->name ?? $request?->requesterName();
        $canMarkDone = $transfer->canMarkDone(auth()->user());
        $letters = collect(\App\Models\LocalTransfer::LETTERS)->filter(fn ($letter, $key) => $transfer->hasLetter($key));
        // View only in Local Transfer (Super Admin > Users): no editing, cancelling, contract or handover
        $editsTransfers = auth()->user()->can('edit-module', 'local-transfer');
        $canTakeBack = $editsTransfers && $request?->canBeTakenBackBy(auth()->user());
    @endphp

    {{-- Header --}}
    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Transfer Details</flux:heading>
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
                <flux:button wire:click="startCancel">Cancel transfer</flux:button>
            @endif
            @if ($canTakeBack)
                <flux:button wire:click="startTakeBack">Take back to draft</flux:button>
            @endif
            @if ($editsTransfers && $transfer->isDraft())
                <flux:button variant="primary" :href="route('local-transfers.edit', $transfer)" wire:navigate>Edit</flux:button>
            @endif
            @if ($transfer->hasContract() || $letters->isNotEmpty())
                <flux:dropdown position="bottom" align="end">
                    <flux:button icon:trailing="chevron-down">Print</flux:button>
                    <flux:menu>
                        @if ($transfer->hasContract())
                            <flux:menu.item icon="file-text" :href="route('local-transfers.contract', $transfer)" target="_blank">Outsource contract</flux:menu.item>
                        @endif
                        @foreach ($letters as $key => $letter)
                            <flux:menu.item :icon="$letter['icon']" :href="route('local-transfers.letter', [$transfer, $key])" target="_blank">{{ $letter['label'] }}</flux:menu.item>
                        @endforeach
                    </flux:menu>
                </flux:dropdown>
            @endif
            @if ($needsContract)
                <flux:button variant="primary" wire:click="startContract">Generate Contract</flux:button>
            @elseif ($editsTransfers && $transfer->canHandOver())
                <flux:button variant="primary" wire:click="startHandover">Handover</flux:button>
            @elseif ($canMarkDone)
                <flux:button variant="primary" wire:click="startMarkDone">Mark as done</flux:button>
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
            $request?->currentStep() !== null => [$request->currentStep()->waitingLabel(), 'Sent '.$request->requested_at->format('d M Y')],
            in_array($request?->status, ['approved', 'rejected'], true) => [$request->statusLabel(), $request->decided_at->format('d M Y').' by '.$request->deciderLabel()],
            in_array($request?->status, ['returned', 'taken_back'], true) => [$transfer->isDraft() ? 'Draft' : $request->statusLabel(), $request->statusLabel().' '.$request->decided_at->format('d M Y').' by '.$request->deciderLabel()],
            $request?->status === 'withdrawn' => ['Withdrawn', 'When the transfer was cancelled'],
            $transfer->isDraft() => ['Draft', 'Not sent for approval yet'],
            default => ['—', 'No request on record'],
        };
        [$moved, $movedNote] = match ($transfer->status) {
            'completed' => [$transfer->completed_at->format('d M Y'), $transfer->completed_by ? 'By '.$transfer->completed_by : 'Handed over'],
            'cancelled' => ['Not moved', 'Cancelled '.$transfer->cancelled_at->format('d M Y')],
            'rejected' => ['Not moved', 'Rejected'],
            'approved' => ['Not yet', 'Ready for handover'],
            'draft' => ['Not yet', 'Still a draft'],
            default => ['Not yet', 'Pending approval'],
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
                $transfer->returnDueAt() !== null => [$contractEnd->format('d M Y'), $returnTone === 'overdue' ? 'Overdue by '.$inDays : 'In '.$inDays],
                $transfer->status === 'completed' => [$contractEnd?->format('d M Y') ?? '—', 'Workers no longer on the contract'],
                $transfer->status === 'approved' && $transfer->hasContract() => [$contractEnd->format('d M Y'), 'If handed over on '.$transfer->contract_starts_at->format('d M Y')],
                $transfer->status === 'approved' => ['—', 'Generate the contract first'],
                in_array($transfer->status, ['draft', 'requested'], true) => ['—', 'Usually a year from the handover'],
                default => ['—', 'No contract'],
            };
        }
    @endphp
    <flux:card class="stat-strip">
        <x-stat :label="$transfer->workerTypeLabel().' workers'" icon="users" color="blue" :value="$transfer->workers_count">
            {{ match ($transfer->status) { 'completed' => $transfer->isReturn() ? 'Now held by CLAB' : 'Now with the receiving contractor', 'draft', 'requested', 'approved' => 'Still with the sending contractor', default => 'Stayed with the sending contractor' } }}
        </x-stat>

        <x-stat label="Submitted" icon="send" color="amber" :value="$transfer->submitted_at->format('d M Y')">
            {{ $requester ? 'By '.$requester : 'Requester not on record' }}
        </x-stat>

        <x-stat label="Approval" icon="clipboard-check" color="teal" :value="$decision">
            {{ $decisionNote }}
        </x-stat>

        <x-stat :label="$transfer->needsContract() ? 'Due back to CLAB' : ($transfer->isReturn() ? 'Returned' : 'Transferred')" icon="handshake" color="violet" :value="$moved"
            :tone="match ($returnTone) { 'overdue' => 'expired', 'soon' => 'soon', default => null }">
            {{ $movedNote }}
        </x-stat>
    </flux:card>

    <x-callout-stack>
        {{-- Where it stands, while there is something to act on or explain. Staff can close it for this visit. --}}
        @if ($transfer->status === 'cancelled')
            <div class="approval-callout is-info" x-data="{ open: true }" x-show="open">
                <flux:callout icon="undo-2" :heading="'Cancelled by '.$transfer->cancelled_by.' on '.$transfer->cancelled_at->format('d M Y')" :text="'Reason: '.$transfer->cancel_reason">
                    <x-slot name="controls">
                        <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
                    </x-slot>
                </flux:callout>
            </div>
        @elseif ($transfer->status !== 'completed')
            <x-approval-callout :request="$request" :next="$transfer->status === 'approved'" closable />
        @elseif ($transfer->needsContract() && $returnTone)
            {{-- Outsourced workers must come back to CLAB when the contract ends --}}
            @php $onContract = $transfer->workersOnContract(); @endphp
            <div class="approval-callout" x-data="{ open: true }" x-show="open">
                <flux:callout :color="$returnTone === 'overdue' ? 'red' : 'amber'" icon="calendar"
                    :heading="($returnTone === 'overdue' ? 'Overdue: workers were due back to CLAB on ' : 'Workers due back to CLAB by ').$contractEnd->format('d M Y')"
                    :text="$onContract->count().' outsourced '.str('worker')->plural($onContract->count()).' still with the receiving contractor on the contract. Arrange their return to CLAB.'">
                    <x-slot name="controls">
                        <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
                    </x-slot>
                </flux:callout>
            </div>
        @endif

        {{-- Once it has ended: marked as done for audit, or to mark --}}
        <x-done-callout :record="$transfer" what="transfer" />
    </x-callout-stack>

    {{-- Tabs --}}
    <flux:tab.group class="detail-tabs">
        <flux:tabs wire:model.live="tab" scrollable>
            <flux:tab name="contractors">Contractors</flux:tab>
            <flux:tab name="workers">Workers</flux:tab>
            <flux:tab name="approval">Approval</flux:tab>
            <flux:tab name="documents">Documents</flux:tab>
            <flux:tab name="log">
                Tracking Log
                @if ($open = $transfer->logs->filter->isOpen()->count())
                    <flux:badge size="sm" color="amber" class="tab-count">{{ $open }}</flux:badge>
                @endif
            </flux:tab>
        </flux:tabs>

        {{-- The two contractors, then the transfer itself --}}
        <flux:tab.panel name="contractors" class="tab-panel">
            <div class="grid gap-4">
                @foreach (['Sending contractor' => $from, 'Receiving contractor' => $to] as $role => $contractor)
                    <flux:card size="sm" wire:key="contractor-{{ $contractor->id }}">
                        <div class="card-header">
                            <flux:heading>{{ $role }}</flux:heading>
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
                    @foreach ($request?->steps->filter->isDecided() ?? [] as $step)
                        <div wire:key="decided-{{ $step->id }}">
                            <flux:text>{{ $step->decisionLabel() }}</flux:text>
                            <flux:heading>{{ $step->deciderLabel() ?? '—' }}, {{ $step->decided_at?->format('d M Y') }}{{ $step->note ? ' · '.$step->note : '' }}</flux:heading>
                        </div>
                    @endforeach
                    <div>
                        <flux:text>Worker type</flux:text>
                        <flux:heading>{{ $transfer->workerTypeLabel() }} · {{ match (true) { $transfer->isReturn() => 'returned to CLAB', $transfer->needsContract() => $transfer->contractPeriodLabel().' contract', default => 'moved for good' } }}</flux:heading>
                    </div>
                    @if ($transfer->hasContract())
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
            @include('livewire.local-transfers.partials.workers-table')
        </flux:tab.panel>

        {{-- Each round it was sent in, with its steps. Read only: a step is decided in Notifications --}}
        <flux:tab.panel name="approval" class="tab-panel">
            <x-approval-rounds :requests="$transfer->approvalRequests" what="transfer" />
        </flux:tab.panel>

        {{-- Files kept on the transfer, as on VDR --}}
        <flux:tab.panel name="documents" class="tab-panel">
            @include('livewire.vdr.partials.documents', [
                'documents' => $transfer->documents, 'what' => 'transfer', 'module' => 'local-transfer', 'locked' => $transfer->isDone(),
                'about' => "Documents for this transfer: letters from the contractors, the signed contract and the like.",
            ])
        </flux:tab.panel>

        {{-- What has happened, as on VDR: the transfer's steps, the staff's notes to follow up, and each document uploaded or deleted --}}
        <flux:tab.panel name="log" class="tab-panel">
            @include('livewire.vdr.partials.tracking-log', ['logs' => $transfer->trackingLog(), 'what' => 'transfer', 'module' => 'local-transfer', 'locked' => $transfer->isDone()])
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
                    <flux:callout icon="file-text" color="sky" :heading="'Contract: '.$handoverOn->format('d M Y').' to '.\App\Models\LocalTransfer::contractEnd($handoverOn, $transfer->contractMonths())->format('d M Y')"
                        :text="'The contract runs '.$transfer->contractPeriodLabel().' from the handover date. The workers must be back with CLAB when it ends.'" />
                @endif

                @if ($problem = $transfer->handoverProblem($handoverOn))
                    <flux:callout variant="danger" icon="circle-exclamation-point" heading="Can't be handed over as it stands" :text="$problem" />
                @endif

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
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
                        <flux:select.option :value="$months">{{ $months }} {{ str('month')->plural($months) }}</flux:select.option>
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
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Generate Contract</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- Whoever sent it takes it back, to change it --}}
    <flux:modal name="transfer-take-back" class="save-view-modal">
        @if ($canTakeBack)
            <form wire:submit="takeBack" class="modal-form">
                <x-take-back-text :request="$request" :what="'transfer '.$transfer->reference_no">
                    It becomes a draft, so you can edit it and send it for approval again. No one else can put its workers in another transfer meanwhile.
                </x-take-back-text>

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Keep waiting</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Take back</flux:button>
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
                        {{ $transfer->status === 'requested' ? 'The request for approval is withdrawn, and the workers stay where they are.' : 'The workers stay where they are.' }}
                    </flux:text>
                </div>

                <flux:textarea wire:model="cancelReason" label="Reason" rows="2" placeholder="e.g. The receiving contractor no longer needs the workers." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Keep transfer</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">Cancel transfer</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
    <x-done-modals :record="$transfer" what="transfer" placeholder="e.g. Checked after the correction." />
</div>
