{{-- Finance > Payment advice details: same layout as Receipt details --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Finance'],
        ['label' => 'Payment Advices', 'href' => route('finance.advices.index')],
        ['label' => 'Payment Advice Details'],
    ]" />

    @php
        $receipt = $advice->receipt;
        // View only in Finance (Super Admin > Users): no correcting, withdrawing or issuing its receipt
        $canChange = $advice->isWaiting() && auth()->user()->can('edit-module', 'finance');
        $rm = fn (string $amount) => number_format((float) $amount, 2);
        $days = (int) $advice->issued_on->diffInDays(today());
    @endphp

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Payment Advice Details</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">{{ $advice->advice_no }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text variant="strong">{{ $advice->issued_to }}</flux:text>
                <flux:badge size="sm" :color="$advice->statusColor()">{{ $advice->statusLabel() }}</flux:badge>
            </div>
        </div>

        <div class="detail-actions">
            @if ($canChange)
                <flux:button wire:click="startWithdraw">Withdraw</flux:button>
                <flux:button :href="route('finance.advices.edit', $advice)" wire:navigate>Edit</flux:button>
                <flux:button :href="route('finance.receipts.create', ['advice' => $advice->id])" wire:navigate>Issue receipt</flux:button>
            @endif
            <flux:button variant="primary" :href="route('finance.advices.print', $advice)" target="_blank">Print payment advice</flux:button>
        </div>
    </div>

    <flux:card class="stat-strip">
        <x-stat label="Total to pay" icon="banknote" color="teal" :value="'RM '.$rm($advice->total)">
            {{ (float) $advice->sst ? 'With RM '.$rm($advice->sst).' SST' : 'No fees with service tax' }}
        </x-stat>

        <x-stat label="Payment type" icon="wallet" color="blue" :value="$advice->typeLabel()">
            {{ $advice->workersLabel() ?? 'Not for workers' }}
        </x-stat>

        <x-stat label="Issued" icon="calendar" color="amber" :value="$advice->issued_on->format('d M Y')">
            By {{ $advice->created_by_name }}
        </x-stat>

        @if ($receipt)
            <x-stat label="Receipt" icon="receipt-text" color="violet" :value="$receipt->receipt_no" :href="route('finance.receipts.show', $receipt)">
                RM {{ $rm($receipt->total) }} on {{ $receipt->received_on->format('d M Y') }}
            </x-stat>
        @else
            <x-stat label="Receipt" icon="receipt-text" color="violet" value="None yet">
                {{ $advice->isWaiting() ? ($days ? 'Waiting '.$days.' '.str('day')->plural($days) : 'Issued today') : 'Not to be paid' }}
            </x-stat>
        @endif
    </flux:card>

    <div class="application-form">
        @if ($advice->withdrawn_at)
            <flux:callout icon="undo-2" :heading="'Withdrawn by '.$advice->withdrawn_by.' on '.$advice->withdrawn_at->format('d M Y')" :text="'Reason: '.$advice->withdraw_reason" />
        @endif

        @include('livewire.finance.partials.fees-table', ['of' => $advice])

        <flux:card size="sm">
            <div class="card-header">
                <flux:heading>Issued to</flux:heading>
                @if ($advice->contractor)
                    @can('module', 'contractor')
                        <flux:button size="xs" variant="subtle" inset="top bottom right" :href="route('contractors.show', $advice->contractor)" wire:navigate>View contractor</flux:button>
                    @endcan
                @endif
            </div>
            <div>
                <div>
                    <flux:text>Name</flux:text>
                    <flux:heading>{{ $advice->issued_to }}</flux:heading>
                </div>
                <div>
                    <flux:text>CLAB ID</flux:text>
                    <flux:heading>{{ $advice->contractor?->clab_id ?? 'Not a contractor' }}</flux:heading>
                </div>
                <div>
                    <flux:text>Attention</flux:text>
                    <flux:heading>{{ $advice->attention ?? '—' }}</flux:heading>
                </div>
                <div>
                    <flux:text>Phone</flux:text>
                    <flux:heading>{{ $advice->phone ?? '—' }}</flux:heading>
                </div>
                <div>
                    <flux:text>Address</flux:text>
                    <flux:heading>{{ $advice->address ? implode(', ', preg_split('/\s*\R\s*/', $advice->address)) : '—' }}</flux:heading>
                </div>
                <div>
                    <flux:text>Application</flux:text>
                    <flux:heading>
                        @if ($advice->subject && auth()->user()->canOpen($advice->subject::MODULE))
                            <flux:link :href="$advice->subjectUrl()" variant="ghost" wire:navigate>{{ $advice->subjectLabel() }}</flux:link>
                        @else
                            {{ $advice->subjectLabel() ?? '—' }}
                        @endif
                    </flux:heading>
                </div>
                <div>
                    <flux:text>Remarks</flux:text>
                    <flux:heading>{{ $advice->remarks ?? '—' }}</flux:heading>
                </div>
            </div>
        </flux:card>
    </div>

    <flux:modal name="advice-withdraw" class="save-view-modal">
        @if ($canChange)
            <form wire:submit="withdraw" class="modal-form">
                <div>
                    <flux:heading size="lg">Withdraw payment advice {{ $advice->advice_no }}?</flux:heading>
                    <flux:text class="card-header-text">It can't be undone. It keeps its number, and no longer waits for payment.</flux:text>
                </div>

                <flux:textarea wire:model="withdrawReason" label="Reason" rows="2" placeholder="e.g. The contractor is not renewing." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Keep payment advice</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">Withdraw</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
