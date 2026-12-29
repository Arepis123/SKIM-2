{{-- Lampiran A: the workers applied for in a VDR batch, attached to its FWCMS submission. On A4 landscape, for the
    list's eight columns. Placeholder wording. --}}
@extends('letters.vdr-layout')

@section('fit', 'is-landscape')

@php
    $contractor = $batch->workorder->contractor;
    $quota = $batch->workorder->quota;
    $tradeNames = \App\Support\OptionLists::names('work-trades');
@endphp

@section('body')
    <p class="letter-subject">Appendix A (Lampiran A): foreign construction workers applied for</p>

    <table class="letter-workers">
        <tbody>
            <tr>
                <th>Employer</th><td>Construction Labour Exchange Centre Berhad (CLAB), for {{ $contractor->name }}</td>
                <th>Contractor</th><td>{{ $contractor->name }} · {{ $contractor->clab_id }} · CIDB {{ $contractor->cidb_grade }}</td>
            </tr>
            <tr>
                <th>CLAB quota</th><td>{{ $batch->clabQuota?->approval_no ?? 'To be chosen at submission' }}</td>
                <th>Contractor's quota approval</th><td>{{ $quota?->approval_no ?? '—' }}</td>
            </tr>
            <tr>
                <th>Source country</th><td>{{ $batch->country }}</td>
                <th>Workers</th><td>{{ $batch->workers->count() }}</td>
            </tr>
        </tbody>
    </table>

    <table class="letter-workers">
        <thead>
            <tr><th>No.</th><th>Name</th><th>Passport no.</th><th>Gender</th><th>Date of birth</th><th>Trade</th><th>Recruiter</th><th>FWCMS ref.</th></tr>
        </thead>
        <tbody>
            @foreach ($batch->workers as $worker)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $worker->name }}</td>
                    <td>{{ $worker->passport_no }}</td>
                    <td>{{ $worker->biodata?->gender ?? '—' }}</td>
                    <td>{{ $worker->biodata?->date_of_birth?->format('d M Y') ?? '—' }}</td>
                    <td>{{ $tradeNames[$worker->biodata?->trade] ?? $worker->biodata?->trade ?? '—' }}</td>
                    <td>{{ $worker->recruiter?->name ?? '—' }}</td>
                    <td>{{ $worker->fwcms_ref ?? '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="letter-signs">
        <div class="letter-sign">
            <p>Prepared by</p>
            <div class="letter-sign-line"></div>
            <p class="letter-muted">{{ $batch->person_in_charge }}<br>Person in charge, CLAB {{ $batch->branchLabel() }}</p>
        </div>
    </div>
@endsection
