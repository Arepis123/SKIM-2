{{-- Handover Letter: the passports are ready, and the contractor signs for them when they collect them. --}}
@extends('letters.transfer-layout')

@php $number = $transfer->letterNumber($transfer->fromContractor); @endphp

@section('body')
    <p>Ref: CLAB/LTV/{{ today()->format('y') }}/{{ $number }}<br>Date: {{ today()->format('d F Y') }}</p>

    @include('letters.partials.transfer-to', ['contact' => true])

    <p>Dear Sir / Madam,</p>

    <p class="letter-subject">HANDOVER OF ORIGINAL PASSPORTS</p>

    <p>We are pleased to inform you that the passports of the foreign construction workers below are ready for collection. The details of the workers are:</p>

    <table class="letter-workers">
        <thead>
            <tr><th>No.</th><th>Name</th><th>Passport No.</th></tr>
        </thead>
        <tbody>
            @foreach ($transfer->workers as $worker)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ mb_strtoupper($worker->name) }}</td>
                    <td>{{ $worker->passport_no }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="letter-close">
        <p>Kindly make the necessary arrangements to collect the passports from our office.</p>

        <p>Thank you.</p>

        <p>
            Yours faithfully,<br>
            <strong>CONSTRUCTION LABOUR EXCHANGE CENTRE BERHAD</strong><br>
            <small><em>This letter is computer-generated. No signature is required.</em></small>
        </p>

        <div class="transfer-receipt">
            <p><strong>Acknowledgement of Receipt</strong></p>
            <p>I hereby acknowledge receipt of the above passports.</p>
            <table>
                @foreach (['Name', 'Identity Card No.', 'Designation', 'Date', 'Signature', 'Mobile No.'] as $field)
                    <tr><th>{{ $field }}</th><td>:</td><td></td></tr>
                @endforeach
            </table>
        </div>

        <p>CLAB{{ $number }}/LT/{{ auth()->user()->name }}</p>
    </div>
@endsection
