{{-- VDR > Workorder > Batch details: the quota at this batch, the workers, Received and Processed with the approval, the tracking log, the batch's details.
     Also opened on its own in a new tab ($standalone, FullPage): no breadcrumbs, and a Close button. --}}
<div class="list-page">
    @php
        $workorder = $batch->workorder;
        $contractor = $workorder->contractor;
        $quota = $workorder->quota;
        $snapshot = $batch->quotaSnapshot();
        $types = $batch->biodataTypeCounts();
        $ptm = $batch->workers->where('is_ptm', true)->count();
        $draft = $batch->canChangeWorkers();
        // View only in VDR (Super Admin > Users): the draft can't be changed, nor the batch moved on or closed
        $editsVdr = auth()->user()->can('edit-module', 'vdr');
        $editable = $draft && $editsVdr;
        $quotaProblem = $workorder->quotaProblem();
        // Received, then Processed: ticked by their status lists' members, while nothing is in the way
        $tick = $batch->nextTick();
        $myTick = $batch->canTick(auth()->user());
        $tickProblem = $myTick ? $batch->tickProblem() : null;
        $canSendBack = $batch->canSendBack(auth()->user());
        $request = $batch->approvalRequest;
        $canTakeBack = $editsVdr && $request?->canBeTakenBackBy(auth()->user());
        // Each worker goes on alone, so several steps can wait at once: the first is the header's button, the others have theirs beside them
        $steps = $batch->pendingSteps();
        $next = collect($steps)->first();
        $letters = collect(\App\Models\VdrBatch::LETTERS)->filter(fn ($letter, $key) => $batch->hasLetter($key));
        // "Aung Min and Kyaw Zin", or "5 workers"; after a step or a period, nothing when it is every worker
        $named = fn ($some) => $some->count() <= 3 ? $some->pluck('name')->join(', ', ' and ') : $some->count().' workers';
        $whom = fn ($some) => $some->count() === $batch->workers->count() ? '' : ' · '.$named($some);
        $noClabQuota = $batch->status === 'approved' && $this->clabQuotas->isEmpty()
            ? "No CLAB quota has {$batch->workers->count()} places left for workers from {$batch->country}. Add one on the Quota page."
            : null;
        // The other kind of visa than the one the batch's workers come on, or one that no longer holds a worker back: recorded alongside
        $evisaOpen = $editsVdr && ($batch->evisaWaiting('submitted')->isNotEmpty() || $batch->evisaWaiting('printed')->isNotEmpty());
        $evisaAlongside = $evisaOpen && ($steps['visa']['modal'] ?? null) !== 'batch-evisa';
        $cvAlongside = $editsVdr && $batch->cvWaiting()->isNotEmpty() && ($steps['visa']['page'] ?? null) !== 'calling-visa';
        $toArrive = in_array($batch->status, \App\Models\VdrBatch::ARRIVED_STAGES, true) ? $batch->toArrive()->count() : 0;
        $plksPrinted = $batch->workers->whereNotNull('plks_printed_at')->count();
        $standalone ??= false;
        $canMarkDone = $batch->canMarkDone(auth()->user());
        // Rejected in approval: whoever sent it chooses what to undo, and closes it off
        $canCloseOff = $batch->canCloseOff(auth()->user());
        // Pages opened from here (Add workers, a stage's form) go back to the batch page on its own when opened from it
        $fromHere = $standalone ? ['full-page' => 1] : [];
    @endphp

    @unless ($standalone)
        <x-breadcrumbs :items="[
            ['label' => 'VDR'],
            ['label' => 'All VDRs', 'href' => route('vdr.workorders.index')],
            ['label' => 'Workorder Details', 'href' => route('vdr.workorders.show', $workorder)],
            ['label' => 'Batch Details'],
        ]" />
    @endunless

    {{-- Header --}}
    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Batch Details</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">Batch {{ $batch->batch_no }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text variant="strong">{{ $workorder->workorder_no }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text variant="strong">{{ $contractor->name }}</flux:text>
                <flux:badge size="sm" :color="$workorder->isOutsource() ? 'sky' : null">{{ $workorder->workerTypeLabel() }} workers</flux:badge>
                <flux:badge size="sm" :color="$batch->stageColor()">{{ $batch->stageLabel() }}</flux:badge>
                @if ($toArrive)
                    <flux:badge size="sm" color="amber" icon="clock">{{ $toArrive }} still to arrive</flux:badge>
                @endif
                <x-done-badge :record="$batch" />
                @if ($batch->is_replacement)
                    <flux:badge size="sm" color="sky">Replacement</flux:badge>
                @endif
            </div>
        </div>

        @if ($editable || $myTick || $canSendBack || $canTakeBack || ($editsVdr && ($next || $batch->canClose())) || $canMarkDone || $canCloseOff || $letters->isNotEmpty() || $standalone)
            <div class="detail-actions">
                @if ($letters->isNotEmpty())
                    <flux:dropdown position="bottom" align="end">
                        <flux:button icon:trailing="chevron-down">Print</flux:button>
                        <flux:menu>
                            @foreach ($letters as $key => $letter)
                                {{-- One for each date its workers' visas were printed, or they were handed over or go on contract from, when there are several --}}
                                @if (($parts = $batch->letterParts($key)) && $parts->count() > 1)
                                    @foreach ($parts as $part => $paper)
                                        <flux:menu.item :icon="$letter['icon']" :href="route('vdr.batches.letter', [$batch, $key, 'part' => $part])" target="_blank">{{ $letter['label'] }}, {{ $paper['label'] }}</flux:menu.item>
                                    @endforeach
                                @else
                                    <flux:menu.item :icon="$letter['icon']" :href="route('vdr.batches.letter', [$batch, $key])" target="_blank">{{ $letter['label'] }}</flux:menu.item>
                                @endif
                                @if ($key === 'lampiran-a')
                                    <flux:menu.item icon="file-spreadsheet" :href="route('vdr.batches.lampiran-a-excel', $batch)">Lampiran A (Excel)</flux:menu.item>
                                @endif
                            @endforeach
                        </flux:menu>
                    </flux:dropdown>
                @endif

                @if ($editable)
                    @if ($quotaProblem)
                        <flux:tooltip :content="$quotaProblem">
                            <div>
                                <flux:button disabled>Add worker</flux:button>
                            </div>
                        </flux:tooltip>
                    @else
                        <flux:button :href="route('vdr.batches.upload-workers', ['batch' => $batch, ...$fromHere])" wire:navigate>Upload workers</flux:button>
                        <flux:button :href="route('vdr.batches.add-worker', ['batch' => $batch, ...$fromHere])" wire:navigate>Add worker</flux:button>
                    @endif
                @elseif ($canSendBack)
                    <flux:button wire:click="startSendBack">Send back to draft</flux:button>
                @elseif ($canTakeBack)
                    <flux:button wire:click="startTakeBack">Take back to draft</flux:button>
                @endif

                @if ($myTick)
                    @if ($tickProblem)
                        <flux:tooltip :content="$tickProblem">
                            <div>
                                <flux:button variant="primary" disabled>{{ $tick['action'] }}</flux:button>
                            </div>
                        </flux:tooltip>
                    @else
                        <flux:button variant="primary" wire:click="startTick">{{ $tick['action'] }}</flux:button>
                    @endif
                @elseif ($editsVdr && $next)
                    @if ($batch->status === 'submitted')
                        <flux:button wire:click="startReject">Rejected by FWCMS</flux:button>
                    @endif
                    @if ($evisaAlongside)
                        <flux:button wire:click="startEvisa">Record eVisa</flux:button>
                    @endif
                    @if ($noClabQuota)
                        <flux:tooltip :content="$noClabQuota">
                            <div>
                                <flux:button variant="primary" disabled>{{ $next['action'] }}</flux:button>
                            </div>
                        </flux:tooltip>
                    @else
                        <x-vdr-step-action :stage="array_key_first($steps)" :step="$next" :$batch :$fromHere variant="primary" />
                    @endif
                @elseif ($canCloseOff)
                    <flux:button variant="primary" wire:click="startCloseOff">Close off</flux:button>
                @elseif ($canMarkDone)
                    <flux:button variant="primary" wire:click="startMarkDone">Mark as done</flux:button>
                @endif

                @if ($editsVdr && ($batch->canClose() || $cvAlongside))
                    <flux:dropdown position="bottom" align="end">
                        <flux:button icon="ellipsis" aria-label="More actions" />
                        <flux:menu>
                            @if ($cvAlongside)
                                <flux:menu.item icon="stamp" :href="route('vdr.batches.record', ['batch' => $batch, 'stage' => 'calling-visa', ...$fromHere])" wire:navigate>Record Calling Visa</flux:menu.item>
                            @endif
                            @if ($batch->canClose())
                                <flux:menu.item icon="archive" variant="danger" wire:click="startClose">Close batch</flux:menu.item>
                            @endif
                        </flux:menu>
                    </flux:dropdown>
                @endif

                @if ($standalone)
                    <flux:button x-on:click="window.close()">Close</flux:button>
                @endif
            </div>
        @endif
    </div>

    {{-- The workorder's quota as it stood at this batch --}}
    <flux:card class="stat-strip">
        <x-stat label="Quota approved" icon="ticket" color="teal" :value="$snapshot['approved']">
            Workorder {{ $workorder->workorder_no }}
        </x-stat>

        <x-stat label="Used before this batch" icon="layers" color="violet" :value="$snapshot['before']">
            By earlier batches
        </x-stat>

        <x-stat label="In this batch" icon="user-plus" color="blue" :value="$snapshot['this']">
            {{ $batch->places_released_at ? $batch->workers->count().' given back' : \App\Support\VdrBiodata::typeCountsLine($types).($ptm ? ' · '.$ptm.' did not turn up' : '') }}
        </x-stat>

        <x-stat label="Left after this batch" icon="calendar-clock" color="amber" :value="$snapshot['left']" :tone="$quota?->expiryTone()">
            Quota {{ $quota?->isExpired() ? 'expired' : 'valid until' }} {{ $quota?->expires_at->format('d M Y') }}
        </x-stat>
    </flux:card>

    <x-callout-stack>
        {{-- Where the batch stands: a draft, sent back or returned for correction, received, or in approval --}}
        @if ($draft && $batch->sent_back_at)
            <div class="approval-callout">
                <flux:callout color="orange" icon="undo-2" :heading="'Sent back to draft by '.$batch->sent_back_by.' on '.$batch->sent_back_at->format('d M Y')"
                    :text="'Reason: '.str($batch->sent_back_reason)->finish('.').' Put it right, then mark it as received again.'" />
            </div>
        @elseif ($draft && in_array($request?->status, ['returned', 'taken_back'], true))
            <x-approval-callout :request="$request" />
        @elseif ($batch->status === 'received')
            <div @class(['approval-callout', 'is-info' => ! $myTick])>
                <flux:callout :color="$myTick ? 'sky' : 'amber'" :icon="$myTick ? 'user-check' : 'clock'" :heading="($myTick ? 'Your step: ' : 'Pending: ').$tick['label']">
                    <flux:callout.text>
                        @if ($myTick)
                            Check the batch, then mark it as processed: it is then sent for approval.
                            <x-info about="your step">
                                <p>You become its person in charge.</p>
                                <p>If something is wrong, send it back to draft with the reason.</p>
                            </x-info>
                        @elseif ($this->tickers->isNotEmpty())
                            {{ $this->tickers->join(', ', ' or ') }} can mark it as processed.
                            <x-info about="this step">
                                <p>They have been notified. It is then sent for approval.</p>
                            </x-info>
                        @else
                            No one on the {{ $tick['label'] }} list can mark it as processed.
                            <x-info about="this step">
                                <p>A Super Admin can do it, or add someone to the list in Super Admin > Configuration > Status Lists.</p>
                            </x-info>
                        @endif
                    </flux:callout.text>
                </flux:callout>
            </div>
        @elseif ($request && in_array($batch->status, ['in_approval', 'approved'], true))
            {{-- Decided in Notifications, step by step --}}
            <x-approval-callout :request="$request" :next="$batch->status === 'approved'" />
        @elseif (in_array($batch->status, ['approval_rejected', 'rejected_in_approval'], true))
            <x-rejection-callout :record="$batch" what="batch">
                {{ $batch->places_released_at ? 'Its quota places were given back.' : 'The workers in it still use their quota places.' }}
            </x-rejection-callout>
        @elseif ($steps)
            @foreach ($steps as $key => $step)
                <div class="approval-callout" wire:key="next-{{ $key }}">
                    <flux:callout color="sky" :icon="$step['icon']" :heading="'Next: '.$step['action'].$whom($step['workers'])" inline>
                        <flux:callout.text>
                            {{ $step['text'] }}
                            @if ($key === 'plks' && $plksPrinted)
                                {{ $plksPrinted }} received so far, {{ $step['workers']->count() }} to go.
                            @elseif ($key === 'green-card' && ($gcToProcess = $batch->greenCardWaiting('processed')->count()))
                                {{ $gcToProcess }} still to be processed.
                            @endif
                            <x-info :about="$step['action']">
                                @foreach ($step['info'] as $point)
                                    <p>{{ $point }}</p>
                                @endforeach
                            </x-info>
                        </flux:callout.text>
                        @if ($editsVdr && ! $loop->first)
                            <x-slot name="actions">
                                <x-vdr-step-action :stage="$key" :$step :$batch :$fromHere size="sm" />
                            </x-slot>
                        @endif
                    </flux:callout>
                </div>
            @endforeach
        @elseif ($batch->status === 'rejected')
            <div class="approval-callout is-info">
                <flux:callout color="red" icon="circle-x" :heading="'Rejected by FWCMS on '.$batch->rejected_at?->format('d M Y')"
                    :text="'Reason: '.$batch->reject_reason.' The workers in it still use their quota places.'" />
            </div>
        @elseif ($batch->status === 'completed')
            @php
                $noPlks = $batch->workers->whereNotNull('no_plks_at')->count();
                $noGreenCard = $batch->workers->whereNotNull('no_green_card_at')->count();
                $inLabour = $batch->workers->whereNotNull('worker_id')->whereNull('no_plks_at')->count();
                // Of batches completed before SKIM kept the green card, none was recorded
                $greenCards = ! $noGreenCard && $batch->workers->contains(fn ($worker) => $worker->green_card_received_at !== null);
            @endphp
            <div class="approval-callout is-info">
                <flux:callout color="green" icon="circle-check" :heading="'Completed on '.$batch->completed_at?->format('d M Y')"
                    :text="$noPlks && ! $plksPrinted ? 'None of its workers got a work permit (PLKS).'
                        : $inLabour.' '.str('worker')->plural($inLabour).' now in Labour with their work '.str('permit')->plural($inLabour).' (PLKS)'.($greenCards ? ' and '.str('green card')->plural($inLabour) : '').'.'.($noPlks ? ' '.$noPlks.' left without one.' : '').($noGreenCard ? ' '.$noGreenCard.' got no green card.' : '')" />
            </div>
        @elseif ($editable)
            <div class="approval-callout is-info" x-data="{ open: true }" x-show="open">
                <flux:callout icon="pencil" color="sky" heading="Draft: workers can still be added, changed or taken out">
                    <flux:callout.text>
                        Each worker uses one place in the workorder's quota.
                        @if ($myTick)
                            Mark it as received once its workers are final.
                        @elseif ($this->tickers->isNotEmpty())
                            {{ $this->tickers->join(', ', ' or ') }} can mark it as received once its workers are final.
                        @endif
                        <x-info about="the quota places">
                            <p>Taking a worker out gives the place back.</p>
                            <p>Once the batch is received its workers can't change, unless it is sent back to draft.</p>
                        </x-info>
                    </flux:callout.text>
                    <x-slot name="controls">
                        <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
                    </x-slot>
                </flux:callout>
            </div>
        @elseif ($batch->status === 'closed')
            <div class="approval-callout is-info">
                <flux:callout icon="circle-x" :heading="'Closed on '.$batch->closed_at?->format('d M Y')" :text="'Reason: '.$batch->close_reason.' The workers in it still use their quota places.'" />
            </div>
        @endif

        {{-- Once it has ended: marked as done for audit, or to mark --}}
        <x-done-callout :record="$batch" what="batch" />

        {{-- Outsource: the workers must come back to CLAB when their contract ends, those whose ends first here --}}
        @if ($returnTone = $batch->returnTone())
            @php
                $dueBackAt = $batch->returnDueAt();
                $onContract = $batch->placedContracts;
                $later = $onContract->reject(fn ($contract) => $contract->ends_at->equalTo($dueBackAt))->count();
                $firstBack = $onContract->count() - $later;
            @endphp
            <div class="approval-callout" x-data="{ open: true }" x-show="open">
                <flux:callout :color="$returnTone === 'overdue' ? 'red' : 'amber'" icon="calendar"
                    :heading="($returnTone === 'overdue' ? 'Overdue: workers were due back to CLAB on ' : 'Workers due back to CLAB by ').$dueBackAt->format('d M Y')"
                    :text="$firstBack.' outsourced '.str('worker')->plural($firstBack).' still with '.$contractor->name.' on the contract. Arrange their return to CLAB.'.($later ? ' '.$later.' more '.($later === 1 ? 'is' : 'are').' due back later.' : '')">
                    <x-slot name="controls">
                        <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
                    </x-slot>
                </flux:callout>
            </div>
        @endif

        {{-- Workers who did not turn up: their places stay used, and a replacement batch can apply for others --}}
        @if ($ptm && in_array($batch->status, ['visa_approved', ...\App\Models\VdrBatch::ARRIVED_STAGES, 'completed'], true))
            <div class="approval-callout" x-data="{ open: true }" x-show="open">
                <flux:callout color="amber" icon="user-x" :heading="$ptm.' '.str('worker')->plural($ptm).' did not turn up (PTM)'"
                    :text="'Their places stay used. A replacement batch applies for other workers'.($quotaProblem ? ', once the workorder has places: '.lcfirst($quotaProblem) : ' in their place, using places of its own.')" inline>
                    <x-slot name="controls">
                        <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
                    </x-slot>
                    @unless ($quotaProblem)
                        <x-slot name="actions">
                            @can('edit-module', 'vdr')
                                <flux:button size="sm" :href="route('vdr.batches.create', ['workorder' => $workorder, 'replacing' => $batch->id])" wire:navigate>Register replacement batch</flux:button>
                            @endcan
                        </x-slot>
                    @endunless
                </flux:callout>
            </div>
        @endif
    </x-callout-stack>

    {{-- Tabs --}}
    <flux:tab.group class="detail-tabs">
        <flux:tabs wire:model.live="tab" scrollable>
            <flux:tab name="workers">Workers</flux:tab>
            <flux:tab name="approval">Approval</flux:tab>
            <flux:tab name="payments">
                Payment Requests
                @if ($openPayments = $payments->filter->isOpen()->count())
                    <flux:badge size="sm" color="amber" class="tab-count">{{ $openPayments }}</flux:badge>
                @endif
            </flux:tab>
            <flux:tab name="documents">Documents &amp; Payment</flux:tab>
            <flux:tab name="log">
                Tracking Log
                @if ($open = $batch->logs->filter->isOpen()->count())
                    <flux:badge size="sm" color="amber" class="tab-count">{{ $open }}</flux:badge>
                @endif
            </flux:tab>
            <flux:tab name="details">Details</flux:tab>
        </flux:tabs>

        {{-- The workers applied for, and what has happened to each --}}
        <flux:tab.panel name="workers" class="tab-panel">
            @include('livewire.vdr.batches.partials.workers-table')
        </flux:tab.panel>

        {{-- Received and Processed, ticked here; then its approval, round by round, decided in Notifications --}}
        <flux:tab.panel name="approval" class="tab-panel">
            <flux:card size="sm" class="table-card">
                <div class="card-header">
                    <div>
                        <flux:heading>Status</flux:heading>
                        <flux:text class="card-header-text">Ticked on this page by those on its list. Processed sends the batch for approval.</flux:text>
                    </div>
                </div>

                <flux:table bleed container:class="directors-table" class="table-compact">
                    <flux:table.columns>
                        <flux:table.column>Step</flux:table.column>
                        <flux:table.column>Status</flux:table.column>
                        <flux:table.column>Ticked by</flux:table.column>
                        <flux:table.column>Date</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach (\App\Models\VdrBatch::TICKS as $step)
                            @php
                                [$by, $on] = [$batch->{$step['tick'].'_by'}, $batch->{$step['tick'].'_at'}];
                                $waits = $tick !== null && $tick['tick'] === $step['tick'];
                                [$status, $color] = match (true) { $on !== null => ['Done', 'green'], $waits => ['Waiting', 'amber'], default => ['Not yet', 'zinc'] };
                            @endphp
                            <flux:table.row :key="'tick-'.$step['tick']">
                                <flux:table.cell variant="strong">{{ $loop->iteration }}. {{ $step['label'] }}</flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge size="sm" :$color inset="top bottom">{{ $status }}</flux:badge>
                                </flux:table.cell>
                                <flux:table.cell>
                                    @if ($on)
                                        {{ $by ?? '—' }}
                                    @elseif ($waits)
                                        <flux:text size="sm">{{ $this->tickers->isEmpty() ? 'No one on its list yet' : $this->tickers->join(', ', ' or ') }}</flux:text>
                                    @else
                                        —
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell class="tabular">{{ $on?->format('d M Y, g:i a') ?? '—' }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </flux:card>

            @if ($batch->approvalRequests->isEmpty() && $tick)
                <flux:card size="sm">
                    <flux:heading>Approval</flux:heading>
                    <flux:text class="card-header-text">Not sent for approval yet. Once processed, it goes through {{ $this->stepsAhead->join(', then ') }}.</flux:text>
                </flux:card>
            @else
                <x-approval-rounds :requests="$batch->approvalRequests" what="batch" />
            @endif
        </flux:tab.panel>

        {{-- What CLAB pays out for its workers, only listed: made, paid and cancelled in VDR > Payment Requests --}}
        <flux:tab.panel name="payments" class="tab-panel">
            @include('livewire.payment-requests.partials.renewal-list', ['renewal' => $batch, 'requestFor' => $editsVdr ? $batch->nextPayment() : null,
                'none' => 'FOMEMA is requested once workers arrive, the PLKS once they are submitted to JIM, and the green card once their PLKS is received.'])
        </flux:tab.panel>

        {{-- Its payment advice, then the files kept on the batch --}}
        <flux:tab.panel name="documents" class="tab-panel">
            @include('livewire.payment-advices.partials.card', ['record' => $batch])

            @include('livewire.vdr.partials.documents', ['documents' => $batch->documents, 'what' => 'batch', 'locked' => $batch->isDone()])
        </flux:tab.panel>

        {{-- What happened to the batch, and notes to follow up --}}
        <flux:tab.panel name="log" class="tab-panel">
            @include('livewire.vdr.partials.tracking-log', ['logs' => $batch->logs, 'what' => 'batch', 'locked' => $batch->isDone()])
        </flux:tab.panel>

        {{-- The batch, who sent it, and the contractor --}}
        <flux:tab.panel name="details" class="tab-panel">
            <div class="grid gap-4">
                <flux:card size="sm">
                    <flux:heading>Batch</flux:heading>
                    <div>
                        <div>
                            <flux:text>Batch no.</flux:text>
                            <flux:heading>{{ $batch->batch_no }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Workorder no.</flux:text>
                            <flux:heading>{{ $workorder->workorder_no }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Worker type</flux:text>
                            <flux:heading>{{ $workorder->workerTypeLabel() }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Country</flux:text>
                            <flux:heading>{{ $batch->country }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Submit date</flux:text>
                            <flux:heading>{{ $batch->submitted_at->format('d M Y') }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Receipt no.</flux:text>
                            <flux:heading>{{ $batch->receipt_no ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>CLAB branch</flux:text>
                            <flux:heading>{{ $batch->branchLabel() }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Attending officer</flux:text>
                            <flux:heading>{{ $batch->attending_officer ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Person in charge (CLAB)</flux:text>
                            <flux:heading>{{ $batch->person_in_charge ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Replacement batch</flux:text>
                            <flux:heading>{{ $batch->is_replacement ? 'Yes, '.$batch->replacement_at?->format('d M Y') : 'No' }}</flux:heading>
                        </div>
                        @if ($batch->is_replacement)
                            <div class="sm:col-span-2">
                                <flux:text>Replacement reason</flux:text>
                                <flux:heading>{{ $batch->replacement_reason }}</flux:heading>
                            </div>
                        @endif
                    </div>
                </flux:card>

                <flux:card size="sm">
                    <flux:heading>Progress</flux:heading>
                    @php
                        // "12 Dec 2026", or "12 Dec 2026 to 28 Dec 2026" when its workers' dates differ
                        $dates = fn (string $column) => ($on = $batch->workers->pluck($column)->filter())->isEmpty() ? '—'
                            : $on->min()->format('d M Y').($on->min()->equalTo($on->max()) ? '' : ' to '.$on->max()->format('d M Y')).' · '.$on->count().' of '.$batch->workers->count();
                    @endphp
                    <div>
                        @foreach (\App\Models\VdrBatch::TICKS as $step)
                            <div>
                                <flux:text>{{ $step['label'] }}</flux:text>
                                <flux:heading>{{ $batch->{$step['tick'].'_at'} ? $batch->{$step['tick'].'_at'}->format('d M Y').' · '.$batch->{$step['tick'].'_by'} : '—' }}</flux:heading>
                            </div>
                        @endforeach
                        <div>
                            <flux:text>Approved</flux:text>
                            <flux:heading>{{ $request?->status === 'approved' ? $request->decided_at->format('d M Y').' · '.$request->deciderLabel() : '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Submitted to FWCMS</flux:text>
                            <flux:heading>{{ $batch->fwcms_submitted_at?->format('d M Y') ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>CLAB quota</flux:text>
                            <flux:heading>{{ $batch->clabQuota?->approval_no ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Visa approved</flux:text>
                            <flux:heading>{{ $batch->visa_approved_at?->format('d M Y') ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Calling Visa printed</flux:text>
                            <flux:heading>{{ $dates('cv_printed_at') }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>eVisa</flux:text>
                            <flux:heading>{{ ($evisas = $batch->workers->whereNotNull('evisa_submitted_at'))->isNotEmpty() ? $evisas->count().' submitted · '.$evisas->whereNotNull('evisa_printed_at')->count().' printed' : '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Arrived</flux:text>
                            <flux:heading>{{ $dates('entry_date') }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Handed over</flux:text>
                            <flux:heading>{{ $dates('handed_over_at') }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Submitted to JIM</flux:text>
                            <flux:heading>{{ $dates('jim_submitted_at') }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>PLKS paid</flux:text>
                            <flux:heading>{{ $dates('plks_paid_at') }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Received from JIM</flux:text>
                            <flux:heading>{{ $dates('plks_printed_at') }}</flux:heading>
                        </div>
                        @if ($batch->workers->whereNotNull('no_plks_at')->isNotEmpty())
                            <div>
                                <flux:text>No PLKS will come</flux:text>
                                <flux:heading>{{ $dates('no_plks_at') }}</flux:heading>
                            </div>
                        @endif
                        <div>
                            <flux:text>Green card processed</flux:text>
                            <flux:heading>{{ $dates('green_card_processed_at') }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Green card received</flux:text>
                            <flux:heading>{{ $dates('green_card_received_at') }}</flux:heading>
                        </div>
                        @if ($batch->workers->whereNotNull('no_green_card_at')->isNotEmpty())
                            <div>
                                <flux:text>No green card will come</flux:text>
                                <flux:heading>{{ $dates('no_green_card_at') }}</flux:heading>
                            </div>
                        @endif
                        @if (($invoices = $batch->workers->pluck('proforma_invoice')->filter()->unique())->isNotEmpty())
                            <div>
                                <flux:text>Proforma {{ str('invoice')->plural($invoices->count()) }}</flux:text>
                                <flux:heading>{{ $invoices->join(', ') }}</flux:heading>
                            </div>
                        @endif
                        @if ($batch->rejected_at)
                            <div>
                                <flux:text>Rejected by FWCMS</flux:text>
                                <flux:heading>{{ $batch->rejected_at->format('d M Y') }}</flux:heading>
                            </div>
                        @endif
                        @if ($batch->closed_at)
                            <div>
                                <flux:text>Closed</flux:text>
                                <flux:heading>{{ $batch->closed_at->format('d M Y') }}</flux:heading>
                            </div>
                        @endif
                    </div>
                </flux:card>

                @if ($workorder->isOutsource())
                    {{-- CLAB's contract (usually a year) placing the outsourced workers with the contractor --}}
                    <flux:card size="sm">
                        <flux:heading>Outsource contract</flux:heading>
                        <div>
                            @forelse ($batch->letterParts('contract') as $paper)
                                {{-- Generated on different days, maybe: the last one's --}}
                                @php $one = $paper['workers']->sortBy('contract_generated_at')->last(); @endphp
                                <div>
                                    <flux:text>{{ $one->handed_over_at ? 'Contract period' : 'Planned period' }}{{ $whom($paper['workers']) }}</flux:text>
                                    <flux:heading>{{ $one->contract_starts_at->format('d M Y') }} to {{ $one->contractEndsAt()->format('d M Y') }}</flux:heading>
                                    <flux:text size="sm">Generated {{ $one->contract_generated_at->format('d M Y') }} · {{ $one->contract_generated_by }}</flux:text>
                                </div>
                            @empty
                                <div>
                                    <flux:text>Contract</flux:text>
                                    <flux:heading>Not generated yet</flux:heading>
                                </div>
                            @endforelse
                            <div>
                                <flux:text>Due back to CLAB</flux:text>
                                <flux:heading>
                                    @if ($dueBack = $batch->returnDueAt())
                                        @php $tone = $batch->returnTone(); @endphp
                                        <span @class(['tabular', 'expiry-'.($tone === 'overdue' ? 'expired' : $tone) => $tone])>{{ $tone === 'overdue' ? 'Overdue · ' : '' }}{{ $dueBack->format('d M Y') }}</span>
                                    @elseif ($batch->handed_over_at)
                                        No worker still on the contract
                                    @else
                                        From the handover date
                                    @endif
                                </flux:heading>
                            </div>
                        </div>
                    </flux:card>
                @endif

                <flux:card size="sm">
                    <flux:heading>Sender</flux:heading>
                    <div>
                        <div>
                            <flux:text>Name</flux:text>
                            <flux:heading>{{ $batch->sender_name }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>IC no.</flux:text>
                            <flux:heading>{{ $batch->sender_ic_no ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Phone</flux:text>
                            <flux:heading>{{ $batch->sender_phone }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Email</flux:text>
                            <flux:heading>{{ $batch->sender_email ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Contractor</flux:text>
                            <flux:heading>{{ $contractor->name }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>CLAB ID · CIDB grade</flux:text>
                            <flux:heading>{{ $contractor->clab_id }} · {{ $contractor->cidb_grade }}</flux:heading>
                        </div>
                    </div>
                </flux:card>
            </div>
        </flux:tab.panel>
    </flux:tab.group>

    {{-- Received or Processed, whichever is waiting: ticked by someone on its list --}}
    <flux:modal name="batch-tick" class="save-view-modal">
        @if ($myTick && ! $tickProblem)
            @php $receiving = $tick['tick'] === 'received'; @endphp
            <form wire:submit="{{ $receiving ? 'markReceived' : 'markProcessed' }}" class="modal-form">
                <div>
                    <flux:heading size="lg">Mark batch {{ $batch->batch_no }} as {{ $tick['tick'] }}?</flux:heading>
                    <flux:text class="card-header-text">
                        @if ($receiving)
                            Its {{ $batch->workers->count() }} {{ str('worker')->plural($batch->workers->count()) }} can't change after this, unless it is sent back to draft. It is marked as processed next.
                        @else
                            You become its person in charge, and it is sent for approval: {{ $this->stepsAhead->join(', then ') }}.
                        @endif
                    </flux:text>
                </div>

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">{{ $tick['action'] }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- Received, not processed: back to draft with what must be put right --}}
    <flux:modal name="batch-send-back" class="save-view-modal">
        @if ($canSendBack)
            <form wire:submit="sendBack" class="modal-form">
                <div>
                    <flux:heading size="lg">Send batch {{ $batch->batch_no }} back to draft?</flux:heading>
                    <flux:text class="card-header-text">Its workers can change again. Once it is put right, it is marked as received again.</flux:text>
                </div>

                <flux:textarea wire:model="sendBackReason" label="Reason" rows="2" placeholder="e.g. The sender's IC copy is missing." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Send back to draft</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- In approval: taken back by whoever ticked Processed, or a Super Admin --}}
    <flux:modal name="batch-take-back" class="save-view-modal">
        @if ($canTakeBack)
            <form wire:submit="takeBack" class="modal-form">
                <x-take-back-text :request="$request" :what="'batch '.$batch->batch_no">
                    It becomes a draft, so its workers can change. Tick Received and Processed again to send it for approval.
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

    {{-- Draft: take a worker out; the place goes back to the quota --}}
    <flux:modal name="batch-remove-worker" class="save-view-modal">
        @if ($editable && $removing)
            <form wire:submit="removeWorker" class="modal-form">
                <div>
                    <flux:heading size="lg">Take {{ $removing->name }} out of batch {{ $batch->batch_no }}?</flux:heading>
                    <flux:text class="card-header-text">The place goes back to the quota. Their details here are deleted.</flux:text>
                </div>

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Keep worker</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">Take out</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
    @include('livewire.vdr.batches.partials.progress-modals')
    @include('livewire.payment-advices.partials.withdraw-modal')
    <x-close-off-modal :record="$batch" what="batch" />
    <x-done-modals :record="$batch" what="batch" locks="no more changes, documents or tracking log notes" placeholder="e.g. Missing FCL copies uploaded." />
</div>
