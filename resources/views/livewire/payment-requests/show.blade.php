{{-- Renewal > Payment Requests > details: how much, for whom and why, its workers with their amounts, and its approval;
     marked paid, sent again and cancelled here --}}
<div class="list-page">
    @php
        $request = $paymentRequest;
        $renewals = $request->renewals();
        $lines = $request->lines;
        $toDecide = $request->isInApproval() && $request->approvalRequest?->canBeDecidedBy(auth()->user());
        $receiptGone = $request->isOpen() ? $request->receiptGone() : null;
        $paidByContractor = $request->paidByContractorLabel();
        $severalContractors = $request->contractorName() === null;
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'Payment Requests', 'href' => route('payment-requests.index')],
        ['label' => 'Payment Request Details'],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Payment Request Details</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">{{ $request->reference_no }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text variant="strong">{{ $request->purposeLabel() }}</flux:text>
                <flux:badge size="sm">{{ $request->kindLabel() }}</flux:badge>
                <flux:badge size="sm" :color="$request->stageColor()">{{ $request->stageLabel() }}</flux:badge>
            </div>
        </div>

        <div class="detail-actions">
            @if ($canCancel)
                <flux:button wire:click="startCancel">Cancel request</flux:button>
            @endif
            @if ($canSendAgain)
                <flux:button variant="primary" wire:click="sendAgain">Send again</flux:button>
            @elseif ($toDecide)
                <flux:button variant="primary" :href="route('notifications', ['request' => $request->approvalRequest->id])" wire:navigate>Open the request</flux:button>
            @elseif ($canMarkPaid)
                <flux:button variant="primary" wire:click="startPaid">Mark as paid</flux:button>
            @endif
        </div>
    </div>

    <flux:card class="stat-strip">
        <x-stat label="Total" icon="banknote" color="teal" :value="$request->amountLabel()">
            {{ $request->amountDetail() }}
        </x-stat>

        <x-stat label="Workers" icon="users" color="blue" :value="$request->workers_count">
            {{ $request->contractorName() ?? 'Of more than one contractor' }}
        </x-stat>

        <x-stat label="Requested" icon="calendar" color="amber" :value="$request->created_at->format('d M Y')">
            By {{ $request->requested_by }}
        </x-stat>

        <x-stat label="Paid" icon="circle-check" color="violet" :value="$request->paid_at?->format('d M Y') ?? 'Not yet'">
            {{ match (true) {
                $request->status === 'paid' => $request->payment_ref ? "Ref. {$request->payment_ref}, marked by {$request->paid_by}" : "Marked by {$request->paid_by}",
                $request->status === 'approved' => $request->howToPay(),
                $request->isDropped() => 'Not to be paid',
                default => 'Once approved',
            } }}
        </x-stat>
    </flux:card>

    <div class="application-form">
        <x-callout-stack>
            @if ($receiptGone)
                <div class="approval-callout">
                    <flux:callout variant="danger" icon="circle-exclamation-point" heading="The contractor's receipt was cancelled" :text="$receiptGone" />
                </div>
            @endif
            @if ($request->status === 'cancelled')
                <div class="approval-callout is-info">
                    <flux:callout icon="circle-x" :heading="'Cancelled by '.$request->cancelled_by.' on '.$request->cancelled_at->format('d M Y')" :text="'Reason: '.$request->cancel_reason" />
                </div>
            @elseif ($request->status !== 'paid')
                <x-approval-callout :request="$request->approvalRequest" :link="false" />
            @endif
        </x-callout-stack>

        <flux:card size="sm">
            <flux:heading>Request</flux:heading>
            <div>
                <div>
                    <flux:text>For</flux:text>
                    <flux:heading>{{ $request->purposeLabel() }}</flux:heading>
                </div>
                <div>
                    <flux:text>Contractor</flux:text>
                    <flux:heading>{{ $request->contractorName() ?? 'More than one' }}</flux:heading>
                </div>
                @if ($paidByContractor)
                    <div>
                        <flux:text>Paid by the contractor with</flux:text>
                        <flux:heading>
                            @if ($request->receipt && auth()->user()->canOpen('finance'))
                                <flux:link :href="route('finance.receipts.show', $request->receipt)" variant="ghost" wire:navigate>{{ $paidByContractor }}</flux:link>
                            @else
                                {{ $paidByContractor }}
                            @endif
                        </flux:heading>
                    </div>
                @endif
                <div>
                    <flux:text>{{ $request->kindLabel() }} {{ str('renewal')->plural(max(1, $renewals->count())) }}</flux:text>
                    <flux:heading>
                        @forelse ($renewals as $renewal)
                            <flux:link :href="route($request->isPlks() ? 'renewals.show' : 'outsource-renewals.show', $renewal)" variant="ghost" wire:navigate wire:key="for-{{ $renewal->id }}">{{ $renewal->workorder_no }}</flux:link>{{ $loop->last ? '' : ',' }}
                        @empty
                            None yet
                        @endforelse
                    </flux:heading>
                </div>
            </div>
        </flux:card>

        <flux:card size="sm" class="table-card">
            <flux:heading>Workers</flux:heading>
            <flux:table bleed container:class="directors-table" class="table-compact">
                <flux:table.columns>
                    <flux:table.column>Worker</flux:table.column>
                    <flux:table.column>Passport no.</flux:table.column>
                    @if ($severalContractors)
                        <flux:table.column>Contractor</flux:table.column>
                    @endif
                    @if ($renewals->count() > 1)
                        <flux:table.column>Renewal</flux:table.column>
                    @endif
                    @if ($request->purpose === 'green_card')
                        <flux:table.column>Proforma invoice</flux:table.column>
                    @endif
                    <flux:table.column align="end">Amount (RM)</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($lines as $line)
                        <flux:table.row :key="$line->id" class="hover-row">
                            <flux:table.cell variant="strong">
                                @if ($line->worker_id && auth()->user()->canOpen('labour'))
                                    <flux:link :href="route('labour.workers.show', $line->worker_id)" variant="ghost" wire:navigate>{{ $line->name }}</flux:link>
                                @else
                                    {{ $line->name }}
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>{{ $line->passport_no }}</flux:table.cell>
                            @if ($severalContractors)
                                <flux:table.cell class="cell-name">{{ $line->contractorName() }}</flux:table.cell>
                            @endif
                            @if ($renewals->count() > 1)
                                <flux:table.cell>{{ $line->renewal()?->workorder_no ?? '—' }}</flux:table.cell>
                            @endif
                            @if ($request->purpose === 'green_card')
                                <flux:table.cell>{{ $line->proformaInvoice() ?? '—' }}</flux:table.cell>
                            @endif
                            <flux:table.cell align="end" class="tabular">{{ number_format((float) $line->amount, 2) }}</flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </flux:card>

        @if ($request->approvalRequests->isNotEmpty())
            <flux:card size="sm">
                <x-approval-chains :requests="$request->approvalRequests" />
            </flux:card>
        @endif
    </div>

    <flux:modal name="payment-paid" class="save-view-modal">
        @if ($canMarkPaid)
            <form wire:submit="markPaid" class="modal-form">
                <div>
                    <flux:heading size="lg">{{ $request->reference_no }} paid?</flux:heading>
                    <flux:text class="card-header-text">{{ $request->summaryLine() }}</flux:text>
                </div>

                <flux:date-picker wire:model="paidOn" label="Payment date" :max="today()->toDateString()" />
                <flux:input wire:model="paymentRef" label="Payment ref. no." badge="Optional" placeholder="e.g. the FPX ref." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Mark as paid</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    <flux:modal name="payment-cancel" class="save-view-modal">
        @if ($canCancel)
            <form wire:submit="cancel" class="modal-form">
                <div>
                    <flux:heading size="lg">Cancel {{ $request->reference_no }}?</flux:heading>
                    <flux:text class="card-header-text">Its workers can go on another request.</flux:text>
                </div>

                <flux:textarea wire:model="cancelReason" label="Reason" rows="2" />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Keep it</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">Cancel request</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
