{{-- Renewal > PLKS renewal > Renewal details: the workers, documents and payment, the status (Processed, the approval, then
     JIM, the CIDB temporary pass, and the upload to e-CLAB or the handover at the counter), the tracking log and the application's details. --}}
<div class="list-page">
    @php
        $contractor = $renewal->contractor;
        $draft = $renewal->isDraft();
        // View only in Renewal (Super Admin > Users): the draft can't be changed, nor the renewal moved on or closed
        $editsRenewals = auth()->user()->can('edit-module', 'renewal');
        $editable = $draft && $editsRenewals;
        $processProblem = $draft ? $renewal->processProblem() : null;
        // Processed: ticked by its status list's members; it can be taken back while its approval is not decided
        $canProcess = $renewal->canProcess(auth()->user());
        $request = $renewal->approvalRequest;
        $canTakeBack = $editsRenewals && $request?->canBeTakenBackBy(auth()->user());
        // After the approval each worker goes on alone: the steps waiting, earliest first, and who is on hold. None to take
        // while they only wait for a payment asked for
        $pending = $renewal->pendingSteps();
        $first = collect($pending)->first(fn ($step) => $step['workers']->isNotEmpty()) ?? collect($pending)->first(fn ($step) => $step['held']->isNotEmpty());
        $canMarkDone = $renewal->canMarkDone(auth()->user());
        // Rejected in approval: whoever sent it chooses what to undo, and closes it off
        $canCloseOff = $renewal->canCloseOff(auth()->user());
        $workers = $renewal->workers;
        $expired = $workers->filter->wasExpired()->count();
        $documentsIn = count(\App\Models\PermitRenewal::REQUIRED_DOCUMENTS) - count($renewal->missingDocuments());
        $hasResult = $workers->whereNotNull('outcome')->isNotEmpty();
        // Where each worker stands, while the renewal is past the approval and not finished
        $afterApproval = $renewal->isAfterApproval();
        // Approved and nothing recorded since: the approval is still the news
        $untouched = $renewal->status === 'approved' && $workers->every(fn ($worker) => $worker->stage === 'approved' && ! $worker->hold_reason && ! $worker->outcome);
        // Who is to submit to FWCMS/JIM, and may be left out instead
        $canLeaveOut = $editsRenewals && $renewal->isAfterApproval() && $workers->contains('stage', 'approved');
        // " · Aung Min and Kyaw Zin", " · 5 workers", or nothing when it is every worker
        $whom = fn ($some) => $some->count() === $workers->count() ? '' : ' · '.($some->count() <= 3 ? $some->pluck('name')->join(', ', ' and ') : $some->count().' workers');
        $typeWarning = $editable ? $renewal->typeWarning() : null;
        $fromEclab = $renewal->isFromEclab();
        // Each worker's Special Pass, made in the contractor's Special Pass tab: shown only, none applied for here
        $specialPasses = $this->specialPasses;
        $hasActions = $editable || $canLeaveOut;
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'PLKS Renewal', 'href' => route('renewals.index')],
        ['label' => 'Renewal Details'],
    ]" />

    {{-- Header --}}
    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">PLKS Renewal</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">{{ $renewal->workorder_no }}</flux:text>
                <x-tag-dots :tags="$tags" />
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:link :href="route('contractors.show', $contractor)" variant="ghost" wire:navigate>{{ $contractor->name }}</flux:link>
                <flux:badge size="sm">Normal workers</flux:badge>
                <flux:badge size="sm" :color="$renewal->isSpecialPass() ? 'orange' : 'zinc'">{{ $renewal->workorderTypeLabel() }}</flux:badge>
                @if ($renewal->isFromEclab())
                    <flux:badge size="sm" color="indigo" icon="globe">{{ $renewal->eclab_no }}</flux:badge>
                @endif
                <flux:badge size="sm" :color="$renewal->stageColor()">{{ $renewal->stageLabel() }}</flux:badge>
                @if ($onHold = $workers->filter->isOnHold()->count())
                    <flux:badge size="sm" color="amber" icon="clock">{{ $onHold }} on hold</flux:badge>
                @endif
                {{-- Workers with a Special Pass pending or in force, seen from any tab: opens the Workers tab --}}
                @if ($withPass = $specialPasses->filter->isOpen()->count())
                    <flux:badge as="button" size="sm" color="amber" icon="id-card-lanyard" wire:click="$set('tab', 'workers')">{{ $withPass }} with a Special Pass</flux:badge>
                @endif
                <x-done-badge :record="$renewal" />
            </div>
        </div>

        <div class="detail-actions">
            @if ($canTakeBack)
                <flux:button wire:click="startTakeBack">Take back to draft</flux:button>
            @endif

            @if ($canProcess)
                @if ($processProblem && ($fixPart = $renewal->processProblemPart()))
                    {{-- Not ready yet: opens the tab where what is missing is put right, and points it out --}}
                    <flux:button variant="primary" x-on:click="$wire.$set('tab', '{{ $fixPart }}').then(() => $pointOut('{{ $fixPart }}'))">Mark as processed</flux:button>
                @elseif ($processProblem)
                    {{-- The contractor's problem, put right outside the renewal --}}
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
        <x-stat label="Workers" icon="users" color="blue" :value="$workers->count()">
            {{ $expired ? $expired.' with the permit already expired when applied' : 'None expired when applied' }}
        </x-stat>

        <x-stat label="Date submitted" icon="calendar" color="violet" :value="$renewal->submitted_at->format('d M Y')">
            {{ $renewal->completed_at ? 'Completed '.$renewal->completed_at->format('d M Y') : (int) $renewal->submitted_at->diffInDays(today()).' '.str('day')->plural((int) $renewal->submitted_at->diffInDays(today())).' ago' }}
        </x-stat>

        <x-stat label="Required documents" icon="clipboard-check" color="teal" :value="$fromEclab ? 'Not needed' : $documentsIn.' of '.count(\App\Models\PermitRenewal::REQUIRED_DOCUMENTS)">
            {{ $renewal->receipt_no ? ($fromEclab ? 'e-CLAB payment ref. ' : 'Receipt ').$renewal->receipt_no : 'No '.lcfirst($renewal->receiptLabel()).' yet' }}
        </x-stat>

        @php
            $withJim = $workers->whereIn('stage', ['submitted', 'paid'])->count();
            $lastResult = $workers->max('jim_received_at');
        @endphp
        <x-stat label="Renewed" icon="id-card" color="amber" :value="$hasResult ? $workers->where('outcome', 'renewed')->count().' of '.$workers->count() : '—'">
            {{ match (true) {
                $withJim > 0 => $withJim.' still with JIM',
                (bool) $lastResult => 'Last from JIM '.$lastResult->format('d M Y'),
                default => 'After JIM\'s result',
            } }}
        </x-stat>
    </flux:card>

    <x-callout-stack>
        {{-- Where the renewal stands --}}
        @if ($draft && in_array($request?->status, ['returned', 'taken_back'], true))
            <x-approval-callout :request="$request" />
        @elseif ($request && ($renewal->isInApproval() || $untouched))
            {{-- Decided in Notifications, step by step --}}
            <x-approval-callout :request="$request" :next="$untouched" />
        @elseif ($pending !== [])
            {{-- Each step some workers wait for (the others don't wait for them), then who is on hold --}}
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
            @if (($held = $pending[0]['stage'] === 'approved' ? $pending[0]['held'] : collect())->isNotEmpty())
                @php
                    $holdDays = \App\Models\PermitRenewal::HOLD_DAYS;
                    $overdue = fn ($worker) => (bool) $worker->held_at?->lt(today()->subDays($holdDays));
                    $late = $held->filter($overdue)->count();
                    $since = fn ($worker) => $worker->holdLabel().($worker->held_at ? ' since '.$worker->held_at->format('d M Y') : '');
                @endphp
                {{-- One line: the reason (and since when, for one worker), and a follow-up once over HOLD_DAYS; each worker and what to do in Info --}}
                <div class="approval-callout" wire:key="held">
                    <flux:callout color="amber" icon="clock" :heading="'On hold'.($whom($held) ?: ' · every worker')" inline>
                        <flux:callout.text>
                            {{ $held->count() === 1 ? $since($held->first()) : $held->groupBy('hold_reason')->map(fn ($some) => $some->first()->holdLabel().' ('.$some->count().')')->join(', ') }}.
                            @if ($late)
                                {{ $held->count() === 1 ? 'Over '.$holdDays.' days' : $late.' over '.$holdDays.' days' }}: follow {{ $late === 1 ? 'it' : 'them' }} up with Immigration.
                            @endif
                            <x-info about="the workers on hold">
                                @if ($held->count() > 1)
                                    @foreach ($held as $worker)
                                        <p>{{ $worker->name }}: {{ $since($worker) }}{{ $overdue($worker) ? ', over '.$holdDays.' days' : '' }}.</p>
                                    @endforeach
                                @endif
                                <p>Follow a hold up with Immigration once it is over {{ $holdDays }} days.</p>
                                <p>Submit to FWCMS/JIM once Immigration let them through, or leave them out on the Workers tab.</p>
                            </x-info>
                        </flux:callout.text>
                        @if ($editsRenewals && $first['stage'] !== 'approved')
                            <x-slot name="actions">
                                <flux:button size="sm" wire:click="startProgress('approved')">Submit to FWCMS/JIM</flux:button>
                            </x-slot>
                        @endif
                    </flux:callout>
                </div>
            @endif
        @elseif ($renewal->status === 'completed')
            @php $handovers = $workers->pluck('handover_type')->filter()->unique(); @endphp
            <div class="approval-callout is-info">
                <flux:callout color="green" icon="circle-check" :heading="'Completed on '.$renewal->completed_at->format('d M Y')"
                    :text="$workers->where('outcome', 'renewed')->count().' of '.$workers->count().' '.str('permit')->plural($workers->count()).' renewed. '.match (true) {
                        $fromEclab => 'ePass and temporary pass uploaded to e-CLAB.',
                        $handovers->count() > 1 => 'Passports handed back, some by reverse courier.',
                        $handovers->first() === 'courier' => 'Passports sent back by reverse courier.',
                        default => 'Passports handed back at the counter.',
                    }" />
            </div>
        @elseif (in_array($renewal->status, ['approval_rejected', 'rejected'], true))
            <x-rejection-callout :record="$renewal" what="renewal">Its workers can be in another renewal.</x-rejection-callout>
        @elseif ($renewal->status === 'closed')
            <div class="approval-callout is-info">
                <flux:callout icon="circle-x" :heading="'Closed on '.$renewal->closed_at?->format('d M Y')" :text="'Reason: '.$renewal->close_reason" />
            </div>
        @elseif ($editable)
            @include('livewire.renewals.partials.draft-callout', [
                'stage' => 'Draft',
                'missing' => $processProblem && $processProblem === $renewal->documentsProblem() ? $renewal->missingDocuments() : [],
                'ready' => 'Workers can still be changed.',
                'more' => 'Take a worker out, or change their new passport or permit date.',
            ])
        @endif

        @include('livewire.renewals.partials.runaway-callout')

        {{-- Once it has ended: marked as done for audit, or to mark --}}
        <x-done-callout :record="$renewal" what="renewal" />

        {{-- The draft's workorder type doesn't fit its workers' last permit dates: a warning, staff decide --}}
        @if ($typeWarning)
            <div class="approval-callout">
                <flux:callout color="amber" icon="triangle-exclamation-point" :heading="'Check the workorder type: '.$renewal->workorderTypeLabel()" :text="$typeWarning" inline>
                    <x-slot name="actions">
                        <flux:button size="sm" wire:click="$set('tab', 'details')">Change it</flux:button>
                    </x-slot>
                </flux:callout>
            </div>
        @endif
    </x-callout-stack>

    {{-- Tabs --}}
    <flux:tab.group class="detail-tabs">
        <flux:tabs wire:model.live="tab" scrollable>
            <flux:tab name="details">Details</flux:tab>
            <flux:tab name="workers">Workers</flux:tab>
            <flux:tab name="payments">
                Payment Requests
                @if ($openPayments = $payments->filter->isOpen()->count())
                    <flux:badge size="sm" color="amber" class="tab-count">{{ $openPayments }}</flux:badge>
                @endif
            </flux:tab>
            <flux:tab name="log">
                Tracking Log
                @if ($open = $renewal->logs->filter->isOpen()->count())
                    <flux:badge size="sm" color="amber" class="tab-count">{{ $open }}</flux:badge>
                @endif
            </flux:tab>
            <flux:tab name="approval">Approval</flux:tab>
            <flux:tab name="documents">
                Documents &amp; Payment
                @if ($renewal->missingDocuments() !== [] || ! $renewal->receipt_no)
                    <flux:badge size="sm" color="amber" class="tab-count">!</flux:badge>
                @endif
            </flux:tab>
        </flux:tabs>

        {{-- The workers (the legacy "List of FCL") --}}
        <flux:tab.panel name="workers" class="tab-panel" data-point-out="workers">
            @include('livewire.renewals.partials.workers-table')

            @include('livewire.renewals.partials.runaway-card')
        </flux:tab.panel>

        {{-- What CLAB pays out for its workers, only listed: made, paid and cancelled in Renewal > Payment Requests --}}
        <flux:tab.panel name="payments" class="tab-panel">
            @include('livewire.payment-requests.partials.renewal-list', ['requestFor' => $editsRenewals ? $renewal->nextPayment() : null,
                'none' => 'The FOMEMA payment is requested before the renewal, and the Lanjutan once the workers are submitted to FWCMS/JIM. The green card payment is requested once their permits are renewed.'])
        </flux:tab.panel>

        {{-- Required documents (picking the date received ticks one off; none from e-CLAB) and the payment, as on the legacy renewal
             workorder; then the documents uploaded to the application, each for it only or for some of its workers too --}}
        <flux:tab.panel name="documents" class="tab-panel" data-point-out="documents">
            {{-- Both cards alike: what is needed and a badge for where it stands, then a row per item (item-list) --}}
            @php
                $documentCount = count(\App\Models\PermitRenewal::REQUIRED_DOCUMENTS);
                $covered = $renewal->fees ?? [];
            @endphp
            <div class="grid gap-4 lg:grid-cols-2">
                <flux:card size="sm">
                    <div class="card-header">
                        <div>
                            <flux:heading>Required documents</flux:heading>
                            <flux:text class="card-header-text">
                                {{ match (true) {
                                    $fromEclab => 'The application came from e-CLAB ('.$renewal->eclab_no.'), so the contractor brings nothing to the counter.',
                                    $editable => 'Pick the date each was received to tick it off; clear the date to undo. All are needed before sending for approval.',
                                    default => 'As received with the application.',
                                } }}
                            </flux:text>
                        </div>
                        @if ($fromEclab)
                            <flux:badge size="sm">Not needed</flux:badge>
                        @else
                            <flux:badge size="sm" :color="$documentsIn === $documentCount ? 'green' : 'zinc'">{{ $documentsIn }} of {{ $documentCount }} received</flux:badge>
                        @endif
                    </div>

                    @unless ($fromEclab)
                        <div class="item-list">
                            @foreach (\App\Models\PermitRenewal::REQUIRED_DOCUMENTS as $key => $label)
                                @php $got = $renewal->documentReceived($key); @endphp
                                <div class="item-row" wire:key="required-{{ $key }}">
                                    <div class="item-row-text">
                                        <flux:text variant="strong">{{ $loop->iteration }}. {{ $label }}</flux:text>
                                        @if ($got)
                                            <div class="item-row-badge">
                                                <flux:badge size="sm" color="green">Received by {{ $got['by'] }}</flux:badge>
                                            </div>
                                        @endif
                                    </div>
                                    <div class="item-row-value">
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
                    @endunless
                </flux:card>

                <flux:card size="sm">
                    <div class="card-header">
                        <div>
                            <flux:heading>Payment</flux:heading>
                            <flux:text class="card-header-text">
                                {{ match (true) {
                                    $fromEclab => 'Paid in e-CLAB, which sends only the payment\'s ref. no.',
                                    $editable && ! $renewal->receipt_no && $renewal->currentAdvice() => 'The official receipt no. and the fees it covers are filled in when Finance issue the receipt from payment advice '.$renewal->currentAdvice()->advice_no.'. The receipt no. is needed before sending for approval.',
                                    $editable => 'Key in the official receipt no. and tick the fees it covers. The receipt no. is needed before sending for approval.',
                                    default => 'As paid with the application.',
                                } }}
                            </flux:text>
                        </div>
                        <flux:badge size="sm" :color="$renewal->receipt_no ? 'green' : 'zinc'">{{ $renewal->receipt_no ? 'Paid' : ($fromEclab ? 'No ref. no. yet' : 'No receipt no. yet') }}</flux:badge>
                    </div>

                    <div class="item-list">
                        <div class="item-row">
                            <div class="item-row-text">
                                <flux:text variant="strong">{{ $renewal->receiptLabel() }}</flux:text>
                            </div>
                            <div class="item-row-value">
                                @if ($editable)
                                    <flux:input wire:model.live.blur="receiptNo" size="sm" :placeholder="$fromEclab ? 'e.g. OR-L-123456-1234' : 'e.g. OR100001-KL'" :aria-label="$renewal->receiptLabel()" />
                                    <flux:error name="receiptNo" />
                                @else
                                    <flux:text>{{ $renewal->receipt_no ?? '—' }}</flux:text>
                                @endif
                            </div>
                        </div>

                        {{-- The fees the official receipt covers: e-CLAB sends none --}}
                        @unless ($fromEclab)
                            @if ($editable)
                                <flux:checkbox.group wire:model.live="fees">
                                    <div class="item-row">
                                        <div class="item-row-text">
                                            <flux:text variant="strong">The receipt covers</flux:text>
                                        </div>
                                        <div class="item-row-value flex justify-end">
                                            <div class="w-24"><flux:checkbox.all label="Tick all" /></div>
                                        </div>
                                    </div>
                                    @foreach (\App\Models\PermitRenewal::FEES as $key => $fee)
                                        <div class="item-row" wire:key="fee-{{ $key }}">
                                            <div class="item-row-text">
                                                <flux:text variant="strong">{{ $fee['label'] }}</flux:text>
                                                <flux:text size="sm">{{ $fee['description'] }}</flux:text>
                                            </div>
                                            <div class="item-row-value flex justify-end">
                                                <div class="w-24"><flux:checkbox :value="$key" label="Covered" /></div>
                                            </div>
                                        </div>
                                    @endforeach
                                </flux:checkbox.group>
                            @else
                                @foreach (\App\Models\PermitRenewal::FEES as $key => $fee)
                                    <div class="item-row" wire:key="fee-{{ $key }}">
                                        <div class="item-row-text">
                                            <flux:text variant="strong">{{ $fee['label'] }}</flux:text>
                                            <flux:text size="sm">{{ $fee['description'] }}</flux:text>
                                        </div>
                                        <div class="item-row-value">
                                            <flux:text>{{ in_array($key, $covered, true) ? 'Covered' : 'Not covered' }}</flux:text>
                                        </div>
                                    </div>
                                @endforeach
                            @endif
                        @endunless
                    </div>
                </flux:card>
            </div>

            @include('livewire.payment-advices.partials.card', ['record' => $renewal])

            @include('livewire.renewals.partials.documents')
        </flux:tab.panel>

        {{-- Approval: Processed, each round of its approval, then what happened after it --}}
        <flux:tab.panel name="approval" class="tab-panel">
            @php
                // After the approval, each step for the workers it is for (renewed: only those JIM renewed, or may yet):
                // when it was done for them, by whom, and what was noted. Each worker goes on alone, so a step can be part done.
                $toJim = $workers->where('outcome', '!=', 'not_submitted');
                $renewed = $workers->whereNotIn('outcome', ['not_renewed', 'not_submitted']);
                $notes = fn ($some, $note) => $some->map($note)->filter()->unique()->join('; ') ?: null;
                $after = [
                    ['label' => 'Submitted to FWCMS/JIM', 'for' => $toJim, 'on' => 'jim_submitted_at', 'by' => 'jim_submitted_by', 'stage' => 'approved',
                        'note' => fn ($done) => $notes($done, fn ($w) => $w->jim_submission_note)],
                    ['label' => 'Lanjutan paid', 'for' => $toJim->reject->without_lanjutan, 'on' => 'paid_at', 'by' => null, 'stage' => 'submitted',
                        'note' => fn ($done) => $notes($done, fn ($w) => $w->paymentFor('lanjutan')?->reference_no)],
                    ['label' => 'Received from JIM', 'for' => $toJim, 'on' => 'jim_received_at', 'by' => 'jim_received_by', 'stage' => 'paid',
                        'note' => fn ($done) => $notes($done, fn ($w) => $w->jim_ref_no ? 'Ref. no. '.$w->jim_ref_no : null)],
                    ['label' => 'Processed GC/TP', 'for' => $renewed->reject->without_gc, 'on' => 'gc_processed_at', 'by' => 'gc_processed_by', 'stage' => 'jim_received',
                        'note' => fn ($done) => $notes($done, fn ($w) => $w->proforma_invoice)],
                    ['label' => 'CIDB temporary pass (TP CIDB) received', 'for' => $renewed, 'on' => 'tp_received_at', 'by' => 'tp_received_by', 'stage' => 'gc_processed',
                        'note' => fn ($done) => null],
                    ...($fromEclab ? [
                        ['label' => 'ePass and TP uploaded to e-CLAB', 'for' => $renewed, 'on' => 'completed_at', 'by' => 'completed_by', 'stage' => 'tp_received',
                            'note' => fn ($done) => $done->isNotEmpty() ? $renewal->eclab_no : null],
                    ] : [
                        ['label' => 'Contractor notified', 'for' => $workers, 'on' => 'contractor_told_at', 'by' => 'contractor_told_by', 'stage' => 'tp_received',
                            'note' => fn ($done) => $notes($done, fn ($w) => $w->toldViaLabel())],
                        ['label' => 'Handed over', 'for' => $workers, 'on' => 'completed_at', 'by' => 'completed_by', 'stage' => 'contractor_told',
                            'note' => fn ($done) => $notes($done, fn ($w) => $w->handoverTypeLabel() ? $w->handoverTypeLabel().($w->courier_tracking_no ? ' · '.$w->courier_tracking_no : '') : null)],
                    ]),
                ];
                $after = array_map(function (array $row) use ($afterApproval) {
                    $done = $row['for']->filter(fn ($w) => $w->{$row['on']} !== null);
                    $firstOn = $done->min($row['on']);
                    $lastOn = $done->max($row['on']);

                    return [
                        'label' => $row['label'],
                        'status' => match (true) {
                            $row['for']->isEmpty() && $afterApproval => ['Not needed', 'zinc'],
                            $done->isNotEmpty() && $done->count() === $row['for']->count() => ['Done', 'green'],
                            $done->isNotEmpty() => [$done->count().' of '.$row['for']->count().' done', 'sky'],
                            $row['for']->contains(fn ($w) => $w->nextStep() === $row['stage']) => ['Next', 'sky'],
                            default => ['Not yet', 'zinc'],
                        },
                        'by' => $row['by'] ? ($done->pluck($row['by'])->filter()->unique()->join(', ') ?: null) : null,
                        'date' => match (true) {
                            ! $firstOn => null,
                            $firstOn->isSameDay($lastOn) => $firstOn->format('d M Y'),
                            default => $firstOn->format('d M').' – '.$lastOn->format('d M Y'),
                        },
                        'comment' => $row['note']($done),
                    ];
                }, $after);
            @endphp
            @include('livewire.renewals.partials.approval')
        </flux:tab.panel>

        {{-- What happened to the renewal, and notes to follow up --}}
        <flux:tab.panel name="log" class="tab-panel">
            @include('livewire.renewals.partials.emails')

            @include('livewire.vdr.partials.tracking-log', ['logs' => $renewal->logs, 'what' => 'renewal', 'locked' => $renewal->isDone()])
        </flux:tab.panel>

        {{-- The application, who sent it, and the contractor --}}
        <flux:tab.panel name="details" class="tab-panel">
            <div class="grid gap-4">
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
                            <flux:text>Attending officer</flux:text>
                            <flux:heading>{{ $renewal->attending_officer ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Person in charge (CLAB)</flux:text>
                            <flux:heading>{{ $renewal->person_in_charge ?? '—' }}</flux:heading>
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

    @include('livewire.renewals.partials.process-modals', [
        'note' => 'Its '.$workers->count().' '.str('worker')->plural($workers->count())." can't be changed after this, unless it is returned for correction or you take it back.",
    ])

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
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Save</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- Draft: take a worker out. After the approval: leave out a worker still to submit to FWCMS/JIM, with why --}}
    <flux:modal name="renewal-remove-worker" class="save-view-modal">
        @if ($editing && ($editable || ($canLeaveOut && $editing->stage === 'approved')))
            <form wire:submit="removeWorker" class="modal-form">
                <div>
                    @if ($editable)
                        <flux:heading size="lg">Take {{ $editing->name }} out of renewal {{ $renewal->workorder_no }}?</flux:heading>
                        <flux:text class="card-header-text">Give the passport back to the sender. The worker can be in another renewal.</flux:text>
                    @else
                        <flux:heading size="lg">Leave {{ $editing->name }} out of renewal {{ $renewal->workorder_no }}?</flux:heading>
                        <flux:text class="card-header-text">
                            They won't be submitted to FWCMS/JIM, so their permit is not renewed here.{{ $fromEclab ? '' : ' Their passport goes back to the contractor with the others.' }}
                        </flux:text>
                    @endif
                </div>

                @unless ($editable)
                    <flux:textarea wire:model="actionReason" label="Reason" rows="2"
                        :placeholder="$editing->isOnHold() ? 'e.g. '.$editing->holdLabel().': Immigration would not clear them.' : 'e.g. The contractor withdrew this worker.'" />
                @endunless

                {{-- Still Renewal In-Progress: staff choose the status from now, seeing the permit and passport dates --}}
                @if ($editing->needsStatusChoice())
                    @php $statusGroups = \App\Support\OptionLists::groups('substatuses'); @endphp
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <flux:text>Permit expiry</flux:text>
                            <x-expiry-date :date="$editing->permit_expires_at" field />
                        </div>
                        <div>
                            <flux:text>Passport expiry</flux:text>
                            <x-expiry-date :date="$editing->passportExpiry()" field />
                        </div>
                    </div>

                    <flux:select wire:model.live="substatusAfter" variant="listbox" searchable label="Substatus from now" placeholder="Choose a substatus"
                        :description="'They are Renewal In-Progress.'.($editing->substatus_before ? ' Before the renewal: '.\App\Models\Worker::STATUSES[$editing->status_before]['label'].' · '.$editing->substatus_before.'.' : '')">
                        @foreach ($editing->substatusChoices() as $option)
                            <flux:select.option :value="$option">{{ $option }} ({{ \App\Models\Worker::STATUSES[$statusGroups[$option] ?? 'active']['label'] }})</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model="statusAfter" label="Status from now" description="Follows the substatus. Change it if needed.">
                        @foreach (\App\Models\Worker::STATUSES as $key => $status)
                            <flux:select.option :value="$key">{{ $status['label'] }}</flux:select.option>
                        @endforeach
                    </flux:select>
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

    @include('livewire.renewals.partials.progress-modals')
    @include('livewire.renewals.partials.green-card-modal')
    @include('livewire.renewals.partials.runaway-answers-modal')
    @include('livewire.payment-advices.partials.withdraw-modal')
    <x-close-off-modal :record="$renewal" what="renewal" />
    <x-done-modals :record="$renewal" what="renewal" locks="no more changes or tracking log notes" placeholder="e.g. Missing note added to the tracking log." />
</div>
