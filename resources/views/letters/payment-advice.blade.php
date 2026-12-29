{{--
    CLAB's Payment Advice, print-ready (A4), from Finance > Payment Advices: the fees to pay, how to pay them (as on CLAB's
    own payment form), and what they come to. On the Official Receipt / Invoice's paper (letters/receipt), but worded for the
    contractor: whose each fee is, not whom it is paid to, as all of it is paid to CLAB.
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

        <div class="advice-to">
            <table class="receipt-to">
                <tr><th>To</th><td>{{ $advice->issued_to }}</td></tr>
                <tr>
                    <th>Address</th>
                    <td>@foreach (preg_split('/\R/', (string) $advice->address, -1, PREG_SPLIT_NO_EMPTY) as $addressLine){{ $addressLine }}<br>@endforeach</td>
                </tr>
                <tr><th>Attn.</th><td>{{ $advice->attention }}</td></tr>
                <tr><th>Tel.</th><td>{{ $advice->phone }}</td></tr>
            </table>
            <table class="receipt-to">
                <tr><th>P.A. No.</th><td>{{ $advice->advice_no }}</td></tr>
                <tr><th>Date</th><td>{{ $advice->issued_on->format('d F Y') }}</td></tr>
                <tr><th>For</th><td>{{ $advice->typeLabel() }}</td></tr>
                @if ($advice->workers_count)
                    <tr><th>Workers</th><td>{{ number_format($advice->workers_count) }}{{ $advice->country ? ' ('.$advice->country.')' : '' }}</td></tr>
                @endif
            </table>
        </div>

        <table class="receipt-rows advice-rows">
            <thead>
                <tr><th>Fees for</th><th>Description</th><th>Workers</th><th>Unit price (RM)</th><th>Total (RM)</th></tr>
            </thead>
            <tbody>
                @foreach ($advice->printedRows() as $group)
                    @foreach ($group['fees'] as $fee)
                        <tr>
                            @if ($loop->first)
                                <td rowspan="{{ count($group['fees']) }}">{{ $group['for'] }}</td>
                            @endif
                            <td>{{ $fee['label'] }}</td>
                            <td class="is-middle">{{ $advice->workers_count ? number_format($advice->workers_count) : '' }}</td>
                            <td class="is-end">{{ $fee['premium'] ? 'Group premium' : ($fee['unit'] !== null ? $rm($fee['unit']) : '') }}</td>
                            <td class="is-end">{{ $rm($fee['total']) }}</td>
                        </tr>
                    @endforeach
                @endforeach
                <tr><td colspan="4">Total before service tax</td><td class="is-end">{{ $rm($advice->amount) }}</td></tr>
                <tr>
                    <td colspan="4">Service tax {{ $advice->sstRate() }}% {{ (float) $advice->sst ? "on CLAB's fees (RM ".$rm($advice->taxedAmount()).')' : '(not charged on these fees)' }}</td>
                    <td class="is-end">{{ $rm($advice->sst) }}</td>
                </tr>
                <tr class="advice-total"><td colspan="4">Total to pay (RM)</td><td class="is-end">{{ $rm($advice->total) }}</td></tr>
                <tr><td colspan="5">Amount in words: {{ \App\Support\AmountInWords::ringgitAndCents($advice->total) }}</td></tr>
            </tbody>
        </table>

        @if ($advice->remarks)
            <div class="receipt-remarks"><u>Remarks:</u><br>@foreach (preg_split('/\R/', $advice->remarks) as $remark){{ $remark }}<br>@endforeach</div>
        @endif

        <div class="advice-pay">
            <div>
                <p><strong>How to pay</strong></p>
                <table class="receipt-to">
                    <tr><th>Amount</th><td><strong>RM {{ $rm($advice->total) }}</strong></td></tr>
                    <tr><th>Bank</th><td>{{ $payTo['bank'] }}</td></tr>
                    <tr><th>Account name</th><td>{{ $payTo['name'] }}</td></tr>
                    <tr><th>Account no.</th><td><strong>{{ $payTo['account'] }}</strong></td></tr>
                    <tr><th>Payment reference</th><td><strong>{{ $advice->advice_no }}</strong></td></tr>
                </table>
            </div>
            <div>
                <p><strong>After you pay</strong></p>
                <p>Please email your proof of payment to <strong>{{ $payTo['email'] }}</strong> once payment has been made.</p>
                <p>An official receipt will be issued upon confirmation of payment and receipt of all required documents.</p>
            </div>
        </div>

        <div class="receipt-foot advice-foot">
            <div>
                <p>This is a computer-generated payment advice. No signature is required.</p>
                <p>This is not an official receipt.</p>
            </div>
            <div class="is-end">
                <p>Prepared by</p>
                <p><strong>{{ $advice->created_by_name }}</strong></p>
            </div>
        </div>
    </article>

    @fluxScripts
    {{-- Opened to look at (view=1), it waits for the Print button --}}
    @unless (request()->boolean('view'))
        <script>window.addEventListener('load', () => setTimeout(() => window.print(), 300));</script>
    @endunless
</body>
</html>
