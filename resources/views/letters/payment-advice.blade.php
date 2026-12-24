{{--
    CLAB's Payment Advice, print-ready (A4), from Finance > Payment Advices: the fees to pay, how to pay them (as on CLAB's
    own payment form), and what they come to. Laid out like the Official Receipt / Invoice (letters/receipt).
--}}
@php
    $title = 'Payment advice '.$advice->advice_no;
    $rm = fn (string $amount) => number_format((float) $amount, 2);
    $payTo = \App\Models\PaymentAdvice::PAY_TO;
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

        <div class="receipt-title is-alone"><h1>PAYMENT ADVICE</h1></div>

        @if ($advice->withdrawn_at)
            <p class="letter-cancelled">WITHDRAWN on {{ $advice->withdrawn_at->format('d F Y') }}: do not pay</p>
        @endif

        <table class="receipt-to">
            <tr>
                <th>To</th><td>{{ $advice->issued_to }}</td>
                <th>P.A. No.</th><td>{{ $advice->advice_no }}</td>
            </tr>
            <tr>
                <th>Address</th>
                <td>@foreach (preg_split('/\R/', (string) $advice->address, -1, PREG_SPLIT_NO_EMPTY) as $addressLine){{ $addressLine }}<br>@endforeach</td>
                <th>Date</th><td>{{ $advice->issued_on->format('d F Y') }}</td>
            </tr>
            <tr>
                <th>Attn.</th><td>{{ $advice->attention }}</td>
                <th>For</th><td>{{ mb_strtoupper($advice->typeLabel()) }}</td>
            </tr>
            <tr>
                <th>Tel.</th><td>{{ $advice->phone }}</td>
                @if ($advice->workers_count)
                    <th>Workers</th><td>{{ number_format($advice->workers_count) }}{{ $advice->country ? ' - '.mb_strtoupper($advice->country) : '' }}</td>
                @else
                    <th></th><td></td>
                @endif
            </tr>
        </table>

        <table class="receipt-rows advice-rows">
            <thead>
                <tr><th>PAYMENT TO</th><th>DESCRIPTION OF PAYMENT</th><th>FCL</th><th>UNIT PRICE (RM)</th><th>TOTAL (RM)</th></tr>
            </thead>
            <tbody>
                @foreach ($advice->printedRows() as $group)
                    @foreach ($group['fees'] as $fee)
                        <tr>
                            @if ($loop->first)
                                <td class="is-middle" rowspan="{{ count($group['fees']) }}">{{ $group['payee'] }}</td>
                            @endif
                            <td>{{ $fee['label'] }}</td>
                            <td class="is-middle">{{ $advice->workers_count ? number_format($advice->workers_count) : '' }}</td>
                            <td class="is-end">{{ $fee['unit'] !== null ? $rm($fee['unit']) : '' }}</td>
                            <td class="is-end">{{ $rm($fee['total']) }}</td>
                        </tr>
                    @endforeach
                @endforeach
                <tr><td colspan="4">Total Before Service Tax (RM)</td><td class="is-end">{{ $rm($advice->amount) }}</td></tr>
                <tr><td colspan="4">Add Service Tax @ {{ $advice->sstRate() }}%{{ (float) $advice->sst ? ' on '.$rm($advice->taxedAmount()) : '' }}</td><td class="is-end">{{ $rm($advice->sst) }}</td></tr>
                <tr><td colspan="4"><strong>Total to Pay (RM)</strong></td><td class="is-end"><strong>{{ $rm($advice->total) }}</strong></td></tr>
                <tr><td colspan="5">Amount in words (RM): {{ mb_strtoupper(\App\Support\AmountInWords::of($advice->total)) }} RINGGIT MALAYSIA ONLY</td></tr>
            </tbody>
        </table>

        @if ($advice->remarks)
            <div class="receipt-remarks"><u>Remarks:</u><br>@foreach (preg_split('/\R/', $advice->remarks) as $remark){{ $remark }}<br>@endforeach</div>
        @endif

        <div class="advice-pay">
            <p><strong>How to pay</strong></p>
            <ol>
                <li>Pay to <strong>{{ $payTo['name'] }}</strong>, {{ $payTo['bank'] }}, account no. <strong>{{ $payTo['account'] }}</strong>.</li>
                <li>Give <strong>{{ $advice->advice_no }}</strong> as the payment reference, and e-mail the bank slip to <strong>{{ $payTo['email'] }}</strong> as soon as you have paid.</li>
                <li>The official receipt is issued once the payment is confirmed and the required documents are received.</li>
            </ol>
        </div>

        <div class="receipt-foot">
            <p>This is a Computer Generated Payment Advice, No Signature Required</p>
            <div class="is-end">
                <p>Prepared By</p>
                <p><strong>{{ $advice->created_by_name }}</strong></p>
            </div>
        </div>
    </article>

    @fluxScripts
    <script>window.addEventListener('load', () => setTimeout(() => window.print(), 300));</script>
</body>
</html>
