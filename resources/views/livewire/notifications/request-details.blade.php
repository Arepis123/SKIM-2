{{-- Flyout: one approval request ($request), as it stands now. What its approver needs to decide it, in an accordion:
     the details and the approval chain open, the workers closed. The record's own page has the rest. --}}
@php
    $subject = $request->subject;
    $canDecide = $request->canBeDecidedBy(auth()->user());
    $problem = $request->status === 'pending' ? $request->problem() : null;
    // The approver's stand-in, or a Super Admin, deciding a step that isn't theirs: whose it is
    $forStep = $canDecide && $request->decidesForSomeoneElse(auth()->user()) ? $request->currentStep() : null;
    $asStandIn = $forStep && $request->capacityOf(auth()->user()) === 'stand_in';
    $forName = $forStep?->approver()?->name;
    $openRecord = match (true) {
        ! $request->recordUrl() || ! auth()->user()->canOpen($request->module()) => null,
        default => match ($request->subject_type) { 'leave' => 'Open leave application', 'special_pass' => 'Open special pass application', 'local_transfer' => 'Open local transfer', 'vdr_batch' => 'Open VDR batch', 'permit_renewal' => 'Open PLKS renewal', 'outsource_renewal' => 'Open outsource renewal', 'payment_request' => 'Open payment request', default => 'Open record' },
    };
    // Sent again: how the round before it ended
    $before = $request->previousRound();
    $workers = fn (int $count, string $kind = ''): string => $count.' '.($kind ? "{$kind} " : '').str('worker')->plural($count);
    // An outsource renewal's workers but those found unfit and sent to COM: the others keep their place once renewed
    $renewing = $request->subject_type === 'outsource_renewal' ? $subject->workers->reject(fn ($worker) => $worker->outcome === 'com') : null;
    $workerCount = match ($request->subject_type) {
        'special_pass' => $subject->passes->count(),
        'local_transfer', 'vdr_batch', 'permit_renewal' => $subject->workers->count(),
        'payment_request' => $subject->lines->count(),
        'outsource_renewal' => $renewing->count(),
        default => 0,
    };
@endphp

<div>
    <flux:heading size="lg">{{ $request->title() }}</flux:heading>
    <flux:text>
        Requested by {{ $request->requesterName() }} · {{ $request->requested_at->format('d M Y') }}
        {{-- Whoever decides it may want to check the record first; anyone else has the button at the end --}}
        @if ($canDecide && $openRecord)
            · <flux:link :href="$request->recordUrl()" wire:navigate>{{ $openRecord }}</flux:link>
        @endif
    </flux:text>
</div>

<flux:accordion transition class="request-sections">
    <flux:accordion.item expanded heading="Details">
        <div class="request-facts">
            @switch ($request->subject_type)
                @case('leave')
                    <x-request-fact label="Worker" :value="$subject->worker->name" />
                    <x-request-fact label="Contractor" :value="$subject->contractor->name" />
                    <x-request-fact label="Leave" :value="$subject->leave_from->format($subject->leave_from->isSameYear($subject->return_by) ? 'd M' : 'd M Y').' – '.$subject->return_by->format('d M Y').' ('.$subject->days().' days)'" />
                    <x-request-fact label="Destination" :value="$subject->destination" />
                    <x-request-fact label="Permit expiry"><x-expiry-date :date="$subject->worker->permit_expires_at" field /></x-request-fact>
                    <x-request-fact label="Passport expiry"><x-expiry-date :date="$subject->worker->passport_expires_at" field /></x-request-fact>
                    <x-request-fact label="Reason" :value="$subject->reason" wide />
                    @if ($subject->attachment_path)
                        <x-request-fact label="Attachment" wide>
                            <flux:link href="#" wire:click.prevent="downloadAttachment({{ $request->id }})">{{ $subject->attachment_name }}</flux:link>
                        </x-request-fact>
                    @endif
                    @break

                @case('special_pass')
                    <x-request-fact label="Contractor" :value="$subject->contractor->name" />
                    <x-request-fact label="Workers" :value="$workerCount" />
                    <x-request-fact label="Valid for" :value="\App\Models\SpecialPassApplication::VALID_DAYS.' days from the approval'" wide />
                    <x-request-fact label="Reason" :value="$subject->reason" wide />
                    @break

                @case('local_transfer')
                    @php
                        $moving = $workers($subject->workers_count, mb_strtolower($subject->workerTypeLabel()))
                            .match (true) { $subject->isReturn() => ' · back to CLAB', $subject->needsContract() => " · on CLAB's contract", default => '' };
                    @endphp
                    <x-request-fact label="From" :value="$subject->fromContractor->name" />
                    <x-request-fact label="To" :value="$subject->toContractor->name" />
                    <x-request-fact label="Workers" :value="$moving" wide />
                    @if ($subject->reason)
                        <x-request-fact label="Reason" :value="$subject->reason" wide />
                    @endif
                    @break

                @case('vdr_batch')
                    @php $quota = $subject->quotaSnapshot(); @endphp
                    <x-request-fact label="Contractor" :value="$subject->workorder->contractor->name" />
                    <x-request-fact label="Workers" :value="$workers($workerCount).' from '.$subject->country" />
                    <x-request-fact label="Quota left after" :value="$quota['left'].' of '.$quota['approved']" />
                    <x-request-fact label="Quota expiry"><x-expiry-date :date="$subject->workorder->quota?->expires_at" field /></x-request-fact>
                    <x-request-fact label="Received" :value="$subject->received_by ? $subject->received_by.', '.$subject->received_at->format('d M Y') : null" />
                    <x-request-fact label="Processed" :value="$subject->processed_by ? $subject->processed_by.', '.$subject->processed_at->format('d M Y') : null" />
                    @if ($subject->is_replacement)
                        <x-request-fact label="Replacement for" :value="$subject->replacement_reason" wide />
                    @endif
                    @break

                @case('permit_renewal')
                    <x-request-fact label="Contractor" :value="$subject->contractor->name" />
                    <x-request-fact label="Workers" :value="$workers($workerCount).' · '.$subject->workorderTypeLabel()" />
                    @break

                @case('outsource_renewal')
                    <x-request-fact label="Nationality" :value="$subject->nationality" />
                    <x-request-fact label="Arrival batch" :value="$subject->batchLabel()" />
                    <x-request-fact label="Workers" :value="$workers($workerCount, 'outsource')" />
                    <x-request-fact label="FOMEMA suitable" :value="$renewing->where('fomema_status', 'suitable')->count().' of '.$workerCount" />
                    @break

                @case('payment_request')
                    <x-request-fact label="Amount" :value="$subject->amountLabel()" />
                    <x-request-fact label="For" :value="$subject->purposeLabel().', '.$subject->kindLabel()" />
                    <x-request-fact label="Workers" :value="$workers($workerCount).' · '.$subject->amountDetail()" />
                    <x-request-fact label="Contractor" :value="$subject->contractorName() ?? $subject->contractorsLabel() ?? 'More than one'" />
                    @if (($eclabPayments = $subject->eclabPaymentRefs())->isNotEmpty())
                        <x-request-fact label="e-CLAB payment ref. no." :value="$eclabPayments->join(', ', ' and ')" wide />
                    @elseif ($subject->isPlks() || $subject->isVdr() || $subject->isAdvance())
                        <x-request-fact :label="ucfirst($subject->applicationsName($subject->renewals()->count()))" :value="$subject->renewals()->map(fn ($renewal) => \App\Models\PaymentRequest::numberOf($renewal))->join(', ')" wide />
                    @else
                        <x-request-fact label="Outsource renewal" :value="$subject->renewal->workorder_no.' · '.$subject->renewal->nationality" />
                    @endif
                    @if ($subject->isAdvance())
                        <x-request-fact label="Transfer to" :value="$subject->requested_by" />
                        {{-- Theirs to give once the money is transferred --}}
                        @if ($subject->status === 'paid')
                            <x-request-fact label="Receipts" wide>
                                @forelse ($subject->files as $file)
                                    <div wire:key="receipt-{{ $file->id }}">
                                        <flux:link href="#" wire:click.prevent="downloadReceipt({{ $request->id }}, {{ $file->id }})">{{ $file->file_name }}</flux:link>
                                    </div>
                                @empty
                                    To come
                                @endforelse
                            </x-request-fact>
                        @endif
                    @endif
                    @break
            @endswitch
            @if ($before)
                <x-request-fact label="Sent again (round {{ $request->round }})" wide :value="$before->endedLine()" />
            @endif
        </div>
    </flux:accordion.item>

    <flux:accordion.item expanded heading="Approval chain">
        <x-approval-chain :request="$request" />
    </flux:accordion.item>

    @if ($workerCount && $request->subject_type !== 'leave')
        {{-- The workers by name, with the one thing about each that matters to the approval --}}
        @php
            [$about, $rows] = match ($request->subject_type) {
                'special_pass' => ['Nationality', $subject->passes->map(fn ($pass) => [$pass->id, $pass->worker_name, $pass->nationality, null])],
                'local_transfer' => ['Nationality', $subject->workers->map(fn ($worker) => [$worker->id, $worker->name, $worker->nationality, null])],
                'vdr_batch' => ['Biodata type', $subject->workers->map(fn ($worker) => [$worker->id, $worker->name, $worker->biodataTypeLabel(), null])],
                'permit_renewal' => ['New permit date', $subject->workers->map(fn ($worker) => [$worker->id, $worker->name, $worker->new_permit_expires_at?->format('d M Y'), null])],
                'outsource_renewal' => ['FOMEMA', $renewing->map(fn ($worker) => [$worker->id, $worker->name, $worker->fomemaLabel(), $worker->fomemaColor()])],
                'payment_request' => match (true) {
                    $subject->amount_per_worker === null => ['Amount', $subject->lines->map(fn ($line) => [$line->id, $line->name, 'RM '.number_format((float) $line->amount, 2), null])],
                    $subject->isAdvance() && $subject->status === 'paid' => ['Proforma invoice', $subject->lines->map(fn ($line) => [$line->id, $line->name, $line->proformaInvoice(), null])],
                    default => ['Contractor', $subject->lines->map(fn ($line) => [$line->id, $line->name, $line->contractorName(), null])],
                },
            };
        @endphp
        <flux:accordion.item :heading="'Workers ('.$workerCount.')'">
            <flux:table class="table-compact">
                <flux:table.columns>
                    <flux:table.column>Worker</flux:table.column>
                    <flux:table.column>{{ $about }}</flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($rows as [$id, $name, $value, $color])
                        <flux:table.row :key="'worker-'.$id">
                            <flux:table.cell variant="strong">{{ $name }}</flux:table.cell>
                            <flux:table.cell>
                                @if ($color)
                                    <flux:badge size="sm" :color="$color" inset="top bottom">{{ $value }}</flux:badge>
                                @else
                                    {{ $value ?? '—' }}
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </flux:accordion.item>
    @endif
</flux:accordion>

<x-callout-stack wire:key="callouts-{{ $request->id }}">
    @if ($problem)
        <div class="approval-callout">
            <flux:callout color="red" icon="circle-exclamation-point" heading="Can't be approved as it stands" :text="$problem" />
        </div>
    @endif

    @if ($forStep)
        <div class="approval-callout">
            @if ($forName)
                <flux:callout color="sky" icon="information-circle" :heading="'You are deciding for '.$forName"
                    :text="'“'.$forStep->name.'” is their step'.($asStandIn ? ', and you stand in for them until '.$forStep->approver()->awayNow->ends_on->format('d M Y').'. It is marked as decided by you as their stand-in, and they are told.' : '. It is marked as decided by you as Super Admin, and they are told.')" />
            @else
                <flux:callout color="sky" icon="information-circle" heading="This step has no approver yet"
                    :text="'You can decide “'.$forStep->name.'” as Super Admin, or pick its approver in Configuration > Approval Steps.'" />
            @endif
        </div>
    @endif

    {{-- Where it stands, for those who don't decide it --}}
    @unless ($canDecide)
        @if ($request->status === 'withdrawn')
            <div class="approval-callout is-info">
                <flux:callout icon="undo-2" :heading="'Withdrawn on '.$request->decided_at->format('d M Y')" text="Staff cancelled what they asked for before it was decided." />
            </div>
        @else
            <x-approval-callout :request="$request" :link="false" />
        @endif
    @endunless
</x-callout-stack>

@if ($canDecide)
    <flux:separator variant="subtle" class="flyout-divider" />
    <div class="modal-form">
        <flux:textarea wire:model="decisionNote" label="Note" rows="2"
            :description="$request->canBeRejected() ? 'Needed to return or reject it.' : 'Needed to return it.'" />
        <div class="modal-actions">
            @if ($request->canBeRejected())
                <flux:button wire:click="reject" class="text-red-600! dark:text-red-500!">Reject</flux:button>
            @endif
            <flux:button wire:click="returnForCorrection">Return for correction</flux:button>
            <flux:button wire:click="approve" :disabled="(bool) $problem">Approve</flux:button>
        </div>
    </div>
@elseif ($openRecord)
    <div class="flyout-actions">
        <flux:button size="sm" variant="primary" :href="$request->recordUrl()" wire:navigate>
            {{ $openRecord }}
        </flux:button>
    </div>
@endif
