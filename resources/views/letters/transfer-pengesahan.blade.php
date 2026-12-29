{{-- Confirmation Letter (legacy's Surat Pengesahan): CLAB confirms the change of employer to the receiving contractor, from the handover date. --}}
@extends('letters.transfer-layout')

@php
    $from = $transfer->fromContractor;
    $to = mb_strtoupper($transfer->toContractor->name);
@endphp

@section('body')
    <p>Ref: CLAB/LTV/{{ today()->format('y') }}/{{ $transfer->letterNumber($transfer->toContractor) }}<br>Date: {{ today()->format('d F Y') }}</p>

    @include('letters.partials.transfer-to', ['contact' => true])

    <p>Dear Sir / Madam,</p>

    <p class="letter-subject">CONFIRMATION OF CHANGE OF EMPLOYER</p>

    <p>We refer to the above matter.</p>

    <p>For your information, we wish to confirm that the workers listed below have been transferred.</p>

    <p>The company details are as follows:</p>

    <table class="letter-meta">
        <tr><td>Original Company</td><td>: {{ $from->isClab() ? 'CONSTRUCTION LABOUR EXCHANGE CENTRE BERHAD' : mb_strtoupper($from->name) }}</td></tr>
        <tr><td>New Company</td><td>: {{ $to }}</td></tr>
        <tr><td>Effective Date</td><td>: {{ $transfer->completed_at->format('d-m-Y') }}</td></tr>
    </table>

    <table class="letter-workers">
        <thead>
            <tr><th>No.</th><th>Name</th><th>Passport No.</th><th>Permit Expiry Date</th><th>Nationality</th><th>Worker Status</th></tr>
        </thead>
        <tbody>
            @foreach ($transfer->workers as $worker)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ mb_strtoupper($worker->name) }}</td>
                    <td>{{ $worker->passport_no }}</td>
                    <td>{{ $worker->permit_expires_at?->format('d-m-Y') ?? '—' }}</td>
                    <td>{{ mb_strtoupper($worker->nationality) }}</td>
                    <td>{{ mb_strtoupper($worker->substatus) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <p>
        Accordingly, please be informed that these workers are now officially under the management and supervision of
        <em>{{ $to }}</em> to carry out construction projects throughout Peninsular Malaysia.
    </p>

    <div class="letter-close">
        <p>Thank you.</p>

        <p>
            Yours faithfully,<br>
            <strong>CONSTRUCTION LABOUR EXCHANGE CENTRE BERHAD</strong>
        </p>

        <p>
            @if ($ceo)
                {{ mb_strtoupper($ceo->name) }}<br>
            @endif
            Chief Executive Officer
        </p>

        <p><small><em>/{{ auth()->user()->name }}<br>This letter is computer-generated. No signature is required.</em></small></p>
    </div>
@endsection
