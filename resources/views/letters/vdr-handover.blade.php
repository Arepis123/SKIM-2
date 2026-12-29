{{-- Handover Letter: CLAB hands a VDR batch's workers who arrived over to the contractor; both sides sign. One for each handover date ($workers). Placeholder wording. --}}
@extends('letters.vdr-layout')

@php
    $contractor = $batch->workorder->contractor;
    $on = $workers->first()->handed_over_at;
    $ptm = $batch->workers->filter(fn ($worker) => $worker->is_ptm && ! $worker->ptm_at?->gt($on));
@endphp

@section('date', $on->format('d F Y'))

@section('body')
    <address class="letter-to">
        <strong>{{ $contractor->name }}</strong><br>
        @foreach ($contractor->hqAddressLines() as $line)
            {{ $line }}<br>
        @endforeach
    </address>

    <p class="letter-subject">Handover of foreign construction workers, VDR batch {{ $batch->batch_no }}</p>

    <p>
        Construction Labour Exchange Centre Berhad (CLAB) hands over the {{ $workers->count() === 1 ? 'worker' : $workers->count().' workers' }}
        below to {{ $contractor->name }} ({{ $contractor->clab_id }}) on <strong>{{ $on->format('d F Y') }}</strong>.
        CLAB has applied for their work permits (PLKS), which it hands over once issued.
    </p>

    <table class="letter-workers">
        <thead>
            <tr><th>No.</th><th>Name</th><th>Passport no.</th><th>Nationality</th><th>Entry date</th></tr>
        </thead>
        <tbody>
            @foreach ($workers as $worker)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $worker->name }}</td>
                    <td>{{ $worker->passport_no }}</td>
                    <td>{{ $worker->nationality }}</td>
                    <td>{{ $worker->entry_date?->format('d M Y') ?? '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($ptm->isNotEmpty())
        <p>
            {{ $ptm->pluck('name')->join(', ', ' and ') }} did not turn up (PTM) and {{ $ptm->count() === 1 ? 'is' : 'are' }} not handed over.
        </p>
    @endif

    <p>The Contractor confirms it has received the workers above, and will look after their wages, accommodation and welfare under Malaysian law.</p>

    <div class="letter-signs">
        <div class="letter-sign">
            <p>Handed over by, for CLAB</p>
            <div class="letter-sign-line"></div>
            <p class="letter-muted">Name:<br>Date:</p>
        </div>
        <div class="letter-sign">
            <p>Received by, for the Contractor</p>
            <div class="letter-sign-line"></div>
            <p class="letter-muted">Name:<br>Date:</p>
        </div>
    </div>
@endsection
