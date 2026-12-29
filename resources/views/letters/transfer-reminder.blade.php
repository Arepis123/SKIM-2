{{-- Reminder Notice: CLAB confirms the workers were handed over to the receiving contractor, and reminds it of its duties under the law. --}}
@extends('letters.transfer-layout')

@php
    $number = $transfer->letterNumber($transfer->fromContractor);
    $to = mb_strtoupper($transfer->toContractor->name);
@endphp

@section('fit', 'is-long')

@section('body')
    <table class="letter-meta">
        <tr><td>Ref.</td><td>: CLAB\LT\{{ today()->format('y') }}\CLAB{{ $number }}</td></tr>
        <tr><td>Date</td><td>: {{ today()->format('d F Y') }}</td></tr>
    </table>

    @include('letters.partials.transfer-to')

    <p>Dear Sir / Madam,</p>

    <p class="letter-subject">CONFIRMATION AND REMINDER NOTICE: FOREIGN CONSTRUCTION WORKERS</p>

    <p>We refer to the above matter.</p>

    <p>
        Please be informed that on {{ $transfer->completed_at->format('d-m-Y') }} we handed over foreign construction workers
        to your management and supervision. The details of the workers are as follows:
    </p>

    <table class="letter-workers">
        <thead>
            <tr><th>NO.</th><th>NAME</th><th>PASSPORT NO.</th><th>NATIONALITY</th><th>PERMIT EXPIRY DATE</th></tr>
        </thead>
        <tbody>
            @foreach ($transfer->workers as $worker)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ mb_strtoupper($worker->name) }}</td>
                    <td>{{ $worker->passport_no }}</td>
                    <td>{{ mb_strtoupper($worker->nationality) }}</td>
                    <td>{{ $worker->permit_expires_at?->format('d-m-Y') ?? '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <p>
        Accordingly, these workers are now officially under the management and supervision of <strong>{{ $to }}</strong> to carry
        out construction and maintenance projects throughout Peninsular Malaysia.
    </p>

    <p>
        In this regard, you must also comply with the Employees' Social Security Act 1969 (Act 4) and the Employment Act 1955
        (Act 265), which requires private sector employers to give their workers public holidays. Employers must also ensure that
        every foreign construction worker under their supervision holds a Green Card (CIDB), in line with the Construction
        Industry Development Board Act 1994 (Act 520). In addition, you are advised to comply with the Employees' Minimum
        Standards of Housing, Accommodations and Amenities Act 1990 (Act 446). A company that fails to comply may be fined up to
        RM50,000 for each worker.
    </p>

    <div class="letter-close">
        <p>Thank you.</p>

        <p>
            Yours faithfully,<br>
            <strong>CONSTRUCTION LABOUR EXCHANGE CENTRE BERHAD</strong>
        </p>

        <p class="transfer-signatory">
            <strong>
                @if ($operationManager)
                    {{ $operationManager->name }}<br>
                @endif
                General Manager, Operations Sector
            </strong>
        </p>

        <table class="transfer-copies">
            <tr><td>c.c.</td><td>Director, Foreign Workers Division<br>Immigration Department of Malaysia, Putrajaya</td></tr>
            <tr><td></td><td>State Director<br>Construction Industry Development Board Malaysia (CIDB)</td></tr>
            <tr><td></td><td>State Director<br>Department of Labour, Peninsular Malaysia</td></tr>
        </table>

        <p><em>CLAB{{ $number }}/LT/{{ auth()->user()->name }}</em></p>
    </div>
@endsection
