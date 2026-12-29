{{--
    CLAB's Official Receipt / Invoice, print-ready (A4), from the receipt in Finance > Receipts. Laid out as legacy's
    (Print Invoice A4): a row for each payee before service tax, the remarks beside Others (SST), then the totals.
--}}
@php
    $title = 'Official receipt '.$receipt->receipt_no;
    $rm = fn (string $amount) => number_format((float) $amount, 2);
    $taxed = $receipt->taxedAmount();
    $untaxed = \App\Support\ReceiptFees::rm(\App\Support\ReceiptFees::sen($receipt->amount) - \App\Support\ReceiptFees::sen($taxed));
    // A cheque's no., or how it was paid more than one way, is in each row already
    $remarks = array_filter([
        ...preg_split('/\R/', (string) $receipt->remarks),
        $receipt->payment_ref && ! isset(\App\Models\Receipt::METHODS[$receipt->paid_by]['ref']) ? 'REF '.$receipt->payment_ref : null,
        $receipt->paid_on ? 'DATE '.$receipt->paid_on->format('d/m/Y') : null,
    ]);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    @include('partials.head', ['title' => $title])
</head>
<body class="letter-body">
    {{-- Screen-only toolbar --}}
    <div class="letter-toolbar">
        <flux:text>{{ $title }}</flux:text>
        <div class="letter-toolbar-actions">
            <flux:button size="sm" variant="filled" x-data x-on:click="window.close()">Close</flux:button>
            <flux:button size="sm" variant="primary" x-data x-on:click="window.print()">Print</flux:button>
        </div>
    </div>

    <article class="letter receipt-paper">
        @include('letters.partials.receipt-head')

        <div class="receipt-title">
            <h1>OFFICIAL RECEIPT / INVOICE</h1>
            <p>Note : {{ $receipt->printedNote() }}@if ($receipt->country)<br>{{ mb_strtoupper($receipt->country) }}@endif</p>
        </div>

        @if ($receipt->isCancelled())
            <p class="letter-cancelled">CANCELLED on {{ $receipt->cancelled_at->format('d F Y') }}: {{ $receipt->cancel_reason }}</p>
        @endif

        <table class="receipt-to">
            <tr>
                <th>To</th><td>{{ $receipt->received_from }}</td>
                <th>No.</th><td>{{ $receipt->printedNo() }}</td>
            </tr>
            <tr>
                <th>Address</th>
                <td>@foreach (preg_split('/\R/', (string) $receipt->address, -1, PREG_SPLIT_NO_EMPTY) as $addressLine){{ $addressLine }}<br>@endforeach</td>
                <th>Date</th><td>{{ $receipt->received_on->format('d F Y') }}</td>
            </tr>
            {{-- Only for a payer who isn't a CLAB contractor --}}
            @if ($receipt->payer_tin || $receipt->payer_roc)
                <tr>
                    <th>ROC No.</th><td>{{ $receipt->payer_roc }}</td>
                    <th>TIN</th><td>{{ $receipt->payer_tin }}</td>
                </tr>
            @endif
        </table>

        <table class="receipt-rows">
            <thead>
                <tr><th>CHEQUE NO.</th><th>PAYMENT TO</th><th>DESCRIPTION OF PAYMENT</th><th>FCL</th><th>UNIT PRICE (RM)</th><th>TOTAL (RM)</th></tr>
            </thead>
            <tbody>
                @foreach ($receipt->printedRows() as $row)
                    <tr>
                        <td class="is-middle">{{ $row['paid'] }}</td>
                        <td class="is-middle">{{ $row['payee'] }}</td>
                        <td>
                            {{ $row['fees'] }}
                            @if ($row['payee'] === mb_strtoupper(\App\Support\ReceiptFees::PAYEES['others_sst']) && $remarks)
                                <div class="receipt-remarks"><u>Remarks:</u><br>@foreach ($remarks as $remark){{ $remark }}<br>@endforeach</div>
                            @endif
                        </td>
                        <td class="is-middle">{{ $row['workers'] !== null ? number_format($row['workers']) : '' }}</td>
                        <td class="is-end">{{ $row['unit'] !== null ? $rm($row['unit']) : '' }}</td>
                        <td class="is-end">{{ $rm($row['total']) }}</td>
                    </tr>
                @endforeach
                <tr><td></td><td></td><td colspan="2">Service Tax @ {{ $receipt->sstRate() }}%</td><td class="is-end">{{ $rm($receipt->sst) }}</td><td class="is-end">{{ $rm($taxed) }}</td></tr>
                <tr><td></td><td></td><td colspan="3">Service Tax @ 0%</td><td class="is-end">{{ $rm($untaxed) }}</td></tr>
                <tr><td></td><td></td><td colspan="3">Total Before Service Tax (RM)</td><td class="is-end">{{ $rm($receipt->amount) }}</td></tr>
                <tr><td></td><td></td><td colspan="3">Add Service Tax @ {{ $receipt->sstRate() }}%</td><td class="is-end">{{ $rm($receipt->sst) }}</td></tr>
                @if ((float) $receipt->discount)
                    <tr><td></td><td></td><td colspan="3">Less Discount</td><td class="is-end">{{ $rm($receipt->discount) }}</td></tr>
                @endif
                <tr><td></td><td></td><td colspan="3"><strong>Total (RM)</strong></td><td class="is-end"><strong>{{ $rm($receipt->total) }}</strong></td></tr>
                <tr><td class="is-end">Amount in words (RM):</td><td colspan="5">{{ mb_strtoupper(\App\Support\AmountInWords::of($receipt->total)) }} RINGGIT MALAYSIA ONLY</td></tr>
            </tbody>
        </table>

        <div class="receipt-foot">
            <div>
                <p>Recruitment will only be processed upon full payment and documentation.</p>
                <p>This is a Computer Generated Receipt, No Signature Required</p>
            </div>
            <div class="is-end">
                <p>Prepared By</p>
                <p><strong>{{ $receipt->created_by_name }}</strong></p>
            </div>
        </div>
    </article>

    @fluxScripts
    <script>window.addEventListener('load', () => setTimeout(() => window.print(), 300));</script>
</body>
</html>
