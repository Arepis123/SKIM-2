{{-- Flyout: one approval request ($request), as it stands now --}}
@php
    $subject = $request->subject;
    $canDecide = $request->canBeDecidedBy(auth()->user());
    $problem = $request->status === 'pending' ? $request->problem() : null;
@endphp

<div>
    <flux:heading size="lg">{{ $request->title() }}</flux:heading>    
    <flux:text>Requested by {{ $request->requester->name }}, {{ $request->requested_at->format('d M Y, g:i a') }}</flux:text>
</div>

@switch ($request->subject_type)
    @case('leave')
        @php $worker = $subject->worker; @endphp
        <div>
            <div>
                <flux:text>Worker</flux:text>
                <flux:heading>{{ $worker->name }}</flux:heading>
            </div>
            <div>
                <flux:text>Nationality</flux:text>
                <flux:heading>{{ $worker->nationality }}</flux:heading>
            </div>
            <div>
                <flux:text>Passport no.</flux:text>
                <flux:heading>{{ $worker->passport_no }}</flux:heading>
            </div>
            <div>
                <flux:text>Permit no.</flux:text>
                <flux:heading>{{ $worker->permit_no ?? '—' }}</flux:heading>
            </div>
            <div>
                <flux:text>Permit expiry</flux:text>
                <x-expiry-date :date="$worker->permit_expires_at" field />
            </div>
            <div>
                <flux:text>Passport expiry</flux:text>
                <x-expiry-date :date="$worker->passport_expires_at" field />
            </div>
            <div>
                <flux:text>Contractor</flux:text>
                <flux:heading>{{ $subject->contractor->name }}</flux:heading>
            </div>
            <div>
                <flux:text>Reason</flux:text>
                <flux:heading>{{ $subject->reason }}</flux:heading>
            </div>
            <div>
                <flux:text>Destination</flux:text>
                <flux:heading>{{ $subject->destination }}</flux:heading>
            </div>
            <div>
                <flux:text>Leave</flux:text>
                <flux:heading>{{ $subject->leave_from->format('d M Y') }} – {{ $subject->return_by->format('d M Y') }} ({{ $subject->days() }} days)</flux:heading>
            </div>
            <div>
                <flux:text>Transportation</flux:text>
                <flux:heading>{{ $subject->transportLabel() ?? '—' }}</flux:heading>
            </div>
            <div>
                <flux:text>Exit terminal</flux:text>
                <flux:heading>{{ $subject->exit_point ?? '—' }}</flux:heading>
            </div>
            <div>
                <flux:text>Attachment</flux:text>
                @if ($subject->attachment_path)
                    <flux:link href="#" wire:click.prevent="downloadAttachment({{ $request->id }})">{{ $subject->attachment_name }}</flux:link>
                @else
                    <flux:heading>—</flux:heading>
                @endif
            </div>
            <div>
                <flux:text>Application status</flux:text>
                <flux:badge size="sm" :color="$subject->statusColor()">{{ $subject->statusLabel() }}</flux:badge>
            </div>
        </div>
        @break

    @case('special_pass')
        <div>
            <div>
                <flux:text>Contractor</flux:text>
                <flux:heading>{{ $subject->contractor->name }}</flux:heading>
            </div>
            <div>
                <flux:text>CLAB ID</flux:text>
                <flux:heading>{{ $subject->contractor->clab_id ?? '—' }}</flux:heading>
            </div>
            <div>
                <flux:text>Reason</flux:text>
                <flux:heading>{{ $subject->reason }}</flux:heading>
            </div>
            <div>
                <flux:text>Application date</flux:text>
                <flux:heading>{{ $subject->applied_at->format('d M Y') }}</flux:heading>
            </div>
            <div>
                <flux:text>Validity</flux:text>
                <flux:heading>{{ \App\Models\SpecialPassApplication::VALID_DAYS }} days from the approval</flux:heading>
            </div>
            <div>
                <flux:text>Application status</flux:text>
                <flux:badge size="sm" :color="$subject->statusColor()">{{ $subject->statusLabel() }}</flux:badge>
            </div>
        </div>

        <flux:separator variant="subtle" class="flyout-divider" />
        <flux:heading>Workers ({{ $subject->passes->count() }})</flux:heading>
        <flux:table class="table-compact flyout-table">
            <flux:table.columns>
                <flux:table.column>Worker</flux:table.column>
                <flux:table.column>Passport no.</flux:table.column>
                <flux:table.column>Nationality</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($subject->passes as $pass)
                    <flux:table.row :key="'pass-'.$pass->id">
                        <flux:table.cell variant="strong">{{ $pass->worker_name }}</flux:table.cell>
                        <flux:table.cell>{{ $pass->passport_no }}</flux:table.cell>
                        <flux:table.cell>{{ $pass->nationality }}</flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
        @break

    @case('local_transfer')
        <div>
            <div>
                <flux:text>From</flux:text>
                <flux:heading>{{ $subject->fromContractor->name }}</flux:heading>
            </div>
            <div>
                <flux:text>To</flux:text>
                <flux:heading>{{ $subject->toContractor->name }}</flux:heading>
            </div>
            <div>
                <flux:text>Workers</flux:text>
                <flux:heading>{{ $subject->workers_count }}</flux:heading>
            </div>
            <div>
                <flux:text>Submitted</flux:text>
                <flux:heading>{{ $subject->submitted_at->format('d M Y') }}</flux:heading>
            </div>
            <div>
                <flux:text>Worker type</flux:text>
                <flux:heading>{{ $subject->workerTypeLabel() }}{{ match (true) { $subject->isReturn() => ' · return to CLAB', $subject->needsContract() => ' · on CLAB\'s contract', default => '' } }}</flux:heading>
            </div>
            <div>
                <flux:text>Transfer status</flux:text>
                <flux:badge size="sm" :color="$subject->stageColor()">{{ $subject->stageLabel() }}</flux:badge>
            </div>
            <div>
                <flux:text>Reason</flux:text>
                <flux:heading>{{ $subject->reason ?? '—' }}</flux:heading>
            </div>
            @if ($subject->hou_outcome === 'verified')
                <div>
                    <flux:text>Verified by HOU Operation</flux:text>
                    <flux:heading>{{ $subject->hou_by }}, {{ $subject->hou_at->format('d M Y') }}{{ $subject->hou_note ? ' · '.$subject->hou_note : '' }}</flux:heading>
                </div>
            @endif
        </div>

        @if ($subject->workers->isNotEmpty())
            <flux:separator variant="subtle" class="flyout-divider" />
            <flux:heading>Workers ({{ $subject->workers->count() }})</flux:heading>
            <flux:table class="table-compact flyout-table">
                <flux:table.columns>
                    <flux:table.column>Worker</flux:table.column>
                    <flux:table.column>Passport no.</flux:table.column>
                    <flux:table.column>Nationality</flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($subject->workers as $worker)
                        <flux:table.row :key="'ltw-'.$worker->id">
                            <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                            <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                            <flux:table.cell>{{ $worker->nationality }}</flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
        @break

    @case('vdr_batch')
        @php
            $workorder = $subject->workorder;
            $snapshot = $subject->quotaSnapshot();
        @endphp
        <div>
            <div>
                <flux:text>Contractor</flux:text>
                <flux:heading>{{ $workorder->contractor->name }}</flux:heading>
            </div>
            <div>
                <flux:text>Workorder no.</flux:text>
                <flux:heading>{{ $workorder->workorder_no }}</flux:heading>
            </div>
            <div>
                <flux:text>Country</flux:text>
                <flux:heading>{{ $subject->country }}</flux:heading>
            </div>
            <div>
                <flux:text>Quota</flux:text>
                <flux:heading>{{ $snapshot['approved'] }} approved · {{ $snapshot['before'] }} used before · {{ $snapshot['left'] }} left after</flux:heading>
            </div>
            <div>
                <flux:text>Quota expiry</flux:text>
                <x-expiry-date :date="$workorder->quota?->expires_at" field />
            </div>
            <div>
                <flux:text>Batch status</flux:text>
                <flux:badge size="sm" :color="$subject->stageColor()">{{ $subject->stageLabel() }}</flux:badge>
            </div>
            @if ($subject->is_replacement)
                <div>
                    <flux:text>Replacement</flux:text>
                    <flux:heading>{{ $subject->replacement_reason }}</flux:heading>
                </div>
            @endif
        </div>

        {{-- Who did the steps before the CEO's, in this round --}}
        <flux:separator variant="subtle" class="flyout-divider" />
        <flux:heading>Approval so far</flux:heading>
        <flux:table class="table-compact flyout-table">
            <flux:table.columns>
                <flux:table.column>Step</flux:table.column>
                <flux:table.column>By</flux:table.column>
                <flux:table.column>Date</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($subject->roundSteps() as $step)
                    <flux:table.row :key="'vs-'.$step->id">
                        <flux:table.cell variant="strong">{{ $step->stepLabel() }}{{ $step->isReturned() ? ' (returned)' : '' }}</flux:table.cell>
                        <flux:table.cell>{{ $step->by_name }}</flux:table.cell>
                        <flux:table.cell>{{ $step->acted_at->format('d M Y') }}</flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>

        <flux:separator variant="subtle" class="flyout-divider" />
        <flux:heading>Workers ({{ $subject->workers->count() }})</flux:heading>
        <flux:table class="table-compact flyout-table">
            <flux:table.columns>
                <flux:table.column>Worker</flux:table.column>
                <flux:table.column>Passport no.</flux:table.column>
                <flux:table.column>Biodata</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($subject->workers as $worker)
                    <flux:table.row :key="'vw-'.$worker->id">
                        <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                        <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                        <flux:table.cell>{{ $worker->biodataTypeLabel() }}</flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
        @break

    @case('permit_renewal')
        <div>
            <div>
                <flux:text>Contractor</flux:text>
                <flux:heading>{{ $subject->contractor->name }}</flux:heading>
            </div>
            <div>
                <flux:text>Workorder no.</flux:text>
                <flux:heading>{{ $subject->workorder_no }}</flux:heading>
            </div>
            <div>
                <flux:text>Workorder type</flux:text>
                <flux:heading>{{ $subject->workorderTypeLabel() }}</flux:heading>
            </div>
            <div>
                <flux:text>eCLAB no.</flux:text>
                <flux:heading>{{ $subject->eclab_no ?? '— (counter)' }}</flux:heading>
            </div>
            <div>
                <flux:text>Date submitted</flux:text>
                <flux:heading>{{ $subject->submitted_at->format('d M Y') }}</flux:heading>
            </div>
            <div>
                <flux:text>{{ $subject->receiptLabel() }}</flux:text>
                <flux:heading>{{ $subject->receipt_no ?? '—' }}</flux:heading>
            </div>
            <div>
                <flux:text>Renewal status</flux:text>
                <flux:badge size="sm" :color="$subject->stageColor()">{{ $subject->stageLabel() }}</flux:badge>
            </div>
        </div>

        {{-- Who did the steps before the CEO's, in this round --}}
        <flux:separator variant="subtle" class="flyout-divider" />
        <flux:heading>Approval so far</flux:heading>
        <flux:table class="table-compact flyout-table">
            <flux:table.columns>
                <flux:table.column>Step</flux:table.column>
                <flux:table.column>By</flux:table.column>
                <flux:table.column>Date</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($subject->roundSteps() as $step)
                    <flux:table.row :key="'rs-'.$step->id">
                        <flux:table.cell variant="strong">{{ $step->stepLabel() }}{{ $step->isReturned() ? ' (returned)' : '' }}</flux:table.cell>
                        <flux:table.cell>{{ $step->by_name }}</flux:table.cell>
                        <flux:table.cell>{{ $step->acted_at->format('d M Y') }}</flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>

        <flux:separator variant="subtle" class="flyout-divider" />
        <flux:heading>Workers ({{ $subject->workers->count() }})</flux:heading>
        <flux:table class="table-compact flyout-table">
            <flux:table.columns>
                <flux:table.column>Worker</flux:table.column>
                <flux:table.column>Passport no.</flux:table.column>
                <flux:table.column>Last permit date</flux:table.column>
                <flux:table.column>New permit date</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($subject->workers as $worker)
                    <flux:table.row :key="'rw-'.$worker->id">
                        <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                        <flux:table.cell>{{ $worker->new_passport_no ?? $worker->passport_no }}</flux:table.cell>
                        <flux:table.cell>{{ $worker->permit_expires_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                        <flux:table.cell>{{ $worker->new_permit_expires_at->format('d M Y') }}</flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
        @break

    @case('outsource_renewal')
        <div>
            <div>
                <flux:text>Workorder no.</flux:text>
                <flux:heading>{{ $subject->workorder_no }}</flux:heading>
            </div>
            <div>
                <flux:text>Arrival batch</flux:text>
                <flux:heading>{{ $subject->batchLabel() }}</flux:heading>
            </div>
            <div>
                <flux:text>Nationality</flux:text>
                <flux:heading>{{ $subject->nationality }}</flux:heading>
            </div>
            <div>
                <flux:text>FOMEMA suitable</flux:text>
                <flux:heading>{{ $subject->workers->where('fomema_status', 'suitable')->whereNull('outcome')->count() }} of {{ $subject->workers->whereNull('outcome')->count() }}</flux:heading>
            </div>
            <div>
                <flux:text>Renewal status</flux:text>
                <flux:badge size="sm" :color="$subject->stageColor()">{{ $subject->stageLabel() }}</flux:badge>
            </div>
        </div>

        <flux:separator variant="subtle" class="flyout-divider" />
        <flux:heading>Approval so far</flux:heading>
        <flux:table class="table-compact flyout-table">
            <flux:table.columns>
                <flux:table.column>Step</flux:table.column>
                <flux:table.column>By</flux:table.column>
                <flux:table.column>Date</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($subject->roundSteps() as $step)
                    <flux:table.row :key="'ors-'.$step->id">
                        <flux:table.cell variant="strong">{{ $step->stepLabel() }}{{ $step->isReturned() ? ' (returned)' : '' }}</flux:table.cell>
                        <flux:table.cell>{{ $step->by_name }}</flux:table.cell>
                        <flux:table.cell>{{ $step->acted_at->format('d M Y') }}</flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>

        <flux:separator variant="subtle" class="flyout-divider" />
        <flux:heading>Workers ({{ $subject->workers->whereNull('outcome')->count() }})</flux:heading>
        <flux:table class="table-compact flyout-table">
            <flux:table.columns>
                <flux:table.column>Worker</flux:table.column>
                <flux:table.column>Contractor</flux:table.column>
                <flux:table.column>Permit ends</flux:table.column>
                <flux:table.column>FOMEMA</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($subject->workers->whereNull('outcome') as $worker)
                    <flux:table.row :key="'ow-'.$worker->id">
                        <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                        <flux:table.cell>{{ $worker->contractor?->name ?? '—' }}</flux:table.cell>
                        <flux:table.cell>{{ $worker->permit_expires_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                        <flux:table.cell><flux:badge size="sm" :color="$worker->fomemaColor()">{{ $worker->fomemaLabel() }}</flux:badge></flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
        @break

    @case('payment_request')
        <div>
            <div>
                <flux:text>Reference no.</flux:text>
                <flux:heading>{{ $subject->reference_no }}</flux:heading>
            </div>
            <div>
                <flux:text>For</flux:text>
                <flux:heading>{{ $subject->purposeLabel() }}</flux:heading>
            </div>
            <div>
                <flux:text>Amount</flux:text>
                <flux:heading>{{ $subject->amountLabel() }} <span class="font-normal text-zinc-500">(RM {{ number_format((float) $subject->amount_per_worker, 2) }} × {{ $subject->workers_count }})</span></flux:heading>
            </div>
            <div>
                <flux:text>Outsource renewal</flux:text>
                <flux:heading>{{ $subject->renewal->workorder_no }} · {{ $subject->renewal->nationality }}</flux:heading>
            </div>
            <div>
                <flux:text>Requested by</flux:text>
                <flux:heading>{{ $subject->requested_by }}</flux:heading>
            </div>
        </div>

        <flux:separator variant="subtle" class="flyout-divider" />
        <flux:heading>Approval so far</flux:heading>
        <flux:table class="table-compact flyout-table">
            <flux:table.columns>
                <flux:table.column>Step</flux:table.column>
                <flux:table.column>By</flux:table.column>
                <flux:table.column>Date</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($subject->roundSteps() as $step)
                    <flux:table.row :key="'prs-'.$step->id">
                        <flux:table.cell variant="strong">{{ $step->stepLabel() }}{{ $step->isReturned() ? ' (returned)' : '' }}</flux:table.cell>
                        <flux:table.cell>{{ $step->by_name }}</flux:table.cell>
                        <flux:table.cell>{{ $step->acted_at->format('d M Y') }}</flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>

        <flux:separator variant="subtle" class="flyout-divider" />
        <flux:heading>Workers ({{ $subject->workers->count() }})</flux:heading>
        <flux:table class="table-compact flyout-table">
            <flux:table.columns>
                <flux:table.column>Worker</flux:table.column>
                <flux:table.column>Passport no.</flux:table.column>
                <flux:table.column>Contractor</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($subject->workers as $worker)
                    <flux:table.row :key="'pw-'.$worker->id">
                        <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                        <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                        <flux:table.cell>{{ $worker->contractor?->name ?? '—' }}</flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
        @break
@endswitch

<x-callout-stack wire:key="callouts-{{ $request->id }}">
    @if ($problem)
        <div class="approval-callout">
            <flux:callout color="red" icon="circle-exclamation-point" heading="Can't be approved as it stands" :text="$problem" />
        </div>
    @endif

    {{-- Where it stands, for those who don't decide it --}}
    @unless ($canDecide)
        @if ($request->status === 'withdrawn')
            <div class="approval-callout is-info">
                <flux:callout icon="undo-2" :heading="'Withdrawn on '.$request->decided_at->format('d M Y')" text="Staff cancelled what they asked for before it was decided." />
            </div>
        @else
            <x-approval-callout :request="$request" />
        @endif

        @if ($request->status === 'pending' && $request->requested_by === auth()->id() && auth()->user()->isCeo())
            <div class="approval-callout is-info">
                <flux:callout icon="circle-question-mark" heading="This is your own request" text="Another user whose position is CEO decides it." />
            </div>
        @endif
    @endunless
</x-callout-stack>

@if ($canDecide)
    {{-- The CEO decides: the first user whose position is CEO to approve or reject closes the request for everyone --}}
    <flux:separator variant="subtle" class="flyout-divider" />
    <div class="modal-form">
        <flux:textarea wire:model="decisionNote" label="Note" description="Optional when approving; needed when rejecting." rows="3"
            placeholder="e.g. Approved. Make sure the worker returns before the permit renewal." />
        <div class="modal-actions">
            <flux:button wire:click="reject" class="text-red-600! dark:text-red-500!">Reject</flux:button>
            <flux:button wire:click="approve" :disabled="(bool) $problem">Approve</flux:button>
        </div>
    </div>
@elseif ($request->recordUrl() && auth()->user()->canOpen($request->module()))
    <div class="flyout-actions">
        <flux:button size="sm" variant="primary" :href="$request->recordUrl()" wire:navigate>
            {{ match ($request->subject_type) { 'leave' => 'Open leave application', 'special_pass' => 'Open special pass application', 'local_transfer' => 'Open local transfer', 'vdr_batch' => 'Open VDR batch', 'permit_renewal' => 'Open PLKS renewal', 'outsource_renewal' => 'Open outsource renewal', 'payment_request' => 'Open payment request', default => 'Open record' } }}
        </flux:button>
    </div>
@endif
