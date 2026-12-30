{{-- Renewal or VDR > Payment Requests > details: how much, for whom and why, its workers with their amounts, the
     proforma invoices and receipts of one for green cards, and its approval; marked paid, sent again and cancelled here --}}
<div class="list-page">
    @php
        $request = $paymentRequest;
        $renewals = $request->renewals();
        $lines = $request->lines;
        $toDecide = $request->isInApproval() && $request->approvalRequest?->canBeDecidedBy(auth()->user());
        $eclabPayments = $request->eclabPaymentRefs();
        $severalContractors = $request->contractorName() === null;
        $number = fn ($renewal) => \App\Models\PaymentRequest::numberOf($renewal);
        // What each contractor paid CLAB with, before CLAB pays FOMEMA for it
        $receipts = $request->isVdr() ? $renewals->pluck('receipt_no')->filter()->unique()->values() : null;
    @endphp

    <x-breadcrumbs :items="[
        ['label' => \App\Models\User::MODULES[$request->module()]],
        ['label' => 'Payment Requests', 'href' => \App\Models\PaymentRequest::pageIn($request->module(), 'index')],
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
                <flux:button variant="primary" wire:click="startPaid">{{ $request->isAdvance() ? 'Mark as transferred' : 'Mark as paid' }}</flux:button>
            @elseif ($canAddProof)
                <flux:button :variant="$stillToCome ? 'primary' : null" wire:click="startProof">Add invoice or receipt</flux:button>
            @endif
        </div>
    </div>

    <flux:card class="stat-strip">
        <x-stat label="Total" icon="banknote" color="teal" :value="$request->amountLabel()">
            {{ $request->amountDetail() }}
        </x-stat>

        <x-stat label="Workers" icon="users" color="blue" :value="$request->workers_count">
            {{ $request->contractorName() ?? 'Of '.($request->contractorsLabel() ?? 'more than one contractor') }}
        </x-stat>

        <x-stat label="Requested" icon="calendar" color="amber" :value="$request->created_at->format('d M Y')">
            By {{ $request->requested_by }}
        </x-stat>

        <x-stat :label="$request->isAdvance() ? 'Transferred' : 'Paid'" icon="circle-check" color="violet" :value="$request->paid_at?->format('d M Y') ?? 'Not yet'">
            {{ match (true) {
                $request->status === 'paid' => $request->payment_ref ? "Ref. {$request->payment_ref}, marked by {$request->paid_by}" : "Marked by {$request->paid_by}",
                $request->status === 'approved' => $request->howToPay(),
                $request->isDropped() => $request->isAdvance() ? 'Not to be transferred' : 'Not to be paid',
                default => 'Once approved',
            } }}
        </x-stat>
    </flux:card>

    <div class="application-form">
        <x-callout-stack>
            @if ($request->status === 'cancelled')
                <div class="approval-callout is-info">
                    <flux:callout icon="circle-x" :heading="'Cancelled by '.$request->cancelled_by.' on '.$request->cancelled_at->format('d M Y')" :text="'Reason: '.$request->cancel_reason" />
                </div>
            @elseif ($request->status !== 'paid')
                <x-approval-callout :request="$request->approvalRequest" :link="false" />
            @elseif ($stillToCome)
                <div class="approval-callout">
                    <flux:callout icon="receipt-text" color="amber" :heading="'Still to come from '.$request->requested_by.': '.$stillToCome"
                        :text="$request->isVdr() ? 'Pay CIDB in CIMS first.' : 'Pay CIDB in CIMS first. The TP doesn\'t wait for this.'" />
                </div>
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
                    <flux:heading>{{ $request->contractorName() ?? $request->contractorsLabel() ?? 'More than one' }}</flux:heading>
                </div>
                {{-- Of several contractors: beside each worker below --}}
                @if ($eclabPayments->isNotEmpty() && ! $severalContractors)
                    <div>
                        <flux:text>e-CLAB payment ref. no.</flux:text>
                        <flux:heading>{{ $eclabPayments->join(', ', ' and ') }}</flux:heading>
                    </div>
                @endif
                @if ($request->isAdvance())
                    <div>
                        <flux:text>Transfer to</flux:text>
                        <flux:heading>{{ $request->requested_by }}</flux:heading>
                    </div>
                @endif
                <div>
                    <flux:text>{{ ucfirst($request->applicationsName(max(1, $renewals->count()))) }}</flux:text>
                    <flux:heading>
                        @forelse ($renewals as $renewal)
                            <flux:link :href="$request->applicationPage($renewal)" variant="ghost" wire:navigate wire:key="for-{{ $renewal->id }}">{{ $number($renewal) }}</flux:link>{{ $loop->last ? '' : ',' }}
                        @empty
                            None yet
                        @endforelse
                    </flux:heading>
                </div>
                @if ($receipts !== null)
                    <div>
                        <flux:text>{{ $receipts->count() > 1 ? 'Official receipts' : 'Official receipt' }}</flux:text>
                        <flux:heading>{{ $receipts->join(', ') ?: 'None yet' }}</flux:heading>
                    </div>
                @endif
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
                        @if ($eclabPayments->isNotEmpty())
                            <flux:table.column>e-CLAB payment ref. no.</flux:table.column>
                        @endif
                    @endif
                    @if ($renewals->count() > 1)
                        <flux:table.column>{{ match (true) { $request->isForReplacements() => 'Replacement', $request->isVdr() => 'Batch', default => 'Renewal' } }}</flux:table.column>
                    @endif
                    @if ($request->isAdvance())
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
                                @if ($eclabPayments->isNotEmpty())
                                    <flux:table.cell>{{ $line->eclab_payment_ref ?? '—' }}</flux:table.cell>
                                @endif
                            @endif
                            @if ($renewals->count() > 1)
                                <flux:table.cell>{{ $line->renewal() ? $number($line->renewal()) : '—' }}</flux:table.cell>
                            @endif
                            @if ($request->isAdvance())
                                <flux:table.cell>{{ $line->proformaInvoice() ?? '—' }}</flux:table.cell>
                            @endif
                            <flux:table.cell align="end" class="tabular">{{ number_format((float) $line->amount, 2) }}</flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </flux:card>

        @if ($request->isAdvance() && $request->status === 'paid')
            <flux:card size="sm">
                <flux:heading>Receipts</flux:heading>
                @if ($request->files->isEmpty())
                    <flux:text class="card-header-text">None uploaded.</flux:text>
                @else
                    <div class="item-list">
                        @foreach ($request->files as $file)
                            <div class="item-row" wire:key="file-{{ $file->id }}">
                                <div class="item-row-text">
                                    <div class="truncate" title="{{ $file->file_name }}"><flux:text variant="strong">{{ $file->file_name }}</flux:text></div>
                                    <flux:text size="sm">{{ \Illuminate\Support\Number::fileSize($file->size) }} · {{ $file->uploaded_by }}, {{ $file->created_at->format('d M Y') }}</flux:text>
                                </div>
                                <div>
                                    <flux:button variant="ghost" size="sm" icon="download" wire:click="downloadFile({{ $file->id }})" aria-label="Download {{ $file->file_name }}" />
                                    @if ($file->canBeDeletedBy(auth()->user()))
                                        <flux:button variant="ghost" size="sm" icon="trash" wire:click="confirmDeleteFile({{ $file->id }})" aria-label="Delete {{ $file->file_name }}" />
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </flux:card>
        @endif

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
                    <flux:heading size="lg">{{ $request->reference_no }} {{ $request->isAdvance() ? 'transferred to '.$request->requested_by : 'paid' }}?</flux:heading>
                    <flux:text class="card-header-text">{{ $request->summaryLine() }}</flux:text>
                </div>

                <flux:date-picker wire:model="paidOn" :label="$request->isAdvance() ? 'Transfer date' : 'Payment date'" :max="today()->toDateString()" />
                <flux:input wire:model="paymentRef" label="Payment ref. no." badge="Optional" :placeholder="$request->isAdvance() ? 'e.g. the bank ref.' : 'e.g. the FPX ref.'" />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">{{ $request->isAdvance() ? 'Mark as transferred' : 'Mark as paid' }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    @if ($request->isAdvance())
        <flux:modal name="payment-proof" class="save-view-modal" wire:close="resetFiles">
            @if ($canAddProof)
                @php [$one, $many] = $request->isVdr() ? ['batch', 'batches'] : ['application', 'applications']; @endphp
                <form wire:submit="saveProof" class="modal-form">
                    <div>
                        <flux:heading size="lg">Add invoice or receipt</flux:heading>
                        <div class="card-header-text">
                            <flux:text inline>Tick the {{ $many }} on one proforma invoice.</flux:text>
                            <x-info about="the invoice and the receipt">
                                <p>Paid on more than one invoice? Save them one at a time.</p>
                                <p>Workers not processed yet are marked Processed GC/TP on the date below.</p>
                                <p>The receipt can be added later: untick every {{ $one }} to add a receipt only.</p>
                            </x-info>
                        </div>
                    </div>

                    <flux:field>
                        <flux:checkbox.group wire:model="proofFor" :label="ucfirst($many)">
                            @if ($proofApplications->count() > 1)
                                <div class="progress-workers-all">
                                    <flux:checkbox.all :label="'All '.$proofApplications->count().' '.$many" />
                                </div>
                            @endif
                            <div class="item-list progress-workers">
                                @foreach ($proofApplications as $key => $application)
                                    <div class="item-row" wire:key="proof-{{ $key }}">
                                        <flux:checkbox :value="$key" :label="($request->isVdr() ? 'Batch ' : '').$application['workorder'].' · '.$application['name']"
                                            :description="count($application['ids']).' '.str('worker')->plural(count($application['ids'])).' · '.($application['invoice'] ?? 'No invoice yet').($application['toProcess'] > 0 ? ' · Not processed yet' : '')" />
                                    </div>
                                @endforeach
                            </div>
                        </flux:checkbox.group>
                        <flux:error name="proofFor" />
                        <flux:error name="proofFor.*" />
                    </flux:field>

                    <flux:input wire:model="proformaInvoice" label="Proforma invoice no." placeholder="e.g. PFHQP26120001234" />
                    @if ($proofApplications->sum('toProcess') > 0)
                        <flux:date-picker wire:model="processedOn" label="Date processed" :min="$request->paid_at->toDateString()" :max="today()->toDateString()" />
                    @endif
                    <flux:field>
                        <flux:label badge="Optional">Receipt</flux:label>
                        @include('livewire.payment-requests.partials.receipt-files')
                    </flux:field>

                    <div class="modal-actions">
                        <flux:modal.close>
                            <flux:button variant="filled">Cancel</flux:button>
                        </flux:modal.close>
                        <flux:button type="submit" variant="primary">Save</flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>

        <flux:modal name="payment-receipt-delete" class="save-view-modal">
            @if ($deleting = $request->files->firstWhere('id', $deletingFileId))
                <div class="modal-form">
                    <div>
                        <flux:heading size="lg">Delete {{ $deleting->file_name }}?</flux:heading>
                        <flux:text class="card-header-text">This cannot be undone.</flux:text>
                    </div>

                    <div class="modal-actions">
                        <flux:modal.close>
                            <flux:button variant="filled">Cancel</flux:button>
                        </flux:modal.close>
                        <flux:button variant="danger" wire:click="deleteFile">Delete</flux:button>
                    </div>
                </div>
            @endif
        </flux:modal>
    @endif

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
