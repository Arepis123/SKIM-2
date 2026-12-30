{{-- Finance > Receipt details: same layout as Transfer details --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Finance'],
        ['label' => 'All Receipts', 'href' => route('finance.receipts.index')],
        ['label' => 'Receipt Details'],
    ]" />

    @php
        // View only in Finance (Super Admin > Users): no correcting. Only the Finance Manager cancels
        $canChange = ! $receipt->isCancelled() && auth()->user()->can('edit-module', 'finance');
        $canCancel = ! $receipt->isCancelled() && auth()->user()->can('cancel-receipts');
        $rm = fn (string $amount) => number_format((float) $amount, 2);
        [$comesOff, $stays] = collect($usedOn)->partition('comes_off')->map(fn ($uses) => $uses->pluck('label')->join(', ', ' and '))->all();
    @endphp

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Receipt Details</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">{{ $receipt->receipt_no }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text variant="strong">{{ $receipt->received_from }}</flux:text>
                <flux:badge size="sm" :color="$receipt->statusColor()">{{ $receipt->statusLabel() }}</flux:badge>
            </div>
        </div>

        <div class="detail-actions">
            @if ($canCancel)
                <flux:button wire:click="startCancel">Cancel receipt</flux:button>
            @endif
            @if ($canChange)
                <flux:button :href="route('finance.receipts.edit', $receipt)" wire:navigate>Edit</flux:button>
            @endif
            <flux:button variant="primary" :href="route('finance.receipts.print', $receipt)" target="_blank">Print receipt</flux:button>
        </div>
    </div>

    <flux:card class="stat-strip">
        <x-stat label="Total" icon="banknote" color="teal" :value="'RM '.$rm($receipt->total)">
            {{ $receipt->isCancelled() ? 'Cancelled: not counted' : ((float) $receipt->discount ? 'After RM '.$rm($receipt->discount).' discount' : 'With SST') }}
        </x-stat>

        <x-stat label="SST" icon="receipt-text" color="violet" :value="'RM '.$rm($receipt->sst)">
            {{ (float) $receipt->sst ? $receipt->sstRate().'% of RM '.$rm($receipt->taxedAmount()) : 'No fees with service tax' }}
        </x-stat>

        <x-stat label="Payment type" icon="wallet" color="blue" :value="$receipt->typeLabel()">
            {{ $receipt->workersLabel() ?? 'Not for workers' }}
        </x-stat>

        <x-stat label="Received" icon="calendar" color="amber" :value="$receipt->received_on->format('d M Y')">
            {{ $receipt->methodLabel() }}
        </x-stat>
    </flux:card>

    <div class="application-form">
        @if ($receipt->isCancelled())
            <flux:callout color="red" icon="undo-2" :heading="'Cancelled by '.$receipt->cancelled_by.' on '.$receipt->cancelled_at->format('d M Y')" :text="'Reason: '.$receipt->cancel_reason" />
        @endif

        @include('livewire.finance.partials.fees-table', ['of' => $receipt])

        <flux:card size="sm">
            <div class="card-header">
                <flux:heading>Payer Details</flux:heading>
                @if ($receipt->contractor)
                    @can('module', 'contractor')
                        <flux:button size="xs" variant="subtle" inset="top bottom right" :href="route('contractors.show', $receipt->contractor)" wire:navigate>View contractor</flux:button>
                    @endcan
                @endif
            </div>
            <div>
                @if ($receipt->contractor)
                    <div>
                        <flux:text>Contractor</flux:text>
                        <flux:heading>{{ $receipt->contractor->isClab() ? 'CLAB' : $receipt->contractor->name.' · '.$receipt->contractor->clab_id }}</flux:heading>
                    </div>
                    {{-- Someone else paid, on an older receipt --}}
                    @if ($receipt->received_from !== $receipt->contractor->name)
                        <div>
                            <flux:text>Received from</flux:text>
                            <flux:heading>{{ $receipt->received_from }}</flux:heading>
                        </div>
                    @endif
                @else
                    @foreach (['Company name (not a CLAB contractor)' => $receipt->received_from, 'TIN number' => $receipt->payer_tin, 'ROC number' => $receipt->payer_roc] as $label => $value)
                        <div>
                            <flux:text>{{ $label }}</flux:text>
                            <flux:heading>{{ $value ?? '—' }}</flux:heading>
                        </div>
                    @endforeach
                @endif
                <div>
                    <flux:text>Address</flux:text>
                    <flux:heading>{{ $receipt->address ? implode(', ', preg_split('/\s*\R\s*/', $receipt->address)) : '—' }}</flux:heading>
                </div>
            </div>
        </flux:card>

        <flux:card size="sm">
            <flux:heading>Payment</flux:heading>
            <div>
                <div>
                    <flux:text>Paid by</flux:text>
                    <flux:heading>{{ $receipt->methodLabel() }}</flux:heading>
                </div>
                <div>
                    <flux:text>Payment reference</flux:text>
                    <flux:heading>{{ $receipt->payment_ref ?? '—' }}</flux:heading>
                </div>
                <div>
                    <flux:text>Paid on</flux:text>
                    <flux:heading>{{ $receipt->paid_on?->format('d M Y') ?? '—' }}</flux:heading>
                </div>
                <div>
                    <flux:text>Issued by</flux:text>
                    <flux:heading>{{ $receipt->created_by_name }}, {{ $receipt->created_at->format('d M Y') }}</flux:heading>
                </div>
                <div>
                    <flux:text>Payment advice</flux:text>
                    <flux:heading>
                        @if ($receipt->paymentAdvice)
                            <flux:link :href="route('finance.advices.show', $receipt->paymentAdvice)" wire:navigate>{{ $receipt->paymentAdvice->advice_no }}</flux:link>
                        @else
                            —
                        @endif
                    </flux:heading>
                </div>
                <div>
                    <flux:text>Remarks</flux:text>
                    <flux:heading>{{ $receipt->remarks ?? '—' }}</flux:heading>
                </div>
            </div>
        </flux:card>

        {{-- Where this receipt's number is: filled in from its payment advice, or keyed in by Operation --}}
        <flux:card size="sm">
            <flux:heading>Used on</flux:heading>
            @if ($usedOn)
                <div class="made-contracts">
                    @foreach ($usedOn as $use)
                        @if ($use['url'])
                            <flux:button size="sm" :href="$use['url']" wire:navigate>{{ $use['label'] }}</flux:button>
                        @else
                            <flux:badge>{{ $use['label'] }}</flux:badge>
                        @endif
                    @endforeach
                </div>
            @else
                <flux:text class="card-header-text">No PLKS renewal or VDR batch has this receipt no. yet.</flux:text>
            @endif
        </flux:card>
    </div>

    <flux:modal name="receipt-cancel" class="save-view-modal">
        @if ($canCancel)
            <form wire:submit="cancel" class="modal-form">
                <div>
                    <flux:heading size="lg">Cancel receipt {{ $receipt->receipt_no }}?</flux:heading>
                    <flux:text class="card-header-text">
                        It can't be undone. The receipt keeps its number, and its amounts no longer count.{{ $comesOff ? " Its number comes off {$comesOff}." : '' }}{{ $stays ? " It is used on {$stays}, which will still show its number." : '' }}{{ $receipt->paymentAdvice ? " Payment advice {$receipt->paymentAdvice->advice_no} will wait for payment again." : '' }}
                    </flux:text>
                </div>

                <flux:textarea wire:model="cancelReason" label="Reason" rows="2" placeholder="e.g. Issued twice for the same payment." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Keep receipt</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">Cancel receipt</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
