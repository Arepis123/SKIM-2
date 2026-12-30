{{-- The fees on a payment advice's or a receipt's form (KeysInFees), under whom each is paid to, with what they come to --}}
@php
    $totals = $this->totals();
    $rm = fn (string $amount) => number_format((float) $amount, 2);
@endphp
<flux:card size="sm" class="table-card">
    <div class="card-header receipt-fees-header">
        <div>
            <flux:heading>Fees</flux:heading>
            <flux:text class="card-header-text">
                Key over any amount that is different, and its SST follows. The rates are Super Admin's, in Configuration > Finance.
            </flux:text>
        </div>

        <flux:select wire:model.live="addFee" variant="listbox" searchable size="sm" placeholder="Add a fee" class="receipt-add-fee" aria-label="Add a fee">
            @foreach ($this->feesToAdd() as $payee => $fees)
                <flux:select.group :label="$payee">
                    @foreach ($fees as $fee => $label)
                        <flux:select.option :value="$fee" wire:key="add-{{ $fee }}">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select.group>
            @endforeach
        </flux:select>
    </div>

    {{-- Its own message only: each fee shows its own --}}
    <flux:error name="lines" :deep="false" class="worker-error" />

    @if ($lines === [])
        <flux:text class="card-form">{{ $paymentType === '' ? 'Choose the payment type to start with its usual fees, or add them one by one.' : 'This payment type has no usual fees: add them above.' }}</flux:text>
    @else
        <flux:table bleed container:class="directors-table" class="table-compact receipt-fees">
            <flux:table.columns>
                <flux:table.column>Paid to</flux:table.column>
                <flux:table.column>Fee</flux:table.column>
                <flux:table.column align="end">Amount (RM)</flux:table.column>
                <flux:table.column align="end">SST (RM)</flux:table.column>
                <flux:table.column align="end">Total (RM)</flux:table.column>
                <flux:table.column><span class="sr-only">Remove</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($this->lineGroups() as $payee => $fees)
                    @foreach ($fees as $fee)
                        @php
                            $about = \App\Support\ReceiptFees::find($fee);
                            $line = $lines[$fee];
                            $usual = $line['auto'] ? null : $this->suggestion($fee);
                            $lineTotal = \App\Support\ReceiptFees::rm(\App\Support\ReceiptFees::sen($line['amount']) + \App\Support\ReceiptFees::sen($line['sst']));
                        @endphp
                        <flux:table.row :key="'line-'.$fee">
                            <flux:table.cell variant="strong">{{ $loop->first ? $payee : '' }}</flux:table.cell>
                            <flux:table.cell class="receipt-fee">
                                {{ $about['label'] }}
                                {{-- Keyed in beside the fee, as until 30 Dec 2026: it is printed, so it can be changed or taken away --}}
                                @if (trim((string) $line['description']) !== '')
                                    <flux:input wire:model="lines.{{ $fee }}.description" size="sm" :aria-label="'What '.$about['label'].' are for'" />
                                    <flux:error name="lines.{{ $fee }}.description" />
                                @endif
                                @if ($this->isLeftOut($fee) && $paymentType !== 'others')
                                    <flux:text size="sm">Leave it empty if it isn't charged.</flux:text>
                                @endif
                                {{-- Keyed over: what SKIM works out, to go back to --}}
                                @if ($usual && \App\Support\ReceiptFees::sen($usual['amount']) !== \App\Support\ReceiptFees::sen($line['amount']))
                                    <flux:text size="sm">
                                        Usually {{ $rm($usual['amount']) }}.
                                        <flux:link as="button" type="button" wire:click="useSuggested('{{ $fee }}')">Use it</flux:link>
                                    </flux:text>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end">
                                <flux:input wire:model.live.blur="lines.{{ $fee }}.amount" type="number" min="0" step="0.01" size="sm" class="receipt-money" :aria-label="$about['label'].' amount'" :invalid="$errors->has('lines.'.$fee.'.amount')" />
                                <flux:error name="lines.{{ $fee }}.amount" />
                            </flux:table.cell>
                            <flux:table.cell align="end">
                                @if ($about['sst'] ?? false)
                                    <flux:input wire:model.live.blur="lines.{{ $fee }}.sst" type="number" min="0" step="0.01" size="sm" class="receipt-money" :aria-label="$about['label'].' SST'" :invalid="$errors->has('lines.'.$fee.'.sst')" />
                                    <flux:error name="lines.{{ $fee }}.sst" />
                                @else
                                    –
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end" class="tabular">{{ $rm($lineTotal) }}</flux:table.cell>
                            <flux:table.cell align="end">
                                <flux:button variant="ghost" size="sm" icon="x" inset="top bottom" wire:click="removeLine('{{ $fee }}')" :aria-label="'Remove '.$about['label']" />
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                @endforeach
                {{-- As on the printed receipt: an insurer's SST is before service tax, which is CLAB's own --}}
                @foreach (array_filter([
                    'Total before service tax' => $rm($totals['amount']),
                    'Service tax @ '.(float) $this->fees->rate('sst_percent').'%' => $rm($totals['sst']),
                    'Discount' => (float) ($discount ?? 0) ? '−'.$rm($discount) : null,
                    'Total' => $rm($totals['total']),
                ]) as $label => $amount)
                    <flux:table.row :key="'total-'.$loop->index">
                        <flux:table.cell colspan="4" :variant="$loop->last ? 'strong' : null">{{ $label }}</flux:table.cell>
                        <flux:table.cell :variant="$loop->last ? 'strong' : null" align="end" class="tabular">{{ $amount }}</flux:table.cell>
                        <flux:table.cell></flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif
</flux:card>
