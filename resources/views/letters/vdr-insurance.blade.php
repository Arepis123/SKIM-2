{{-- Insurance Purchase: the cover CLAB buys for a VDR batch's workers once their visa is approved: a letter for each day visas were printed on ($workers). Placeholder wording. --}}
@extends('letters.vdr-layout')

@php
    $contractor = $batch->workorder->contractor;
    $approvedOn = $workers->first()->visaPrintedAt()->format('d F Y');
@endphp

@section('date', $approvedOn)

@section('body')
    <address class="letter-to">
        <strong>The Manager</strong><br>
        Foreign Worker Insurance Unit<br>
        Panel insurer of CLAB
    </address>

    <p>Dear Sir/Madam,</p>

    <p class="letter-subject">Insurance purchase for {{ $workers->count() }} new foreign {{ str('worker')->plural($workers->count()) }}, VDR batch {{ $batch->batch_no }}</p>

    <p>
        Please issue the cover below for the foreign construction workers whose visa was approved on {{ $approvedOn }}. They
        are employed through Construction Labour Exchange Centre Berhad (CLAB) and will be placed with {{ $contractor->name }} ({{ $contractor->clab_id }}).
    </p>

    <ol class="letter-list">
        <li>Hospitalisation and surgical insurance (SPIKPA), for 12 months from the date of arrival.</li>
        <li>The insurance guarantee for each worker, for as long as they work in Malaysia under this approval.</li>
    </ol>

    <table class="letter-workers">
        <thead>
            <tr><th>No.</th><th>Name</th><th>Passport no.</th><th>Nationality</th><th>Visa</th></tr>
        </thead>
        <tbody>
            @foreach ($workers as $worker)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $worker->name }}</td>
                    <td>{{ $worker->passport_no }}</td>
                    <td>{{ $worker->nationality }}</td>
                    <td>{{ $worker->visaLabel() }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <p>The premium is charged to {{ $contractor->name }} under official receipt {{ $batch->receipt_no ?? '—' }}.</p>

    <div class="letter-signs">
        <div class="letter-sign">
            <p>Yours faithfully, for CLAB</p>
            <div class="letter-sign-line"></div>
            <p class="letter-muted">{{ $batch->attending_officer ?? $batch->person_in_charge }}<br>CLAB {{ $batch->branchLabel() }}</p>
        </div>
    </div>
@endsection
