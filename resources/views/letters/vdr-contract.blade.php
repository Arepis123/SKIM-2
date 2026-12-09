{{-- Outsource contract: CLAB places an outsource batch's workers who arrived with the contractor, usually for a year. Placeholder wording. --}}
@extends('letters.vdr-layout')

@php
    $contractor = $batch->workorder->contractor;
    $placed = $batch->workers->where('is_ptm', false);
    $planned = ! $batch->handed_over_at;
@endphp

@section('date', $batch->contract_generated_at->format('d F Y'))

@section('body')
    <p class="letter-subject">Contract {{ $batch->contract_no }} for the placement of outsourced workers</p>

    <p>This contract is made between:</p>

    <ol class="letter-list">
        <li><strong>Construction Labour Exchange Centre Berhad (CLAB)</strong>; and</li>
        <li>
            <strong>{{ $contractor->name }}</strong> (CLAB ID {{ $contractor->clab_id }}@if ($contractor->ssm_no), SSM no. {{ $contractor->ssm_no }}@endif),
            of {{ implode(', ', $contractor->hqAddressLines()) }} (the Contractor).
        </li>
    </ol>

    <p>
        CLAB places the {{ $placed->count() === 1 ? 'worker' : $placed->count().' workers' }} below, newly arrived in Malaysia under VDR batch {{ $batch->batch_no }},
        with the Contractor for a period of {{ $batch->contractPeriodLabel() }}
        from <strong>{{ $batch->contract_starts_at->format('d F Y') }}</strong>
        to <strong>{{ $batch->contract_ends_at->format('d F Y') }}</strong>.
        @if ($planned)
            The dates are planned: the year runs from the handover date.
        @endif
    </p>

    <table class="letter-workers">
        <thead>
            <tr><th>No.</th><th>Name</th><th>Passport no.</th><th>Nationality</th><th>Entry date</th><th>Work permit (PLKS)</th></tr>
        </thead>
        <tbody>
            @foreach ($placed as $worker)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $worker->name }}</td>
                    <td>{{ $worker->passport_no }}</td>
                    <td>{{ $worker->nationality }}</td>
                    <td>{{ $worker->entry_date?->format('d M Y') ?? '—' }}</td>
                    <td>{{ $worker->labourWorker?->permit_no ?? 'Applied for by CLAB' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @include('letters.partials.outsource-contract-terms', ['returnBy' => $batch->contract_ends_at])
@endsection
