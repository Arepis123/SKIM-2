{{-- Finance > New receipt, or correcting one: who paid and what for, the fees by whom each is paid to, then how it was paid --}}
<div class="list-page">
    @php
        $editing = $this->editing;
        $listUrl = route('finance.receipts.index');
        $backUrl = $editing ? route('finance.receipts.show', $editing) : $listUrl;
        $rm = fn (string $amount) => number_format((float) $amount, 2);
        $reference = \App\Models\Receipt::METHODS[$paidBy]['ref'] ?? null;
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Finance'],
        ['label' => 'All Receipts', 'href' => $listUrl],
        ...($editing ? [['label' => $editing->receipt_no, 'href' => $backUrl], ['label' => 'Edit']] : [['label' => 'New Receipt']]),
    ]" />

    <div>
        <flux:heading size="xl" level="1">{{ $editing ? 'Edit Receipt '.$editing->receipt_no : 'New Receipt' }}</flux:heading>
        <flux:subheading>
            {{ $editing
                ? 'It keeps its number. What you change is in the Activity Logs.'
                : 'Choose the payment type and the workers: SKIM works out the usual fees, and you can change any of them. The receipt gets its number when issued.' }}
        </flux:subheading>
    </div>

    <form wire:submit="submit" class="application-form">
        {{-- The payment advice it is for, or those of the contractor's it may be for --}}
        @if ($advice = $this->advice)
            <flux:callout icon="send">
                <flux:callout.heading>For payment advice {{ $advice->advice_no }}: RM {{ $rm($advice->total) }}</flux:callout.heading>
                <flux:callout.text>
                    Issued {{ $advice->issued_on->format('d M Y') }}, {{ $advice->typeLabel() }}{{ $advice->workersLabel() ? ' for '.$advice->workersLabel() : '' }}.
                    <flux:link :href="route('finance.advices.show', $advice)" target="_blank">Open it</flux:link>
                </flux:callout.text>
                @if (! $editing)
                    <x-slot name="actions">
                        <flux:button size="sm" wire:click="leaveAdvice">Not for this advice</flux:button>
                    </x-slot>
                @endif
            </flux:callout>
        @elseif ($this->waitingAdvices->isNotEmpty())
            <flux:callout icon="send" :heading="$this->waitingAdvices->count() === 1 ? 'This contractor has a payment advice waiting for payment' : 'This contractor has payment advices waiting for payment'">
                <flux:callout.text>If this payment is for {{ $this->waitingAdvices->count() === 1 ? 'it' : 'one of them' }}, choose it below: the receipt is filled in from it, and marks it paid.</flux:callout.text>
                <x-slot name="actions">
                    @foreach ($this->waitingAdvices as $waiting)
                        <flux:button size="sm" wire:key="waiting-{{ $waiting->id }}" wire:click="useAdvice({{ $waiting->id }})">{{ $waiting->advice_no }} · {{ $waiting->typeLabel() }} · RM {{ $rm($waiting->total) }}</flux:button>
                    @endforeach
                </x-slot>
            </flux:callout>
        @endif
        <flux:error name="adviceId" />

        <flux:card size="sm">
            <flux:heading>Receipt</flux:heading>
            <div class="form-grid card-form">
                <flux:select wire:model.live="paymentType" variant="listbox" searchable label="Payment type" placeholder="What it is for">
                    @foreach ($this->paymentTypes() as $key => $meta)
                        <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:date-picker wire:model="receivedOn" label="Receipt date" :max="today()->toDateString()" />

                @include('livewire.finance.partials.workers')
            </div>
        </flux:card>

        <flux:card size="sm">
            <flux:heading>Payer Details</flux:heading>
            {{-- What is printed when a field is left empty shows in it, in grey --}}
            @php $payer = $this->payer(); @endphp
            <div class="form-grid card-form">
                <flux:radio.group wire:model.live="payerIs" variant="segmented" label="Payer">
                    @foreach ($this::PAYERS as $key => $label)
                        <flux:radio :value="$key" :label="$label" wire:key="payer-{{ $key }}" />
                    @endforeach
                </flux:radio.group>

                @if ($payerIs === 'other')
                    {{-- No record in SKIM to take them from --}}
                    <flux:field class="span-2" wire:key="company-name">
                        <flux:label>Company name</flux:label>
                        <flux:input wire:model="receivedFrom" />
                        <flux:error name="receivedFrom" />
                    </flux:field>
                    <flux:input wire:model="payerTin" label="TIN number" placeholder="e.g. C20880050010" wire:key="payer-tin" />
                    <flux:input wire:model="payerRoc" label="ROC number" placeholder="e.g. 202001012345" wire:key="payer-roc" />
                @else
                    @include('livewire.finance.partials.contractor', ['required' => true])

                    <flux:field wire:key="received-from">
                        <flux:label badge="Optional">Received from</flux:label>
                        <flux:input wire:model.live.blur="receivedFrom" :placeholder="$payer['received_from']" />
                        <flux:description>Only if someone else paid for the contractor. If it is empty, the receipt has the contractor's name.</flux:description>
                        <flux:error name="receivedFrom" />
                    </flux:field>
                @endif

                <flux:field @class(['span-2' => $payerIs !== 'other'])>
                    <flux:label badge="Optional">Address</flux:label>
                    <flux:textarea wire:model="address" rows="4" :placeholder="$payer['address']" />
                    <flux:error name="address" />
                </flux:field>
            </div>
        </flux:card>

        @include('livewire.finance.partials.fees')

        <flux:card size="sm">
            <flux:heading>Payment</flux:heading>
            <div class="form-grid card-form">
                <flux:select wire:model.live="paidBy" variant="listbox" label="Paid by" placeholder="How it was paid">
                    @foreach (\App\Models\Receipt::METHODS as $key => $method)
                        <flux:select.option :value="$key">{{ $method['label'] }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:field>
                    <flux:label :badge="$reference ? null : 'Optional'">{{ $reference ?? 'Payment reference' }}</flux:label>
                    <flux:input wire:model="paymentRef" :placeholder="$paidBy === 'mixed' ? 'e.g. Online RM 5,000.00, card RM 2,792.70' : null" />
                    <flux:error name="paymentRef" />
                </flux:field>

                <flux:field>
                    <flux:label badge="Optional">Paid on</flux:label>
                    <flux:date-picker wire:model="paidOn" placeholder="If not the receipt date" :max="today()->toDateString()" clearable />
                    <flux:error name="paidOn" />
                </flux:field>

                <flux:field>
                    <flux:label badge="Optional">Discount (RM)</flux:label>
                    <flux:input wire:model.live.blur="discount" type="number" min="0" step="0.01" />
                    <flux:error name="discount" />
                </flux:field>

                @if ((float) $discount > 0)
                    <flux:field class="span-2">
                        <flux:label>Reason for the discount</flux:label>
                        <flux:input wire:model="discountReason" />
                        <flux:error name="discountReason" />
                    </flux:field>
                @endif

                <flux:field class="span-2">
                    <flux:label badge="Optional">Remarks</flux:label>
                    <flux:textarea wire:model="remarks" rows="2" placeholder="e.g. PLKS renewal for 3 workers" />
                    <flux:error name="remarks" />
                </flux:field>
            </div>
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary">{{ $editing ? 'Save receipt' : 'Issue receipt' }}</flux:button>
        </div>
    </form>

    {{-- It looks like one already issued: most of legacy's cancelled receipts were issued twice --}}
    <flux:modal name="receipt-lookalikes" class="save-view-modal">
        <div class="modal-form">
            <div>
                <flux:heading size="lg">Already issued?</flux:heading>
                <flux:text class="card-header-text">This looks like the same payment as:</flux:text>
                @if ($asking)
                    <div class="item-list">
                        @foreach ($this->lookalikes as $lookalike)
                            <div class="item-row" wire:key="lookalike-{{ $lookalike->id }}">
                                <div class="item-row-text">
                                    <flux:link :href="route('finance.receipts.show', $lookalike)" target="_blank">{{ $lookalike->receipt_no }}</flux:link>
                                    <flux:text size="sm">{{ $lookalike->received_on->format('d M Y') }} · {{ $lookalike->typeLabel() }} · {{ $lookalike->received_from }}{{ $lookalike->payment_ref ? ' · '.$lookalike->payment_ref : '' }}</flux:text>
                                </div>
                                <flux:text variant="strong" class="tabular">RM {{ $rm($lookalike->total) }}</flux:text>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Go back</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" wire:click="submit(true)">Issue anyway</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
