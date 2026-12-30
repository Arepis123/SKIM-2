{{-- Renewal > Payment Requests: what CLAB pays out for the workers of its PLKS and outsource renewals, and for green cards replaced; VDR > Payment Requests: for new workers. One row a request --}}
<div class="list-page">
    @php
        $vdr = $module === 'vdr';
        $kinds = \App\Models\PaymentRequest::kindsIn($module);
        $edits = auth()->user()->can('edit-module', $module);
        $marksPaid = \App\Support\StatusLists::allows(\App\Models\PaymentRequest::paidList($module), auth()->user());
    @endphp

    <x-breadcrumbs :items="[
        ['label' => \App\Models\User::MODULES[$module]],
        ['label' => 'Payment Requests'],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Payment Requests</flux:heading>
            <flux:subheading>
                What CLAB pays out for {{ $vdr ? 'new workers, once approved: FOMEMA, PLKS and green cards' : 'the workers it renews, once approved: FOMEMA, Lanjutan and green cards' }}. What a contractor pays CLAB is a <flux:link :href="route($vdr ? 'vdr.advices.index' : 'renewals.advices.index')" wire:navigate>payment advice</flux:link>.
            </flux:subheading>
        </div>

        @if ($edits)
            <flux:button variant="primary" :href="\App\Models\PaymentRequest::pageIn($module, 'create')" wire:navigate>New payment request</flux:button>
        @endif
    </div>

    <x-callout-stack>
        @php
            $toPay = $this->toPay;
            $toDecide = $this->waitingForDecision;
            $receiptToCome = $this->receiptToCome;
            $names = fn ($references): string => $references->take(3)->join(', ').($references->count() > 3 ? ' and '.($references->count() - 3).' more' : '');
        @endphp
        {{-- Approved, for those who pay them --}}
        @if ($toPay->isNotEmpty() && $status !== 'approved')
            <div class="approval-callout">
                <flux:callout color="amber" icon="user-check" inline>
                    <flux:callout.heading>{{ $toPay->count() }} {{ str('request')->plural($toPay->count()) }} to pay</flux:callout.heading>
                    <flux:callout.text>{{ $names($toPay) }}. Pay {{ $toPay->count() === 1 ? 'it' : 'them' }}, then mark {{ $toPay->count() === 1 ? 'it' : 'them' }} as paid.</flux:callout.text>
                    <x-slot name="actions">
                        <flux:button size="sm" wire:click="showOnly('approved')">Show them</flux:button>
                    </x-slot>
                </flux:callout>
            </div>
        @endif

        {{-- The money for green cards was transferred to you: the invoice and the receipt come from you --}}
        @if ($receiptToCome->isNotEmpty() && ! in_array($status, ['receipt_to_come', 'receipt_from_me'], true))
            <div class="approval-callout">
                <flux:callout color="amber" icon="receipt-text" inline>
                    <flux:callout.heading>{{ $receiptToCome->count() }} green card {{ str('receipt')->plural($receiptToCome->count()) }} to come from you</flux:callout.heading>
                    <flux:callout.text>{{ $names($receiptToCome) }}. Pay CIDB in CIMS, then add the proforma invoice and the receipt.</flux:callout.text>
                    <x-slot name="actions">
                        <flux:button size="sm" wire:click="showOnly('receipt_from_me')">Show them</flux:button>
                    </x-slot>
                </flux:callout>
            </div>
        @endif

        {{-- In approval, at a step of yours: decided in Notifications --}}
        @if ($toDecide->isNotEmpty())
            <div class="approval-callout">
                <flux:callout color="sky" icon="user-check" inline>
                    <flux:callout.heading>{{ $toDecide->count() }} {{ str('request')->plural($toDecide->count()) }} waiting for your decision</flux:callout.heading>
                    <flux:callout.text>{{ $names($toDecide) }}. You decide {{ $toDecide->count() === 1 ? 'it' : 'them' }} in your notifications.</flux:callout.text>
                    <x-slot name="actions">
                        <flux:button size="sm" :href="route('notifications', ['tab' => 'approvals'])" wire:navigate>Open approval requests</flux:button>
                    </x-slot>
                </flux:callout>
            </div>
        @endif
    </x-callout-stack>

    <div class="filter-area">
        <div class="list-filters">
            <flux:input wire:model.live.debounce.300ms="search" icon="search" :placeholder="$vdr ? 'Search reference, worker, passport, batch, workorder or proforma no....' : 'Search reference, worker, passport, workorder, e-CLAB ref. or proforma no....'" clearable class="list-search" />

            @if (count($kinds) > 1)
                <flux:select wire:model.live="kind" variant="listbox" placeholder="All types" class="list-status" clearable>
                    @foreach ($kinds as $key => $label)
                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif

            <flux:select wire:model.live="purpose" variant="listbox" placeholder="All payments" class="list-status" clearable>
                @foreach (\App\Models\PaymentRequest::purposesFor(array_key_first($kinds)) as $key => $meta)
                    <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="status" variant="listbox" placeholder="All statuses" class="list-status" clearable>
                <flux:select.option value="open">Not paid yet</flux:select.option>
                @foreach (\App\Models\PaymentRequest::STAGES as $key => $meta)
                    <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                @endforeach
                <flux:select.option value="receipt_to_come">{{ \App\Models\PaymentRequest::RECEIPT_TO_COME }}</flux:select.option>
                <flux:select.option value="receipt_from_me">Receipt to come from me</flux:select.option>
            </flux:select>

            <flux:select wire:model.live="contractorId" variant="combobox" :filter="false" placeholder="All contractors" class="list-status">
                <x-slot name="input">
                    <flux:select.input wire:model.live.debounce.300ms="contractorSearch" clearable aria-label="Contractor" />
                </x-slot>

                @foreach ($this->contractorOptions as $option)
                    <flux:select.option :value="(string) $option->id" wire:key="contractor-{{ $option->id }}">{{ $option->isClab() ? 'CLAB' : $option->name }}</flux:select.option>
                @endforeach
            </flux:select>

            @if ($this->hasFilters())
                <flux:button variant="filled" wire:click="clearFilters">Clear filters</flux:button>
            @endif
        </div>
    </div>

    <flux:card class="table-card">
        <flux:table :paginate="$this->requests" bleed>
            <flux:table.columns>
                <flux:table.column>Reference no.</flux:table.column>
                <flux:table.column>For</flux:table.column>
                <flux:table.column>Contractor</flux:table.column>
                <flux:table.column>{{ $vdr ? 'Batch no.' : 'Workorder no.' }}</flux:table.column>
                <flux:table.column>Workers</flux:table.column>
                <flux:table.column align="end">Amount</flux:table.column>
                <flux:table.column>Status</flux:table.column>
                <flux:table.column>Requested</flux:table.column>
                <flux:table.column sticky class="sticky-col"><span class="sr-only">Actions</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->requests as $request)
                    @php
                        $page = $request->page();
                        // Waiting for this user's decision, as its approver or their stand-in: made in Notifications
                        $mine = $request->isInApproval() && $request->approvalRequest?->canBeDecidedBy(auth()->user());
                    @endphp
                    <flux:table.row :key="$request->id" class="hover-row">
                        <flux:table.cell variant="strong">
                            <flux:link :href="$page" variant="ghost" wire:navigate>{{ $request->reference_no }}</flux:link>
                        </flux:table.cell>
                        <flux:table.cell>
                            {{ $request->purposeLabel() }}
                            @if (count($kinds) > 1)
                                <flux:text size="sm">{{ $request->kindLabel() }}</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell class="cell-name">{{ $request->contractorName() ?? $request->contractorsLabel() ?? 'More than one' }}</flux:table.cell>
                        <flux:table.cell>
                            @include('livewire.payment-requests.partials.renewal-links')
                        </flux:table.cell>
                        <flux:table.cell class="tabular">{{ $request->workers_count }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ $request->amountLabel() }}</flux:table.cell>
                        <flux:table.cell>
                            @include('livewire.payment-requests.partials.status')
                        </flux:table.cell>
                        <flux:table.cell>
                            {{ $request->created_at->format('d M Y') }}
                            <flux:text size="sm">{{ $request->requested_by }}</flux:text>
                        </flux:table.cell>
                        <flux:table.cell sticky align="end" class="sticky-col">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $request->reference_no }}" />
                                <flux:menu>
                                    <flux:menu.item icon="eye" :href="$page" wire:navigate>View details</flux:menu.item>
                                    @if ($mine)
                                        <flux:menu.item icon="user-check" :href="route('notifications', ['request' => $request->approvalRequest->id])" wire:navigate>Open the request</flux:menu.item>
                                    @endif
                                    @if ($marksPaid && $request->status === 'approved')
                                        <flux:menu.item icon="circle-check" :href="$request->page(['action' => 'paid'])" wire:navigate>{{ $request->isAdvance() ? 'Mark as transferred' : 'Mark as paid' }}</flux:menu.item>
                                    @endif
                                    @if ($request->isReceiptToCome() && $edits)
                                        <flux:menu.item icon="receipt-text" :href="$request->page(['action' => 'proof'])" wire:navigate>Add invoice or receipt</flux:menu.item>
                                    @endif
                                    @if ($edits && $request->isOpen() && $request->goesOn())
                                        <flux:menu.separator />
                                        <flux:menu.item icon="circle-x" variant="danger" :href="$request->page(['action' => 'cancel'])" wire:navigate>Cancel request</flux:menu.item>
                                    @endif
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="9">
                            <div class="table-empty">
                                <flux:heading>No payment requests found</flux:heading>
                                <flux:text>{{ $this->hasFilters() ? 'Try a different search or clear the filters.' : 'The first one asked for shows here.' }}</flux:text>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>
</div>
