{{-- Outsource contract: CLAB places an outsource batch's workers who arrived with the contractor, usually for a year. One for each period, planned or final ($workers). Placeholder wording. --}}
@extends('letters.vdr-layout')

@php
    $contractor = $batch->workorder->contractor;
    $first = $workers->first();
    $endsAt = $first->contractEndsAt();
@endphp

{{-- They can be generated on different days: the last one's, when all of them had arrived --}}
@section('date', $workers->max('contract_generated_at')->format('d F Y'))

@section('body')
    <p class="letter-subject">Contract for the placement of outsourced workers</p>

    <p>This contract is made between:</p>

    <ol class="letter-list">
        <li><strong>Construction Labour Exchange Centre Berhad (CLAB)</strong>; and</li>
        <li>
            <strong>{{ $contractor->name }}</strong> (CLAB ID {{ $contractor->clab_id }}@if ($contractor->ssm_no), SSM no. {{ $contractor->ssm_no }}@endif),
            of {{ implode(', ', $contractor->hqAddressLines()) }} (the Contractor).
        </li>
    </ol>

    <p>
        CLAB places the {{ $workers->count() === 1 ? 'worker' : $workers->count().' workers' }} below, newly arrived in Malaysia under VDR batch {{ $batch->batch_no }},
        with the Contractor for a period of {{ \App\Support\OutsourceContract::periodLabel($first->contract_months) }}
        from <strong>{{ $first->contract_starts_at->format('d F Y') }}</strong>
        to <strong>{{ $endsAt->format('d F Y') }}</strong>.
        @unless ($first->handed_over_at)
            The dates are planned: the contract runs from the handover date.
        @endunless
    </p>

    <table class="letter-workers">
        <thead>
            <tr><th>No.</th><th>Name</th><th>Passport no.</th><th>Nationality</th><th>Entry date</th><th>Work permit (PLKS)</th></tr>
        </thead>
        <tbody>
            @foreach ($workers as $worker)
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

    @include('letters.partials.outsource-contract-terms', ['returnBy' => $endsAt])
@endsection
