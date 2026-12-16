{{-- Renewal > PLKS renewal > Renewal details: the workers, documents and payment, the status (approval chain, then JIM,
     the CIDB temporary pass, and the upload to e-CLAB or the handover at the counter), the tracking log and the application's details. --}}
<div class="list-page">
    @php
        $contractor = $renewal->contractor;
        $draft = $renewal->isDraft();
        // View only in Renewal (Super Admin > Users): the draft can't be changed, nor the renewal moved on or closed
        $editsRenewals = auth()->user()->can('edit-module', 'renewal');
        $editable = $draft && $editsRenewals;
        $sendProblem = $draft ? $renewal->sendProblem() : null;
        $steps = \App\Models\PermitRenewal::APPROVAL_STEPS;
        $stepKeys = array_keys($steps);
        $waiting = $renewal->isInApproval() ? $steps[$renewal->approval_step] ?? null : null;
        $myStep = $renewal->canActOnStep(auth()->user());
        $lastReturn = $draft ? $renewal->lastReturn() : null;
        // A return in the latest round: the renewal came back to Operation and has not been sent again yet
        $returned = $lastReturn && $lastReturn->round === $renewal->approval_round ? $lastReturn : null;
        $next = $renewal->nextAction();
        $canMarkDone = $renewal->canMarkDone(auth()->user());
        $workers = $renewal->workers;
        $expired = $workers->filter->wasExpired()->count();
        $documentsIn = count(\App\Models\PermitRenewal::REQUIRED_DOCUMENTS) - count($renewal->missingDocuments());
        $hasResult = (bool) $renewal->jim_received_at;
        $typeWarning = $editable ? $renewal->typeWarning() : null;
        $fromEclab = $renewal->isFromEclab();
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'PLKS renewal', 'href' => route('renewals.index')],
        ['label' => 'Renewal details'],
    ]" />

    {{-- Header --}}
    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">PLKS renewal</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">{{ $renewal->workorder_no }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:link :href="route('contractors.show', $contractor)" variant="ghost" wire:navigate>{{ $contractor->name }}</flux:link>
                <flux:badge size="sm">Normal workers</flux:badge>
                <flux:badge size="sm" :color="$renewal->isSpecialPass() ? 'orange' : 'zinc'">{{ $renewal->workorderTypeLabel() }}</flux:badge>
                @if ($renewal->isFromEclab())
                    <flux:badge size="sm" color="indigo" icon="globe">{{ $renewal->eclab_no }}</flux:badge>
                @endif
                <flux:badge size="sm" :color="$renewal->stageColor()">{{ $renewal->stageLabel() }}</flux:badge>
                <x-done-badge :record="$renewal" />
            </div>
        </div>

        @if ($editable || $myStep || ($editsRenewals && ($next || $renewal->canClose())) || $canMarkDone)
            <div class="detail-actions">
                @if ($editable)
                    @if ($sendProblem)
                        <flux:tooltip :content="$sendProblem">
                            <div>
                                <flux:button variant="primary" icon="send" disabled>Send for approval</flux:button>
                            </div>
                        </flux:tooltip>
                    @else
                        <flux:button variant="primary" icon="send" wire:click="startSend">Send for approval</flux:button>
                    @endif
                @elseif ($myStep)
                    <flux:button icon="undo-2" wire:click="startReturn">Return to Operation</flux:button>
                    <flux:button variant="primary" icon="check" wire:click="startStep">{{ $waiting['action'] }}</flux:button>
                @elseif ($editsRenewals && $next && isset($next['page']))
                    <flux:button variant="primary" :icon="$next['icon']" :href="route($next['page'], $renewal)" wire:navigate>{{ $next['action'] }}</flux:button>
                @elseif ($editsRenewals && $next)
                    <flux:button variant="primary" :icon="$next['icon']" wire:click="startProgress">{{ $next['action'] }}</flux:button>
                @elseif ($canMarkDone)
                    <flux:button variant="primary" icon="check-check" wire:click="startMarkDone">Mark as done</flux:button>
                @endif

                @if ($editsRenewals && $renewal->canClose())
                    <flux:dropdown position="bottom" align="end">
                        <flux:button icon="ellipsis" aria-label="More actions" />
                        <flux:menu>
                            <flux:menu.item icon="archive" variant="danger" wire:click="startClose">Close renewal</flux:menu.item>
                        </flux:menu>
                    </flux:dropdown>
                @endif
            </div>
        @endif
    </div>

    <flux:card class="stat-strip">
        <x-stat label="Workers" icon="users" color="blue" :value="$workers->count()">
            {{ $expired ? $expired.' with the permit already expired when applied' : 'None expired when applied' }}
        </x-stat>

        <x-stat label="Date submitted" icon="calendar" color="violet" :value="$renewal->submitted_at->format('d M Y')">
            {{ $renewal->completed_at ? 'Completed '.$renewal->completed_at->format('d M Y') : (int) $renewal->submitted_at->diffInDays(today()).' '.str('day')->plural((int) $renewal->submitted_at->diffInDays(today())).' ago' }}
        </x-stat>

        <x-stat label="Required documents" icon="clipboard-check" color="teal" :value="$fromEclab ? 'Not needed' : $documentsIn.' of '.count(\App\Models\PermitRenewal::REQUIRED_DOCUMENTS)">
            {{ $renewal->receipt_no ? ($fromEclab ? 'e-CLAB payment ref. ' : 'Receipt ').$renewal->receipt_no : 'No '.lcfirst($renewal->receiptLabel()).' yet' }}
        </x-stat>

        <x-stat label="Renewed" icon="id-card" color="amber" :value="$hasResult ? $renewal->renewed_count.' of '.$workers->count() : '—'">
            {{ $hasResult ? 'Received from JIM '.$renewal->jim_received_at->format('d M Y') : 'After JIM\'s result' }}
        </x-stat>
    </flux:card>

    {{-- Where the renewal stands --}}
    @if ($returned)
        <div class="approval-callout">
            <flux:callout color="red" icon="undo-2"
                :heading="'Returned to Operation by '.$returned->by_name.' at “'.$returned->stepLabel().'” on '.$returned->acted_at->format('d M Y')"
                :text="'Reason: '.$returned->comment.' Put it right, then send the renewal for approval again.'" />
        </div>
    @elseif ($waiting && $waiting['position'])
        @php
            $stepNo = array_search($renewal->approval_step, $stepKeys, true) + 1;
            $holders = \App\Models\User::inPosition($waiting['position'], \App\Models\PermitRenewal::MODULE)->orderBy('name')->pluck('name');
        @endphp
        <div class="approval-callout">
            <flux:callout :color="$myStep ? 'sky' : 'amber'" :icon="$myStep ? 'user-check' : 'clock'"
                :heading="($myStep ? 'Your step: ' : 'Waiting for '.$waiting['holder'].': ').$waiting['label'].' (step '.$stepNo.' of '.count($steps).')'"
                :text="$myStep
                    ? 'Check the application, then '.mb_strtolower($waiting['action']).' it, or return it to Operation with the reason.'
                    : ($holders->isNotEmpty() ? $holders->join(', ', ' or ').' can do this step.' : 'No one holds the '.$waiting['holder'].' position yet.').' They have been notified.'" />
        </div>
    @elseif ($renewal->approvalRequest && in_array($renewal->status, ['in_approval', 'approved'], true))
        {{-- The CEO's step: decided in Notifications --}}
        <x-approval-callout :request="$renewal->approvalRequest" :next="$renewal->status === 'approved'" />
    @elseif ($next)
        <div class="approval-callout">
            <flux:callout color="sky" :icon="$next['icon']" :heading="'Next: '.$next['action']" :text="$next['text']" />
        </div>
    @elseif ($renewal->status === 'completed')
        <div class="approval-callout">
            <flux:callout color="green" icon="circle-check" :heading="'Completed on '.$renewal->completed_at->format('d M Y')"
                :text="$renewal->renewed_count.' of '.$workers->count().' '.str('permit')->plural($workers->count()).' renewed. '.match (true) {
                    $fromEclab => 'ePass and temporary pass uploaded to e-CLAB.',
                    $renewal->handover_type === 'courier' => 'Passports sent back by reverse courier.',
                    default => 'Passports handed back at the counter.',
                }" />
        </div>
    @elseif ($renewal->status === 'closed')
        <div class="approval-callout">
            <flux:callout icon="circle-x" :heading="'Closed on '.$renewal->closed_at?->format('d M Y')" :text="'Reason: '.$renewal->close_reason" />
        </div>
    @elseif ($editable)
        <div class="approval-callout" x-data="{ open: true }" x-show="open">
            <flux:callout icon="pencil" color="sky" heading="Draft: check it, then send it for approval"
                :text="$sendProblem ?? 'Workers can still be taken out, and their new passport or permit date changed.'">
                <x-slot name="controls">
                    <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
                </x-slot>
            </flux:callout>
        </div>
    @endif

    {{-- The draft's workorder type doesn't fit its workers' last permit dates: a warning, staff decide --}}
    {{-- Once it has ended: marked as done for audit, or to mark --}}
    <x-done-callout :record="$renewal" what="renewal" />

    @if ($typeWarning)
        <div class="approval-callout">
            <flux:callout color="amber" icon="triangle-exclamation-point" :heading="'Check the workorder type: '.$renewal->workorderTypeLabel()" :text="$typeWarning">
                <x-slot name="actions">
                    <flux:button size="sm" wire:click="$set('tab', 'details')">Change it</flux:button>
                </x-slot>
            </flux:callout>
        </div>
    @endif

    {{-- Tabs --}}
    <flux:tab.group class="detail-tabs">
        <flux:tabs wire:model.live="tab" scrollable>
            <flux:tab name="workers">Workers</flux:tab>
            <flux:tab name="documents">
                Documents &amp; payment
                @if ($renewal->missingDocuments() !== [] || ! $renewal->receipt_no)
                    <flux:badge size="sm" color="amber" class="tab-count">!</flux:badge>
                @endif
            </flux:tab>
            <flux:tab name="approval">Approval</flux:tab>
            <flux:tab name="log">
                Tracking log
                @if ($open = $renewal->logs->filter->isOpen()->count())
                    <flux:badge size="sm" color="amber" class="tab-count">{{ $open }}</flux:badge>
                @endif
            </flux:tab>
            <flux:tab name="details">Details</flux:tab>
        </flux:tabs>

        {{-- The workers (the legacy "List of FCL") --}}
        <flux:tab.panel name="workers" class="tab-panel">
            <flux:card size="sm" class="table-card">
                <div class="card-header">
                    <div>
                        <flux:heading>Workers</flux:heading>
                        <flux:text class="card-header-text">
                            {{ $workers->count() }} {{ str('worker')->plural($workers->count()) }}. Each new permit runs a year from the last one unless changed.@if ($hasResult) A renewed permit is saved on the worker's record.@endif
                        </flux:text>
                    </div>
                </div>

                <flux:table bleed container:class="directors-table" class="table-compact">
                    <flux:table.columns>
                        <flux:table.column align="end">No.</flux:table.column>
                        <flux:table.column>Worker</flux:table.column>
                        <flux:table.column>Passport no.</flux:table.column>
                        <flux:table.column>New passport no.</flux:table.column>
                        <flux:table.column>Date of birth</flux:table.column>
                        <flux:table.column>Nationality</flux:table.column>
                        <flux:table.column>Next of kin</flux:table.column>
                        <flux:table.column>Last permit date</flux:table.column>
                        <flux:table.column>New permit date</flux:table.column>
                        <flux:table.column align="end">Year of renewal</flux:table.column>
                        @if ($hasResult)
                            <flux:table.column>JIM result</flux:table.column>
                        @endif
                        @if ($editable)
                            <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
                        @endif
                    </flux:table.columns>

                    <flux:table.rows>
                        @forelse ($workers as $worker)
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
                                @if ($hasResult)
                                    <flux:table.cell class="cell-wrap">
                                        <flux:badge size="sm" :color="$worker->outcomeColor()" inset="top bottom">{{ $worker->outcomeLabel() ?? '—' }}</flux:badge>
                                        @if ($worker->outcome_note)
                                            <flux:text size="sm">{{ $worker->outcome_note }}</flux:text>
                                        @endif
                                    </flux:table.cell>
                                @endif
                                @if ($editable)
                                    <flux:table.cell align="end">
                                        <div class="flex justify-end gap-1">
                                            <flux:button variant="ghost" size="sm" icon="pencil" inset="top bottom" wire:click="editWorker({{ $worker->id }})" aria-label="Change {{ $worker->name }}" />
                                            <flux:button variant="ghost" size="sm" icon="user-minus" inset="top bottom" wire:click="confirmRemove({{ $worker->id }})" aria-label="Take {{ $worker->name }} out" />
                                        </div>
                                    </flux:table.cell>
                                @endif
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell :colspan="10 + ($hasResult ? 1 : 0) + ($editable ? 1 : 0)">
                                    <div class="table-empty">
                                        <flux:heading>No workers in this renewal</flux:heading>
                                        <flux:text>{{ $editable ? 'Close this draft and start a new renewal with the workers due.' : 'The workers in this renewal will appear here.' }}</flux:text>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </flux:card>
        </flux:tab.panel>

        {{-- Required documents (picking the date received ticks one off; none from e-CLAB) and the payment, as on the legacy renewal workorder --}}
        <flux:tab.panel name="documents" class="tab-panel">
            <div class="grid gap-4 lg:grid-cols-2 items-start">
                @if ($fromEclab)
                    <flux:card size="sm">
                        <flux:heading>Required documents</flux:heading>
                        <flux:text class="card-header-text">Not needed: the application came from e-CLAB ({{ $renewal->eclab_no }}), so the contractor brings nothing to the counter.</flux:text>
                    </flux:card>
                @else
                    <flux:card size="sm">
                        <div class="card-header">
                            <div>
                                <flux:heading>Required documents</flux:heading>
                                <flux:text class="card-header-text">
                                    {{ $editable ? 'Pick the date each was received to tick it off; clear the date to undo. All are needed before sending for approval.' : 'As received with the application.' }}
                                </flux:text>
                            </div>
                            <flux:badge size="sm" :color="$documentsIn === count(\App\Models\PermitRenewal::REQUIRED_DOCUMENTS) ? 'green' : 'zinc'">{{ $documentsIn }} of {{ count(\App\Models\PermitRenewal::REQUIRED_DOCUMENTS) }} received</flux:badge>
                        </div>

                        <div class="required-docs">
                            @foreach (\App\Models\PermitRenewal::REQUIRED_DOCUMENTS as $key => $label)
                                @php $got = $renewal->documentReceived($key); @endphp
                                <div class="required-doc" wire:key="required-{{ $key }}">
                                    <div class="required-doc-text">
                                        <flux:text variant="strong">{{ $loop->iteration }}. {{ $label }}</flux:text>
                                        @if ($got)
                                            <div class="required-doc-by">
                                                <flux:badge size="sm" color="green" icon="check">Received · ticked off by {{ $got['by'] }}</flux:badge>
                                            </div>
                                        @endif
                                    </div>
                                    <div class="required-doc-date">
                                        @if ($editable)
                                            <flux:date-picker wire:model.live="received.{{ $key }}" size="sm" placeholder="Not received" :max="today()->toDateString()" clearable aria-label="Date received: {{ $label }}" />
                                            <flux:error name="received.{{ $key }}" />
                                        @else
                                            <flux:text>{{ $got ? \Illuminate\Support\Carbon::parse($got['on'])->format('d M Y') : 'Not received' }}</flux:text>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </flux:card>
                @endif

                <flux:card size="sm">
                    <flux:heading>Payment</flux:heading>
                    <flux:text class="card-header-text">
                        {{ $fromEclab ? 'Paid in e-CLAB, which sends only the payment\'s ref. no.' : 'The official receipt no. is needed before sending for approval.' }}
                    </flux:text>
                    <div class="card-form flex flex-col gap-4">
                        @if ($fromEclab)
                            @if ($editable)
                                <flux:input wire:model.blur="receiptNo" label="e-CLAB payment ref. no." placeholder="e.g. OR-L-123456-1234" />
                            @else
                                <div>
                                    <flux:text>e-CLAB payment ref. no.</flux:text>
                                    <flux:heading>{{ $renewal->receipt_no ?? '—' }}</flux:heading>
                                </div>
                            @endif
                        @elseif ($editable)
                            <flux:input wire:model.blur="receiptNo" label="Official receipt no." placeholder="e.g. OR100001-KL" />

                            <flux:checkbox.group wire:model.live="fees" label="The receipt covers">
                                @foreach (\App\Models\PermitRenewal::FEES as $key => $fee)
                                    <flux:checkbox :value="$key" :label="$fee['label']" :description="$fee['description']" wire:key="fee-{{ $key }}" />
                                @endforeach
                            </flux:checkbox.group>
                        @else
                            <div>
                                <flux:text>Official receipt no.</flux:text>
                                <flux:heading>{{ $renewal->receipt_no ?? '—' }}</flux:heading>
                            </div>
                            <div class="flex flex-col gap-2">
                                <flux:text>The receipt covers</flux:text>
                                @forelse (array_intersect_key(\App\Models\PermitRenewal::FEES, array_flip($renewal->fees ?? [])) as $fee)
                                    <div>
                                        <flux:text variant="strong">{{ $fee['label'] }}</flux:text>
                                        <flux:text size="sm">{{ $fee['description'] }}</flux:text>
                                    </div>
                                @empty
                                    <flux:heading>—</flux:heading>
                                @endforelse
                            </div>
                        @endif
                    </div>
                </flux:card>
            </div>
        </flux:tab.panel>

        {{-- Approval: the approval chain in this round, then what happened after the CEO's approval --}}
        <flux:tab.panel name="approval" class="tab-panel">
            @php
                $round = $renewal->roundSteps();
                $earlierReturns = $renewal->approvalSteps->where('outcome', 'returned')->where('round', '<', $renewal->approval_round);
                $after = [
                    ['label' => 'Submitted to JIM', 'by' => $renewal->jim_submitted_by, 'on' => $renewal->jim_submitted_at, 'note' => $renewal->jim_submission_note, 'stage' => 'approved'],
                    ['label' => 'Received from JIM', 'by' => $renewal->jim_received_by, 'on' => $renewal->jim_received_at, 'note' => $renewal->jim_ref_no ? 'Ref. no. '.$renewal->jim_ref_no : null, 'stage' => 'submitted'],
                    ['label' => 'CIDB temporary pass (TP CIDB) received', 'by' => $renewal->tp_received_by, 'on' => $renewal->tp_received_at, 'note' => null, 'stage' => 'jim_received'],
                    ...($fromEclab ? [
                        ['label' => 'ePass and TP uploaded to e-CLAB', 'by' => $renewal->completed_by, 'on' => $renewal->completed_at, 'note' => $renewal->eclab_no, 'stage' => 'tp_received'],
                    ] : [
                        ['label' => 'Contractor told', 'by' => $renewal->contractor_told_by, 'on' => $renewal->contractor_told_at, 'note' => $renewal->toldViaLabel(), 'stage' => 'tp_received'],
                        ['label' => 'Handed over', 'by' => $renewal->completed_by, 'on' => $renewal->completed_at,
                            'note' => $renewal->handover_type ? $renewal->handoverTypeLabel().($renewal->courier_tracking_no ? ' · '.$renewal->courier_tracking_no : '') : null, 'stage' => 'contractor_told'],
                    ]),
                ];
            @endphp
            <flux:card size="sm" class="table-card">
                <div class="card-header">
                    <div>
                        <flux:heading>Approval</flux:heading>
                        <flux:text class="card-header-text">
                            {{ $renewal->approval_round > 1 ? 'Round '.$renewal->approval_round.'. ' : '' }}{{ $renewal->approval_round === 0 ? 'Not sent for approval yet. ' : '' }}The steps are done in this order; any approval step can return the renewal to Operation.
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
                                    $renewal->approval_step === $key && $renewal->isInApproval() => ['Waiting', 'amber'],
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

                        @foreach ($after as $row)
                            @php
                                [$label, $color] = match (true) {
                                    (bool) $row['on'] => ['Done', 'green'],
                                    $renewal->status === $row['stage'] => ['Next', 'sky'],
                                    default => ['Not yet', 'zinc'],
                                };
                            @endphp
                            <flux:table.row :key="'after-'.$loop->index">
                                <flux:table.cell variant="strong">{{ count($steps) + $loop->iteration }}. {{ $row['label'] }}</flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge size="sm" :color="$color" inset="top bottom">{{ $label }}</flux:badge>
                                </flux:table.cell>
                                <flux:table.cell>{{ $row['by'] ?? '—' }}</flux:table.cell>
                                <flux:table.cell class="tabular">{{ $row['on']?->format('d M Y') ?? '—' }}</flux:table.cell>
                                <flux:table.cell class="cell-wrap">{{ $row['note'] ?? '—' }}</flux:table.cell>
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

        {{-- What happened to the renewal, and notes to follow up --}}
        <flux:tab.panel name="log" class="tab-panel">
            @include('livewire.vdr.partials.tracking-log', ['logs' => $renewal->logs, 'what' => 'renewal', 'locked' => $renewal->isDone()])
        </flux:tab.panel>

        {{-- The application, who sent it, and the contractor --}}
        <flux:tab.panel name="details" class="tab-panel">
            <div class="grid gap-4 lg:grid-cols-2 items-start">
                <flux:card size="sm">
                    <flux:heading>Application</flux:heading>
                    <div>
                        <div>
                            <flux:text>Workorder no.</flux:text>
                            <flux:heading>{{ $renewal->workorder_no }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Workorder type</flux:text>
                            @if ($editable)
                                <flux:select wire:model.live="workorderType" variant="listbox" size="sm" aria-label="Workorder type">
                                    @foreach (\App\Models\PermitRenewal::WORKORDER_TYPES as $key => $label)
                                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                                <flux:error name="workorderType" />
                            @else
                                <flux:heading>{{ $renewal->workorderTypeLabel() }}</flux:heading>
                            @endif
                        </div>
                        <div>
                            <flux:text>Received from</flux:text>
                            <flux:heading>{{ $renewal->isFromEclab() ? 'e-CLAB, through its API' : 'Counter' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>eCLAB no.</flux:text>
                            <flux:heading>{{ $renewal->eclab_no ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Date submitted</flux:text>
                            <flux:heading>{{ $renewal->submitted_at->format('d M Y') }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>CLAB branch</flux:text>
                            <flux:heading>{{ $renewal->branchLabel() }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Person in charge (CLAB)</flux:text>
                            <flux:heading>{{ $renewal->person_in_charge }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Attending officer</flux:text>
                            <flux:heading>{{ $renewal->attending_officer ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Keyed in by</flux:text>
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

                <flux:card size="sm">
                    <flux:heading>Sender</flux:heading>
                    <div>
                        <div>
                            <flux:text>Name</flux:text>
                            <flux:heading>{{ $renewal->sender_name }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>IC no.</flux:text>
                            <flux:heading>{{ $renewal->sender_ic_no ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Phone</flux:text>
                            <flux:heading>{{ $renewal->sender_phone }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Email</flux:text>
                            <flux:heading>{{ $renewal->sender_email ?? '—' }}</flux:heading>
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

    {{-- Draft: send for approval --}}
    <flux:modal name="renewal-send" class="save-view-modal">
        @if ($editable && ! $sendProblem)
            <form wire:submit="sendForApproval" class="modal-form">
                <div>
                    <flux:heading size="lg">Send renewal {{ $renewal->workorder_no }} for approval?</flux:heading>
                    <flux:text class="card-header-text">
                        It goes to Operation first, then Finance, HOU Operation and the CEO in turn. Its {{ $workers->count() }} {{ str('worker')->plural($workers->count()) }} can no longer be changed unless a step returns it.
                    </flux:text>
                </div>

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" icon="send">Send for approval</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- In approval: the waiting step, done by whoever holds it --}}
    <flux:modal name="renewal-step" class="save-view-modal">
        @if ($myStep)
            @php $stepAfter = $stepKeys[array_search($renewal->approval_step, $stepKeys, true) + 1] ?? null; @endphp
            <form wire:submit="completeStep" class="modal-form">
                <div>
                    <flux:heading size="lg">{{ $waiting['label'] }}</flux:heading>
                    <flux:text class="card-header-text">
                        {{ $stepAfter === 'ceo_approved' ? "Then it goes to the CEO for approval." : 'Then it goes to '.$steps[$stepAfter]['holder'].' for the next step.' }}
                    </flux:text>
                </div>

                <flux:textarea wire:model="stepComment" label="Comment" badge="Optional" rows="2" placeholder="e.g. Documents complete. Receipt checked." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" icon="check">{{ $waiting['action'] }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- In approval: send it back to Operation with the reason --}}
    <flux:modal name="renewal-return" class="save-view-modal">
        @if ($myStep)
            <form wire:submit="returnToOperation" class="modal-form">
                <div>
                    <flux:heading size="lg">Return renewal {{ $renewal->workorder_no }} to Operation?</flux:heading>
                    <flux:text class="card-header-text">It becomes a draft again. Once Operation have put it right, it is sent for approval again, from the first step.</flux:text>
                </div>

                <flux:textarea wire:model="returnReason" label="Reason" rows="2" placeholder="e.g. The FOMEMA slip for one worker is missing." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger" icon="undo-2">Return to Operation</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- Draft: a worker's new passport and the permit date applied for --}}
    <flux:modal name="renewal-edit-worker" class="save-view-modal">
        @if ($editable && $editing)
            <form wire:submit="saveWorker" class="modal-form">
                <div>
                    <flux:heading size="lg">{{ $editing->name }}</flux:heading>
                    <flux:text class="card-header-text">Passport {{ $editing->passport_no }}. A new passport is saved on the worker's record once JIM renew the permit.</flux:text>
                </div>

                <flux:input wire:model="newPassportNo" label="New passport no." badge="If they brought one" />
                <flux:date-picker wire:model="newPassportExpiry" label="New passport expiry" :min="today()->addDay()->toDateString()" clearable />
                <flux:date-picker wire:model="lastPermitDate" label="Last permit date" description="As in the passport." />
                <flux:date-picker wire:model="newPermitDate" label="New permit date" description="Usually a year from the last permit date." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Save</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- Draft: take a worker out --}}
    <flux:modal name="renewal-remove-worker" class="save-view-modal">
        @if ($editable && $editing)
            <form wire:submit="removeWorker" class="modal-form">
                <div>
                    <flux:heading size="lg">Take {{ $editing->name }} out of renewal {{ $renewal->workorder_no }}?</flux:heading>
                    <flux:text class="card-header-text">Give the passport back to the sender. The worker can be in another renewal.</flux:text>
                </div>

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="ghost">Keep worker</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">Take out</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    @include('livewire.renewals.partials.progress-modals')
    <x-done-modals :record="$renewal" what="renewal" locks="no more changes or tracking log notes" placeholder="e.g. Missing note added to the tracking log." />
</div>
