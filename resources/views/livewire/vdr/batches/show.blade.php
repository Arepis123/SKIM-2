{{-- VDR > Workorder > Batch details: the quota at this batch, the workers, the approval chain, the tracking log, the batch's details.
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
        $sendProblem = $draft ? $batch->sendProblem() : null;
        $steps = \App\Models\VdrBatch::APPROVAL_STEPS;
        $waiting = $batch->isInApproval() ? $steps[$batch->approval_step] ?? null : null;
        $myStep = $batch->canActOnStep(auth()->user());
        $lastReturn = $draft ? $batch->lastReturn() : null;
        $next = $batch->nextAction();
        $letters = collect(\App\Models\VdrBatch::LETTERS)->filter(fn ($letter, $key) => $batch->hasLetter($key));
        $noClabQuota = $batch->status === 'approved' && $this->clabQuotas->isEmpty()
            ? "No CLAB quota has {$batch->workers->count()} places left for workers from {$batch->country}. Add one on the Quota page."
            : null;
        // A return in the latest round: the batch came back to Operation and has not been sent again yet
        $returned = $lastReturn && $lastReturn->round === $batch->approval_round ? $lastReturn : null;
        $standalone ??= false;
        $canMarkDone = $batch->canMarkDone(auth()->user());
        // Pages opened from here (Add workers, a stage's form) go back to the batch page on its own when opened from it
        $fromHere = $standalone ? ['full-page' => 1] : [];
    @endphp

    @unless ($standalone)
        <x-breadcrumbs :items="[
            ['label' => 'VDR'],
            ['label' => 'All VDRs', 'href' => route('vdr.workorders.index')],
            ['label' => 'Workorder details', 'href' => route('vdr.workorders.show', $workorder)],
            ['label' => 'Batch details'],
        ]" />
    @endunless

    {{-- Header --}}
    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Batch details</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">Batch {{ $batch->batch_no }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text variant="strong">{{ $workorder->workorder_no }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text variant="strong">{{ $contractor->name }}</flux:text>
                <flux:badge size="sm" :color="$workorder->isOutsource() ? 'sky' : null">{{ $workorder->workerTypeLabel() }} workers</flux:badge>
                <flux:badge size="sm" :color="$batch->stageColor()">{{ $batch->stageLabel() }}</flux:badge>
                <x-done-badge :record="$batch" />
                @if ($batch->is_replacement)
                    <flux:badge size="sm" color="sky">Replacement</flux:badge>
                @endif
            </div>
        </div>

        @if ($editable || $myStep || ($editsVdr && ($next || $batch->canClose())) || $canMarkDone || $letters->isNotEmpty() || $standalone)
            <div class="detail-actions">
                @if ($letters->isNotEmpty())
                    <flux:dropdown position="bottom" align="end">
                        <flux:button icon:trailing="chevron-down">Print</flux:button>
                        <flux:menu>
                            @foreach ($letters as $key => $letter)
                                <flux:menu.item :icon="$letter['icon']" :href="route('vdr.batches.letter', [$batch, $key])" target="_blank">{{ $letter['label'] }}</flux:menu.item>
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
                                <flux:button disabled>Add workers</flux:button>
                            </div>
                        </flux:tooltip>
                    @else
                        <flux:button :href="route('vdr.batches.add-workers', ['batch' => $batch, ...$fromHere])" wire:navigate>Add workers</flux:button>
                    @endif
                    @if ($sendProblem)
                        <flux:tooltip :content="$sendProblem">
                            <div>
                                <flux:button variant="primary" disabled>Send for approval</flux:button>
                            </div>
                        </flux:tooltip>
                    @else
                        <flux:button variant="primary" wire:click="startSend">Send for approval</flux:button>
                    @endif
                @elseif ($myStep)
                    <flux:button wire:click="startReturn">Return to Operation</flux:button>
                    <flux:button variant="primary" wire:click="startStep">{{ $waiting['action'] }}</flux:button>
                @elseif ($editsVdr && $next)
                    @if ($batch->status === 'submitted')
                        <flux:button wire:click="startReject">Rejected by FWCMS</flux:button>
                    @endif
                    @if ($noClabQuota)
                        <flux:tooltip :content="$noClabQuota">
                            <div>
                                <flux:button variant="primary" disabled>{{ $next['action'] }}</flux:button>
                            </div>
                        </flux:tooltip>
                    @elseif (isset($next['page']))
                        <flux:button variant="primary" :href="route('vdr.batches.record', ['batch' => $batch, 'stage' => $next['page'], ...$fromHere])" wire:navigate>{{ $next['action'] }}</flux:button>
                    @else
                        <flux:button variant="primary" wire:click="startProgress">{{ $next['action'] }}</flux:button>
                    @endif
                @elseif ($canMarkDone)
                    <flux:button variant="primary" wire:click="startMarkDone">Mark as done</flux:button>
                @endif

                @if ($editsVdr && $batch->canClose())
                    <flux:dropdown position="bottom" align="end">
                        <flux:button icon="ellipsis" aria-label="More actions" />
                        <flux:menu>
                            <flux:menu.item icon="archive" variant="danger" wire:click="startClose">Close batch</flux:menu.item>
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
            OWN {{ $types['own'] }} · CLAB {{ $types['clab'] }}{{ $ptm ? ' · '.$ptm.' did not turn up' : '' }}
        </x-stat>

        <x-stat label="Left after this batch" icon="calendar-clock" color="amber" :value="$snapshot['left']" :tone="$quota?->expiryTone()">
            Quota {{ $quota?->isExpired() ? 'expired' : 'valid until' }} {{ $quota?->expires_at->format('d M Y') }}
        </x-stat>
    </flux:card>

    <x-callout-stack>
        {{-- Where the batch stands in the approval chain, or as a draft --}}
        @if ($returned)
            <div class="approval-callout">
                <flux:callout color="red" icon="undo-2"
                    :heading="'Returned to Operation by '.$returned->by_name.' at “'.$returned->stepLabel().'” on '.$returned->acted_at->format('d M Y')">
                    <flux:callout.text>
                        Reason: {{ $returned->comment }}
                        <x-info about="the return">
                            <p>Put it right, then send the batch for approval again.</p>
                        </x-info>
                    </flux:callout.text>
                </flux:callout>
            </div>
        @elseif ($waiting && $waiting['position'])
            @php
                $stepNo = array_search($batch->approval_step, array_keys($steps), true) + 1;
                $holders = \App\Models\User::inPosition($waiting['position'], \App\Models\VdrBatch::MODULE)->orderBy('name')->pluck('name');
            @endphp
            <div @class(['approval-callout', 'is-info' => ! $myStep])>
                <flux:callout :color="$myStep ? 'sky' : 'amber'" :icon="$myStep ? 'user-check' : 'clock'"
                    :heading="($myStep ? 'Your step: ' : 'Waiting for '.$waiting['holder'].': ').$waiting['label'].' (step '.$stepNo.' of '.count($steps).')'">
                    <flux:callout.text>
                        @if ($myStep)
                            Check the batch, then {{ mb_strtolower($waiting['action']) }} it.
                            <x-info about="your step">
                                <p>If something is wrong, return it to Operation with the reason.</p>
                            </x-info>
                        @elseif ($holders->isNotEmpty())
                            {{ $holders->join(', ', ' or ') }} can do this step.
                            <x-info about="this step">
                                <p>They have been notified.</p>
                            </x-info>
                        @else
                            No one holds the {{ $waiting['holder'] }} approval step yet.
                            <x-info about="this step">
                                <p>A Super Admin can do it, or give the approval step to someone in Super Admin > Users.</p>
                            </x-info>
                        @endif
                    </flux:callout.text>
                </flux:callout>
            </div>
        @elseif ($batch->approvalRequest && in_array($batch->status, ['in_approval', 'approved'], true))
            {{-- The CEO's step: decided in Notifications --}}
            <x-approval-callout :request="$batch->approvalRequest" :next="$batch->status === 'approved'" />
        @elseif ($next)
            <div class="approval-callout">
                <flux:callout color="sky" :icon="$next['icon']" :heading="'Next: '.$next['action']">
                    <flux:callout.text>
                        {{ $next['text'] }}
                        @isset($next['info'])
                            <x-info :about="$next['action']">
                                @foreach ($next['info'] as $point)
                                    <p>{{ $point }}</p>
                                @endforeach
                            </x-info>
                        @endisset
                    </flux:callout.text>
                </flux:callout>
            </div>
        @elseif ($batch->status === 'rejected')
            <div class="approval-callout is-info">
                <flux:callout color="red" icon="circle-x" :heading="'Rejected by FWCMS on '.$batch->rejected_at?->format('d M Y')"
                    :text="'Reason: '.$batch->reject_reason.' The workers in it still use their quota places.'" />
            </div>
        @elseif ($batch->status === 'completed')
            @php $inLabour = $batch->workers->whereNotNull('worker_id')->count(); @endphp
            <div class="approval-callout is-info">
                <flux:callout color="green" icon="circle-check" :heading="'Completed on '.$batch->completed_at?->format('d M Y')"
                    :text="$inLabour.' '.str('worker')->plural($inLabour).' now in Labour with their work permits (PLKS).'" />
            </div>
        @elseif ($editable)
            <div class="approval-callout is-info" x-data="{ open: true }" x-show="open">
                <flux:callout icon="pencil" color="sky" heading="Draft: workers can still be added or taken out">
                    <flux:callout.text>
                        Each worker uses one place in the workorder's quota.
                        <x-info about="the quota places">
                            <p>Taking a worker out gives the place back.</p>
                            <p>Once the batch leaves draft, its places are used for good.</p>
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

        {{-- Outsource: the workers must come back to CLAB when the contract ends --}}
        @if ($returnTone = $batch->returnTone())
            @php $onContract = $batch->workersOnContract(); @endphp
            <div class="approval-callout" x-data="{ open: true }" x-show="open">
                <flux:callout :color="$returnTone === 'overdue' ? 'red' : 'amber'" icon="calendar"
                    :heading="($returnTone === 'overdue' ? 'Overdue: workers were due back to CLAB on ' : 'Workers due back to CLAB by ').$batch->contract_ends_at->format('d M Y')"
                    :text="$onContract->count().' outsourced '.str('worker')->plural($onContract->count()).' still with '.$contractor->name.' on the contract. Arrange their return to CLAB.'">
                    <x-slot name="controls">
                        <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
                    </x-slot>
                </flux:callout>
            </div>
        @endif

        {{-- Workers who did not turn up: their places stay used, and a replacement batch can apply for others --}}
        @if ($ptm && in_array($batch->status, ['arrived', 'handed_over', 'completed'], true))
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
            <flux:tab name="documents">Documents</flux:tab>
            <flux:tab name="log">
                Tracking log
                @if ($open = $batch->logs->filter->isOpen()->count())
                    <flux:badge size="sm" color="amber" class="tab-count">{{ $open }}</flux:badge>
                @endif
            </flux:tab>
            <flux:tab name="details">Details</flux:tab>
        </flux:tabs>

        {{-- The workers applied for, and what has happened to each --}}
        <flux:tab.panel name="workers" class="tab-panel">
            <flux:card size="sm" class="table-card">
                <div class="card-header">
                    <div>
                        <flux:heading>Workers</flux:heading>
                        <div class="card-header-text">
                            <flux:text inline>{{ $batch->workers->count() }} {{ str('worker')->plural($batch->workers->count()) }} from {{ $batch->country }}.</flux:text>
                            <x-info about="the workers">
                                <p>PTM (Pekerja Tidak Masuk): did not turn up on the arrival date. The place stays used.</p>
                                @if ($batch->handed_over_at)
                                    <p>Workers handed over link to their record in Labour.</p>
                                @endif
                            </x-info>
                        </div>
                    </div>
                </div>

                <flux:table bleed container:class="directors-table" class="table-compact">
                    <flux:table.columns>
                        <flux:table.column align="end">No.</flux:table.column>
                        <flux:table.column>Worker</flux:table.column>
                        <flux:table.column>Passport no.</flux:table.column>
                        <flux:table.column>Biodata</flux:table.column>
                        <flux:table.column>Recruiter</flux:table.column>
                        <flux:table.column>FWCMS ref.</flux:table.column>
                        <flux:table.column>Quota approval no.</flux:table.column>
                        <flux:table.column>CV receipt</flux:table.column>
                        <flux:table.column>Entry date</flux:table.column>
                        <flux:table.column>Arrival</flux:table.column>
                        @if ($editable)
                            <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
                        @endif
                    </flux:table.columns>

                    <flux:table.rows>
                        @forelse ($batch->workers as $worker)
                            <flux:table.row :key="'w-'.$worker->id" class="hover-row">
                                <flux:table.cell align="end" class="tabular">{{ $loop->iteration }}</flux:table.cell>
                                <flux:table.cell variant="strong">
                                    @if ($worker->labourWorker)
                                        <flux:link :href="route('labour.workers.show', $worker->labourWorker)" wire:navigate>{{ $worker->name }}</flux:link>
                                    @else
                                        {{ $worker->name }}
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge size="sm" :color="$worker->biodata_type === 'own' ? 'blue' : 'teal'" inset="top bottom">{{ $worker->biodataTypeLabel() }}</flux:badge>
                                </flux:table.cell>
                                <flux:table.cell>{{ $worker->recruiter->name }}</flux:table.cell>
                                <flux:table.cell>{{ $worker->fwcms_ref ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $worker->quota_approval_no ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $worker->cv_receipt_no ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $worker->entry_date?->format('d M Y') ?? '—' }}</flux:table.cell>
                                <flux:table.cell>
                                    @if ($worker->is_ptm)
                                        <flux:badge size="sm" color="red" inset="top bottom">PTM</flux:badge>
                                    @elseif ($worker->entry_date)
                                        <flux:badge size="sm" color="green" inset="top bottom">Arrived</flux:badge>
                                    @else
                                        —
                                    @endif
                                </flux:table.cell>
                                @if ($editable)
                                    <flux:table.cell align="end">
                                        <flux:button variant="ghost" size="sm" icon="user-minus" inset="top bottom" wire:click="confirmRemove({{ $worker->id }})" aria-label="Take {{ $worker->name }} out of the batch" />
                                    </flux:table.cell>
                                @endif
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell :colspan="$editable ? 11 : 10">
                                    <div class="table-empty">
                                        <flux:heading>No workers in this batch</flux:heading>
                                        <flux:text>{{ $editable ? 'Add workers from the biodata to apply for them.' : 'The workers in this batch will appear here.' }}</flux:text>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </flux:card>
        </flux:tab.panel>

        {{-- The approval chain: each step in order, in this round --}}
        <flux:tab.panel name="approval" class="tab-panel">
            @php
                $round = $batch->roundSteps();
                $earlierReturns = $batch->approvalSteps->where('outcome', 'returned')->where('round', '<', $batch->approval_round);
                $approved = in_array($batch->status, ['approved', 'submitted', 'visa_approved', 'arrived', 'handed_over', 'completed'], true);
            @endphp
            <flux:card size="sm" class="table-card">
                <div class="card-header">
                    <div>
                        <flux:heading>Approval</flux:heading>
                        <flux:text class="card-header-text">
                            @if ($batch->approval_round === 0)
                                Not sent for approval yet. The steps are done in this order; any step can return the batch to Operation.
                            @else
                                {{ $batch->approval_round > 1 ? 'Round '.$batch->approval_round.'. ' : '' }}The steps are done in this order; any step can return the batch to Operation.
                            @endif
                        </flux:text>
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
                        @foreach ($steps as $key => $step)
                            @php
                                $record = $round->get($key);
                                [$label, $color] = match (true) {
                                    $record?->isReturned() => ['Returned', 'red'],
                                    (bool) $record => ['Done', 'green'],
                                    $batch->approval_step === $key && $batch->isInApproval() => ['Waiting', 'amber'],
                                    default => ['Not yet', 'zinc'],
                                };
                            @endphp
                            <flux:table.row :key="'step-'.$key">
                                <flux:table.cell variant="strong">{{ $loop->iteration }}. {{ $step['label'] }}</flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge size="sm" :color="$color" inset="top bottom">{{ $label }}</flux:badge>
                                </flux:table.cell>
                                <flux:table.cell>{{ $record?->by_name ?? ($label === 'Waiting' ? ucfirst($step['holder']) : '—') }}</flux:table.cell>
                                <flux:table.cell class="tabular">{{ $record?->acted_at->format('d M Y, g:i a') ?? '—' }}</flux:table.cell>
                                <flux:table.cell class="cell-wrap">{{ $record?->comment ?? '—' }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </flux:card>

            @foreach ($earlierReturns as $return)
                <flux:callout icon="undo-2" wire:key="return-{{ $return->id }}"
                    :heading="'Round '.$return->round.': returned by '.$return->by_name.' at “'.$return->stepLabel().'” on '.$return->acted_at->format('d M Y')"
                    :text="'Reason: '.$return->comment" />
            @endforeach
        </flux:tab.panel>

        {{-- Files kept on the batch --}}
        <flux:tab.panel name="documents" class="tab-panel">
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
                    @php $ceo = $batch->approvalSteps->where('step', 'ceo_approved')->where('outcome', 'done')->last(); @endphp
                    <div>
                        <div>
                            <flux:text>Approved by the CEO</flux:text>
                            <flux:heading>{{ $ceo ? $ceo->acted_at->format('d M Y').' · '.$ceo->by_name : '—' }}</flux:heading>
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
                            <flux:text>Calling Visa approved</flux:text>
                            <flux:heading>{{ $batch->visa_approved_at?->format('d M Y') ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Arrived</flux:text>
                            <flux:heading>{{ $batch->arrived_at ? $batch->arrived_at->format('d M Y').' · '.$batch->workers->where('is_ptm', false)->count().' of '.$batch->workers->count() : '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Handed over</flux:text>
                            <flux:heading>{{ $batch->handed_over_at?->format('d M Y') ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>PLKS issued</flux:text>
                            <flux:heading>{{ $batch->completed_at?->format('d M Y') ?? '—' }}</flux:heading>
                        </div>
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
                            <div>
                                <flux:text>Generated</flux:text>
                                <flux:heading>{{ $batch->contract_generated_at ? $batch->contract_generated_at->format('d M Y').' · '.$batch->contract_generated_by : 'Not generated yet' }}</flux:heading>
                            </div>
                            <div>
                                <flux:text>{{ $batch->handed_over_at ? 'Contract period' : 'Planned period' }}</flux:text>
                                <flux:heading>{{ $batch->contract_starts_at ? $batch->contract_starts_at->format('d M Y').' to '.$batch->contract_ends_at->format('d M Y') : '—' }}</flux:heading>
                            </div>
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

    {{-- Draft: send for approval; the places are then used for good --}}
    <flux:modal name="batch-send" class="save-view-modal">
        @if ($editable && ! $sendProblem)
            <form wire:submit="sendForApproval" class="modal-form">
                <div>
                    <flux:heading size="lg">Send batch {{ $batch->batch_no }} for approval?</flux:heading>
                    <flux:text class="card-header-text">
                        It goes to Operation first, then each step in turn. Its {{ $batch->workers->count() }} {{ str('worker')->plural($batch->workers->count()) }} can no longer be taken out unless a step returns the batch.
                    </flux:text>
                </div>

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Send for approval</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- In approval: the waiting step, done by whoever holds it --}}
    <flux:modal name="batch-step" class="save-view-modal">
        @if ($myStep)
            <form wire:submit="completeStep" class="modal-form">
                <div>
                    <flux:heading size="lg">{{ $waiting['label'] }}</flux:heading>
                    <flux:text class="card-header-text">
                        {{ $batch->approval_step === 'finance_verified'
                            ? "Then it goes to the CEO for approval."
                            : 'Then it goes to '.$steps[array_keys($steps)[array_search($batch->approval_step, array_keys($steps), true) + 1]]['holder'].' for the next step.' }}
                    </flux:text>
                </div>

                <flux:textarea wire:model="stepComment" label="Comment" badge="Optional" rows="2" placeholder="e.g. Documents complete. Receipt checked." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">{{ $waiting['action'] }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- In approval: send it back to Operation with the reason --}}
    <flux:modal name="batch-return" class="save-view-modal">
        @if ($myStep)
            <form wire:submit="returnToOperation" class="modal-form">
                <div>
                    <flux:heading size="lg">Return batch {{ $batch->batch_no }} to Operation?</flux:heading>
                    <flux:text class="card-header-text">It becomes a draft again. Once Operation have put it right, it is sent for approval again, from the first step.</flux:text>
                </div>

                <flux:textarea wire:model="returnReason" label="Reason" rows="2" placeholder="e.g. The sender's IC copy is missing." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">Return to Operation</flux:button>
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
                    <flux:text class="card-header-text">The place goes back to the quota, and the biodata can be picked again.</flux:text>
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
    <x-done-modals :record="$batch" what="batch" locks="no more changes, documents or tracking log notes" placeholder="e.g. Missing FCL copies uploaded." />
</div>
