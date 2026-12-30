{{-- Renewal > Outsource renewal > Renewal details: the workers with FOMEMA and where each stands, its payment requests,
     the tracking log, the approval and the renewal's details. --}}
<div class="list-page">
    @php
        $draft = $renewal->isDraft();
        // View only in Renewal (Super Admin > Users): nothing can be changed or recorded
        $editsRenewals = auth()->user()->can('edit-module', 'renewal');
        $editable = $draft && $editsRenewals;
        $processProblem = $draft ? $renewal->processProblem() : null;
        // Processed: ticked by its status list's members; it can be taken back while its approval is not decided
        $canProcess = $renewal->canProcess(auth()->user());
        $request = $renewal->approvalRequest;
        $canTakeBack = $editsRenewals && $request?->canBeTakenBackBy(auth()->user());
        $pending = $renewal->pendingSteps();
        $first = collect($pending)->first(fn ($step) => $step['workers']->isNotEmpty()) ?? null;
        $canMarkDone = $renewal->canMarkDone(auth()->user());
        // Rejected in approval: whoever sent it chooses what to undo, and closes it off
        $canCloseOff = $renewal->canCloseOff(auth()->user());
        $workers = $renewal->workers;
        $going = $workers->whereNull('outcome');
        $sentHome = $workers->where('outcome', 'com');
        $afterApproval = $renewal->isAfterApproval();
        $hasResult = $workers->whereNotNull('outcome')->isNotEmpty();
        $untouched = $renewal->status === 'approved' && $workers->every(fn ($worker) => in_array($worker->stage, ['approved', 'completed'], true) && ! $worker->hold_reason && in_array($worker->outcome, [null, 'com'], true));
        $canLeaveOut = $editsRenewals && $afterApproval && $workers->contains('stage', 'approved');
        $whom = fn ($some) => $some->count() === $workers->count() ? '' : ' · '.($some->count() <= 3 ? $some->pluck('name')->join(', ', ' and ') : $some->count().' workers');
        $canFomema = $editsRenewals && $renewal->isOpen() && $workers->contains->isBeforeFwcms();
        $fomemaToCome = $workers->filter(fn ($w) => $w->isBeforeFwcms() && ! in_array($w->fomema_status, ['suitable', 'unfit'], true));
        $unfit = $workers->filter->canBeSentHome();
        $canRequestPayment = $editsRenewals && $renewal->isOpen();
        // Its green cards can be claimed back once it has ended too
        $nextPayment = $editsRenewals ? $renewal->nextPayment() : null;
        $requestFor = $canRequestPayment ? $nextPayment ?? 'fomema' : ($nextPayment === 'green_card' ? $nextPayment : null);
        $permitsEnd = $going->min('permit_expires_at');
        $hasActions = $editsRenewals && $renewal->isOpen();
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'Outsource Renewal', 'href' => route('outsource-renewals.index')],
        ['label' => 'Renewal Details'],
    ]" />

    {{-- Header --}}
    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Outsource Renewal</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">{{ $renewal->workorder_no }}</flux:text>
                <x-tag-dots :tags="$tags" />
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text>{{ $renewal->batchLabel() }}</flux:text>
                <flux:badge size="sm">{{ $renewal->nationality }}</flux:badge>
                <flux:badge size="sm" :color="$renewal->stageColor()">{{ $renewal->stageLabel() }}</flux:badge>
                @if ($onHold = $workers->filter->isOnHold()->count())
                    <flux:badge size="sm" color="amber" icon="clock">{{ $onHold }} on hold</flux:badge>
                @endif
                <x-done-badge :record="$renewal" />
            </div>
        </div>

        <div class="detail-actions">
            @if ($canTakeBack)
                <flux:button wire:click="startTakeBack">Take back to draft</flux:button>
            @endif

            @if ($canProcess)
                @if ($processProblem)
                    <flux:tooltip :content="$processProblem">
                        <div>
                            <flux:button variant="primary" disabled>Mark as processed</flux:button>
                        </div>
                    </flux:tooltip>
                @else
                    <flux:button variant="primary" wire:click="startProcess">Mark as processed</flux:button>
                @endif
            @elseif ($editsRenewals && $first)
                <x-renewal-step-action :step="$first" :$renewal variant="primary" />
            @elseif ($canCloseOff)
                <flux:button variant="primary" wire:click="startCloseOff">Close off</flux:button>
            @elseif ($canMarkDone)
                <flux:button variant="primary" wire:click="startMarkDone">Mark as done</flux:button>
            @endif

            <flux:dropdown position="bottom" align="end">
                <flux:button icon="ellipsis" aria-label="More actions" />
                <flux:menu>
                    @if ($canFomema)
                        <flux:menu.item icon="stethoscope" :href="route('outsource-renewals.fomema', $renewal)" wire:navigate>Record FOMEMA</flux:menu.item>
                    @endif
                    @if ($canRequestPayment)
                        <flux:menu.item icon="banknote" :href="$renewal->paymentPage('fomema')" wire:navigate>Request FOMEMA payment</flux:menu.item>
                    @endif
                    @if ($canFomema || $canRequestPayment)
                        <flux:menu.separator />
                    @endif
                    <x-tag-menu model="tags" :$tags />
                    @if ($editsRenewals && $renewal->canClose())
                        <flux:menu.separator />
                        <flux:menu.item icon="archive" variant="danger" wire:click="startClose">Close renewal</flux:menu.item>
                    @endif
                </flux:menu>
            </flux:dropdown>
        </div>
    </div>

    <flux:card class="stat-strip">
        <x-stat label="Workers" icon="users" color="blue" :value="$going->count() + $workers->where('outcome', 'renewed')->count()">
            {{ $sentHome->isNotEmpty() ? $sentHome->count().' sent home (COM)' : 'Opened '.$renewal->submitted_at->format('d M Y') }}
        </x-stat>

        @php $daysToEnd = $permitsEnd ? (int) today()->diffInDays($permitsEnd, false) : null; @endphp
        <x-stat label="Permits end" icon="calendar" color="violet" :value="$permitsEnd?->format('d M Y') ?? '—'">
            {{ match (true) {
                $renewal->hasEnded() => $renewal->completed_at ? 'Completed '.$renewal->completed_at->format('d M Y') : $renewal->stageLabel(),
                $daysToEnd === null => 'No permit date on record',
                $daysToEnd < 0 => 'Ended '.abs($daysToEnd).' '.str('day')->plural(abs($daysToEnd)).' ago',
                default => 'In '.$daysToEnd.' '.str('day')->plural($daysToEnd),
            } }}
        </x-stat>

        @php $suitable = $workers->where('fomema_status', 'suitable')->count(); @endphp
        <x-stat label="FOMEMA suitable" icon="stethoscope" color="teal" :value="$suitable.' of '.($going->count() + $workers->where('outcome', 'renewed')->count())">
            {{ $fomemaToCome->isNotEmpty() ? $fomemaToCome->count().' to come' : ($unfit->isNotEmpty() ? $unfit->count().' unfit' : 'All results in') }}
        </x-stat>

        @php $paid = $payments->where('status', 'paid'); @endphp
        <x-stat label="Paid" icon="banknote" color="amber" :value="'RM '.number_format((float) $paid->sum('total_amount'), 2)">
            {{ $payments->whereIn('status', \App\Models\PaymentRequest::OPEN_STAGES)->count() ? $payments->whereIn('status', \App\Models\PaymentRequest::OPEN_STAGES)->count().' '.str('request')->plural($payments->whereIn('status', \App\Models\PaymentRequest::OPEN_STAGES)->count()).' not paid' : $paid->count().' '.str('request')->plural($paid->count()).' paid' }}
        </x-stat>
    </flux:card>

    <x-callout-stack>
        {{-- Renewed with a contractor: a new contract each, one for each contractor --}}
        @php $toContract = $this->contractsToMake; @endphp
        @if ($toContract->isNotEmpty())
            <div class="approval-callout">
                <flux:callout color="sky" icon="file-text" inline
                    :heading="'New '.str('contract')->plural($toContract->count()).' to make for '.($toContract->count() <= 3 ? $toContract->pluck('name')->join(', ', ' and ') : $toContract->count().' workers')">
                    <flux:callout.text>
                        Renewed and with a contractor: CLAB places them again, one contract for each contractor.
                        <x-info about="the new contracts">
                            <p>The contract a worker is on with that contractor ends early the day the new one starts.</p>
                            <p>A worker back with CLAB needs none.</p>
                        </x-info>
                    </flux:callout.text>
                    @if ($editsRenewals)
                        <x-slot name="actions">
                            <flux:button size="sm" :href="route('outsource-renewals.contracts', ['renewal' => $renewal->id])" wire:navigate>Make contracts</flux:button>
                        </x-slot>
                    @endif
                </flux:callout>
            </div>
        @endif

        {{-- Where the renewal stands --}}
        @if ($draft && in_array($request?->status, ['returned', 'taken_back'], true))
            <x-approval-callout :request="$request" />
        @elseif ($request && ($renewal->isInApproval() || $untouched))
            {{-- Decided in Notifications, step by step --}}
            <x-approval-callout :request="$request" :next="$untouched" />
        @elseif ($pending !== [])
            @foreach ($pending as $step)
                @if ($step['workers']->isNotEmpty())
                    <div class="approval-callout" wire:key="next-{{ $step['stage'] }}">
                        <flux:callout color="sky" :icon="$step['icon']" :heading="'Next: '.$step['action'].$whom($step['workers'])" inline>
                            <flux:callout.text>
                                {{ $step['text'] }}
                                @isset($step['info'])
                                    <x-info :about="$step['action']">
                                        @foreach ($step['info'] as $point)
                                            <p>{{ $point }}</p>
                                        @endforeach
                                    </x-info>
                                @endisset
                            </flux:callout.text>
                            @if ($editsRenewals && $step['stage'] !== $first['stage'])
                                <x-slot name="actions">
                                    <x-renewal-step-action :$step :$renewal size="sm" />
                                </x-slot>
                            @endif
                        </flux:callout>
                    </div>
                @endif
            @endforeach
            @php
                $atApproved = collect($pending)->firstWhere('stage', 'approved');
                $held = $atApproved['held'] ?? collect();
            @endphp
            @if ($held->isNotEmpty())
                @php
                    $holdDays = \App\Models\OutsourceRenewal::HOLD_DAYS;
                    $overdue = fn ($worker) => (bool) $worker->held_at?->lt(today()->subDays($holdDays));
                    $late = $held->filter($overdue)->count();
                    $since = fn ($worker) => $worker->holdLabel().($worker->held_at ? ' since '.$worker->held_at->format('d M Y') : '');
                @endphp
                <div class="approval-callout" wire:key="held">
                    <flux:callout color="amber" icon="clock" :heading="'On hold'.($whom($held) ?: ' · every worker')" inline>
                        <flux:callout.text>
                            {{ $held->count() === 1 ? $since($held->first()) : $held->groupBy('hold_reason')->map(fn ($some) => $some->first()->holdLabel().' ('.$some->count().')')->join(', ') }}.
                            @if ($late)
                                {{ $held->count() === 1 ? 'Over '.$holdDays.' days' : $late.' over '.$holdDays.' days' }}: follow {{ $late === 1 ? 'it' : 'them' }} up.
                            @endif
                            <x-info about="the workers on hold">
                                @if ($held->count() > 1)
                                    @foreach ($held as $worker)
                                        <p>{{ $worker->name }}: {{ $since($worker) }}{{ $overdue($worker) ? ', over '.$holdDays.' days' : '' }}.</p>
                                    @endforeach
                                @endif
                                <p>Submit them to FWCMS/JIM once it is cleared, or leave them out on the Workers tab.</p>
                            </x-info>
                        </flux:callout.text>
                    </flux:callout>
                </div>
            @endif
        @elseif ($renewal->status === 'completed')
            <div class="approval-callout is-info">
                <flux:callout color="green" icon="circle-check" :heading="'Completed on '.$renewal->completed_at->format('d M Y')"
                    :text="$workers->where('outcome', 'renewed')->count().' of '.$workers->count().' '.str('permit')->plural($workers->count()).' renewed.'.($sentHome->isNotEmpty() ? ' '.$sentHome->count().' sent home (COM).' : '')" />
            </div>
        @elseif (in_array($renewal->status, ['approval_rejected', 'rejected'], true))
            <x-rejection-callout :record="$renewal" what="renewal">Its workers can be in another renewal.</x-rejection-callout>
        @elseif ($renewal->status === 'closed')
            <div class="approval-callout is-info">
                <flux:callout icon="circle-x" :heading="'Closed on '.$renewal->closed_at?->format('d M Y')" :text="'Reason: '.$renewal->close_reason" />
            </div>
        @elseif ($editable)
            @include('livewire.renewals.partials.draft-callout', [
                'stage' => $renewal->status === 'fomema' ? 'FOMEMA started' : 'Draft',
                'ready' => 'FOMEMA results can come later: workers still waiting follow on their own.',
            ])
        @endif

        {{-- FOMEMA: results still to come, and unfit workers to send home --}}
        @if ($canFomema && ($fomemaToCome->isNotEmpty() || $unfit->isNotEmpty()))
            <div class="approval-callout">
                <flux:callout color="amber" icon="stethoscope" inline
                    :heading="collect([$fomemaToCome->isNotEmpty() ? 'FOMEMA to come'.$whom($fomemaToCome) : null, $unfit->isNotEmpty() ? $unfit->count().' unfit' : null])->filter()->join(' · ')">
                    <flux:callout.text>
                        @if ($fomemaToCome->isNotEmpty())
                            {{ $fomemaToCome->whereNull('fomema_status')->count() }} not registered, {{ $fomemaToCome->whereIn('fomema_status', ['registered', 'appealed'])->count() }} waiting for a result.
                        @endif
                        @if ($unfit->isNotEmpty())
                            Send an unfit worker home (COM) on the Workers tab, or record an appeal.
                        @endif
                        <x-info about="FOMEMA">
                            <p>CLAB does the FOMEMA medical. Register the workers on the FOMEMA portal, then key in each result here.</p>
                            <p>Only a worker found suitable can be submitted to FWCMS/JIM.</p>
                            <p>Unfit, or unfit after an appeal, the worker goes home (COM), processed in e-CLAB.</p>
                        </x-info>
                    </flux:callout.text>
                    <x-slot name="actions">
                        <flux:button size="sm" :href="route('outsource-renewals.fomema', ['renewal' => $renewal, 'action' => $fomemaToCome->whereNull('fomema_status')->isNotEmpty() ? 'registered' : 'suitable'])" wire:navigate>Record FOMEMA</flux:button>
                    </x-slot>
                </flux:callout>
            </div>
        @endif

        @include('livewire.renewals.partials.runaway-callout')

        <x-done-callout :record="$renewal" what="renewal" />
    </x-callout-stack>

    {{-- Tabs --}}
    <flux:tab.group class="detail-tabs">
        <flux:tabs wire:model.live="tab" scrollable>
            <flux:tab name="workers">Workers</flux:tab>
            <flux:tab name="payments">
                Payment Requests
                @if ($openPayments = $payments->whereIn('status', \App\Models\PaymentRequest::OPEN_STAGES)->count())
                    <flux:badge size="sm" color="amber" class="tab-count">{{ $openPayments }}</flux:badge>
                @endif
            </flux:tab>
            <flux:tab name="documents">
                Documents
                @if ($renewal->documents->isNotEmpty())
                    <flux:badge size="sm" class="tab-count">{{ $renewal->documents->count() }}</flux:badge>
                @endif
            </flux:tab>
            <flux:tab name="log">
                Tracking Log
                @if ($open = $renewal->logs->filter->isOpen()->count())
                    <flux:badge size="sm" color="amber" class="tab-count">{{ $open }}</flux:badge>
                @endif
            </flux:tab>
            <flux:tab name="approval">Approval</flux:tab>
            <flux:tab name="details">Details</flux:tab>
        </flux:tabs>

        {{-- The workers, with FOMEMA and where each stands --}}
        <flux:tab.panel name="workers" class="tab-panel">
            @include('livewire.outsource-renewals.partials.workers-table')

            @include('livewire.renewals.partials.runaway-card')
        </flux:tab.panel>

        {{-- Its payment requests, only listed: they are made, paid and cancelled in Renewal > Payment Requests --}}
        <flux:tab.panel name="payments" class="tab-panel">
            @include('livewire.payment-requests.partials.renewal-list', ['requestFor' => $requestFor,
                'none' => 'Request the FOMEMA payment once the workers are registered on FOMEMA, and the Lanjutan once they are submitted to FWCMS/JIM. Green cards are claimed back once processed.'])
        </flux:tab.panel>

        {{-- The documents uploaded to the renewal, each for it only or for some of its workers too --}}
        <flux:tab.panel name="documents" class="tab-panel">
            @include('livewire.renewals.partials.documents')
        </flux:tab.panel>

        {{-- FOMEMA started first, ticked as staff register the workers on FOMEMA (Record FOMEMA), then Processed, each
             round of its approval, then each step after it for the workers it is for --}}
        <flux:tab.panel name="approval" class="tab-panel">
            @php
                // FOMEMA started, for every worker not left out: done once registered on FOMEMA, when CLAB starts it (the
                // user, 23 Dec 2026), whatever the result
                $fomemaFor = $workers->whereNotIn('outcome', ['not_submitted']);
                $fomema = ['label' => 'FOMEMA process started', 'for' => $fomemaFor, 'on' => 'fomema_registered_at', 'by' => 'fomema_registered_by',
                    'next' => $renewal->isOpen()];
                $toFwcms = $workers->whereNotIn('outcome', ['com', 'not_submitted']);
                $renewed = $workers->whereNotIn('outcome', ['com', 'not_submitted', 'not_renewed']);
                $after = [
                    ['label' => 'Submitted to FWCMS/JIM', 'for' => $toFwcms, 'on' => 'fwcms_submitted_at', 'by' => 'fwcms_submitted_by', 'stage' => 'approved'],
                    ['label' => 'Lanjutan paid', 'for' => $toFwcms, 'on' => 'paid_at', 'by' => null, 'stage' => 'submitted'],
                    ['label' => 'ePass result', 'for' => $toFwcms, 'on' => 'epass_received_at', 'by' => 'epass_received_by', 'stage' => 'paid'],
                    ['label' => 'Processed GC/TP', 'for' => $renewed->reject->without_gc, 'on' => 'gc_processed_at', 'by' => 'gc_processed_by', 'stage' => 'epass_received'],
                    ['label' => 'CIDB temporary pass (TP CIDB) received', 'for' => $renewed, 'on' => 'tp_received_at', 'by' => 'tp_received_by', 'stage' => 'gc_processed'],
                    ['label' => 'ePass and TP to the contractor (e-CLAB) or CLAB', 'for' => $renewed, 'on' => 'completed_at', 'by' => 'completed_by', 'stage' => 'tp_received'],
                ];
                // A worker kept by CLAB needs no new contract
                $contracts = $this->contractsMade;
                $madeFor = $contracts->keyBy('worker_id');
                $after[] = ['label' => 'New contract with the contractor', 'for' => $renewed->where('completed_via', '!=', 'clab'),
                    'on' => fn ($w) => $madeFor->get($w->worker_id)?->created_at, 'by' => fn ($w) => $madeFor->get($w->worker_id)?->created_by,
                    'stage' => 'completed'];
                // A step done worker by worker: where it stands, who did it and when, from each worker's record
                $progress = function (array $row) use ($afterApproval) {
                    $on = is_string($row['on']) ? fn ($w) => $w->{$row['on']} : $row['on'];
                    $doneBy = is_string($row['by']) ? fn ($w) => $w->{$row['by']} : $row['by'];
                    $done = $row['for']->filter(fn ($w) => $on($w) !== null);
                    $firstOn = $done->map($on)->min();
                    $lastOn = $done->map($on)->max();

                    return [
                        'label' => $row['label'],
                        'status' => match (true) {
                            $row['for']->isEmpty() && $afterApproval => ['Not needed', 'zinc'],
                            $done->isNotEmpty() && $done->count() === $row['for']->count() => ['Done', 'green'],
                            $done->isNotEmpty() => [$done->count().' of '.$row['for']->count().' done', 'sky'],
                            $row['next'] ?? $row['for']->contains(fn ($w) => $w->nextStep() === $row['stage']) => ['Next', 'sky'],
                            default => ['Not yet', 'zinc'],
                        },
                        'by' => $doneBy ? ($done->map($doneBy)->filter()->unique()->join(', ') ?: null) : null,
                        'date' => match (true) {
                            ! $firstOn => null,
                            $firstOn->isSameDay($lastOn) => $firstOn->format('d M Y'),
                            default => $firstOn->format('d M').' – '.$lastOn->format('d M Y'),
                        },
                        'comment' => null,
                    ];
                };
            @endphp
            @include('livewire.renewals.partials.approval', ['before' => [$progress($fomema)], 'after' => array_map($progress, $after)])
        </flux:tab.panel>

        <flux:tab.panel name="log" class="tab-panel">
            @include('livewire.vdr.partials.tracking-log', ['logs' => $renewal->logs, 'what' => 'renewal', 'locked' => $renewal->isDone()])
        </flux:tab.panel>

        <flux:tab.panel name="details" class="tab-panel">
            <flux:card size="sm">
                <flux:heading>Renewal</flux:heading>
                <div>
                    <div>
                        <flux:text>Workorder no.</flux:text>
                        <flux:heading>{{ $renewal->workorder_no }}</flux:heading>
                    </div>
                    <div>
                        <flux:text>Arrival batch</flux:text>
                        <flux:heading>{{ $renewal->arrival_batch_no ? 'Batch '.$renewal->arrival_batch_no : '—' }}</flux:heading>
                    </div>
                    <div>
                        <flux:text>Entry date</flux:text>
                        <flux:heading>{{ $renewal->entered_on?->format('d M Y') ?? '—' }}</flux:heading>
                    </div>
                    <div>
                        <flux:text>Nationality</flux:text>
                        <flux:heading>{{ $renewal->nationality }}</flux:heading>
                    </div>
                    <div>
                        <flux:text>Date opened</flux:text>
                        <flux:heading>{{ $renewal->submitted_at->format('d M Y') }}</flux:heading>
                    </div>
                    <div>
                        <flux:text>Person in charge (CLAB)</flux:text>
                        <flux:heading>{{ $renewal->person_in_charge ?? '—' }}</flux:heading>
                    </div>
                    <div>
                        <flux:text>Opened by</flux:text>
                        <flux:heading>{{ $renewal->created_by }} · {{ $renewal->created_at->format('d M Y') }}</flux:heading>
                    </div>
                    @if ($renewal->closed_at)
                        <div class="sm:col-span-2">
                            <flux:text>Closed</flux:text>
                            <flux:heading>{{ $renewal->closed_at->format('d M Y') }} · {{ $renewal->close_reason }}</flux:heading>
                        </div>
                    @endif
                </div>
            </flux:card>

            {{-- The new contracts for the renewed workers: one for each contractor and dates, printed as one letter --}}
            @if ($this->contractsMade->isNotEmpty())
                <flux:card size="sm" class="table-card">
                    <div>
                        <flux:heading>New contracts</flux:heading>
                        <flux:text class="card-header-text">CLAB's contracts placing the renewed workers with their contractor again.</flux:text>
                    </div>

                    <flux:table bleed container:class="directors-table" class="table-compact">
                        <flux:table.columns>
                            <flux:table.column>Contractor</flux:table.column>
                            <flux:table.column align="end">Workers</flux:table.column>
                            <flux:table.column>Period</flux:table.column>
                            <flux:table.column>Made by</flux:table.column>
                            <flux:table.column></flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($this->contractsMade->groupBy(fn ($contract) => $contract->contractor_id.'-'.$contract->starts_at->toDateString().'-'.$contract->ends_at->toDateString()) as $key => $rows)
                                @php $contract = $rows->first(); @endphp
                                <flux:table.row :key="'contract-'.$key" class="hover-row">
                                    <flux:table.cell variant="strong" class="cell-name">{{ $contract->contractor->name }}</flux:table.cell>
                                    <flux:table.cell align="end" class="tabular">{{ $rows->count() }}</flux:table.cell>
                                    <flux:table.cell class="tabular">{{ $contract->starts_at->format('d M Y') }} – {{ $contract->ends_at->format('d M Y') }}</flux:table.cell>
                                    <flux:table.cell>{{ $contract->created_by ?? '—' }} · {{ $contract->created_at->format('d M Y') }}</flux:table.cell>
                                    <flux:table.cell align="end">
                                        <flux:button size="sm" variant="filled" :href="route('outsource-renewals.contract', $contract)" target="_blank">Print</flux:button>
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </flux:card>
            @endif
        </flux:tab.panel>
    </flux:tab.group>

    @include('livewire.renewals.partials.process-modals', ['note' => 'FOMEMA can still be recorded meanwhile.'])

    {{-- Draft: a worker's new passport and the permit date applied for --}}
    <flux:modal name="outsource-edit-worker" class="save-view-modal">
        @if ($editable && $editing)
            <form wire:submit="saveWorker" class="modal-form">
                <div>
                    <flux:heading size="lg">{{ $editing->name }}</flux:heading>
                    <flux:text class="card-header-text">Passport {{ $editing->passport_no }}. A new passport is saved on the worker's record once the permit is renewed.</flux:text>
                </div>

                <flux:input wire:model="newPassportNo" label="New passport no." badge="If a new one was made" />
                <flux:date-picker wire:model="newPassportExpiry" label="New passport expiry" :min="today()->addDay()->toDateString()" clearable />
                <flux:date-picker wire:model="newPermitDate" label="New permit date" description="Usually a year from the last permit date." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Save</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- Draft: take a worker out. After the approval: leave out a worker still to submit, with why --}}
    <flux:modal name="outsource-remove-worker" class="save-view-modal">
        @if ($editing && ($editable || ($canLeaveOut && $editing->stage === 'approved')))
            <form wire:submit="removeWorker" class="modal-form">
                <div>
                    @if ($editable)
                        <flux:heading size="lg">Take {{ $editing->name }} out of renewal {{ $renewal->workorder_no }}?</flux:heading>
                        <flux:text class="card-header-text">They can be in another renewal.</flux:text>
                    @else
                        <flux:heading size="lg">Leave {{ $editing->name }} out of renewal {{ $renewal->workorder_no }}?</flux:heading>
                        <flux:text class="card-header-text">They won't be submitted to FWCMS/JIM, so their permit is not renewed here.</flux:text>
                    @endif
                </div>

                @unless ($editable)
                    <flux:textarea wire:model="actionReason" label="Reason" rows="2" />
                @endunless

                @if ($editing->needsStatusChoice())
                    @include('livewire.outsource-renewals.partials.status-choice', ['worker' => $editing])
                @endif

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Keep worker</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">{{ $editable ? 'Take out' : 'Leave out' }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- Unfit: the worker goes home (COM), processed in e-CLAB --}}
    <flux:modal name="outsource-send-home" class="save-view-modal">
        @if ($editing && $editing->canBeSentHome() && $hasActions)
            <form wire:submit="sendHome" class="modal-form">
                <div>
                    <flux:heading size="lg">Send {{ $editing->name }} home (COM)?</flux:heading>
                    <flux:text class="card-header-text">
                        FOMEMA: {{ $editing->fomemaLabel() }}. They leave the renewal. Process the COM in e-CLAB.
                    </flux:text>
                </div>

                <flux:textarea wire:model="actionReason" label="Note" badge="Optional" rows="2" />

                @if ($editing->labourWorker)
                    @include('livewire.outsource-renewals.partials.status-choice', ['worker' => $editing])
                @endif

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">Send home</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    @include('livewire.outsource-renewals.partials.progress-modals')
    @include('livewire.renewals.partials.green-card-modal')
    @include('livewire.renewals.partials.runaway-answers-modal')
    <x-close-off-modal :record="$renewal" what="renewal" />
    <x-done-modals :record="$renewal" what="renewal" locks="no more changes or tracking log notes" placeholder="e.g. Missing note added to the tracking log." />
</div>
