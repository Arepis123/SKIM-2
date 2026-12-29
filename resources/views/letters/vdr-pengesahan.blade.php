{{-- Confirmation Letter: CLAB confirms to Immigration that a VDR batch's workers are placed with the contractor, for their PLKS. One for each handover date ($workers). Placeholder wording. --}}
@extends('letters.vdr-layout')

@php
    $contractor = $batch->workorder->contractor;
    $on = $workers->first()->handed_over_at;
@endphp

@section('date', $on->format('d F Y'))
@section('fit', 'is-one-page')

@section('body')
    <address class="letter-to">
        <strong>The Director</strong><br>
        Immigration Department of Malaysia<br>
        Kompleks Kerajaan Persekutuan Presint 15<br>
        62550 Putrajaya
    </address>

    <p>Dear Sir/Madam,</p>

    <p class="letter-subject">Confirmation of placement of foreign construction workers, VDR batch {{ $batch->batch_no }}</p>

    <p>
        We confirm that the {{ $workers->count() === 1 ? 'worker' : $workers->count().' workers' }} below entered Malaysia
        under CLAB's quota approval {{ $batch->clabQuota?->approval_no ?? '—' }}, are employed through Construction Labour Exchange
        Centre Berhad (CLAB), and were placed with {{ $contractor->name }} ({{ $contractor->clab_id }}, CIDB {{ $contractor->cidb_grade }})
        on {{ $on->format('d F Y') }}. We ask that their work permits (PLKS) be issued.
    </p>

    <table class="letter-workers">
        <thead>
            <tr><th>No.</th><th>Name</th><th>Passport no.</th><th>Nationality</th><th>Entry date</th><th>Visa</th></tr>
        </thead>
        <tbody>
            @foreach ($workers as $worker)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $worker->name }}</td>
                    <td>{{ $worker->passport_no }}</td>
                    <td>{{ $worker->nationality }}</td>
                    <td>{{ $worker->entry_date?->format('d M Y') ?? '—' }}</td>
                    <td>{{ $worker->visaLabel() }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="letter-signs">
        <div class="letter-sign">
            <p>Yours faithfully, for CLAB</p>
            <div class="letter-sign-line"></div>
            <p class="letter-muted">Name:<br>Designation:</p>
        </div>
    </div>
@endsection
