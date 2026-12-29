{{-- The Approval tab of a renewal (PLKS or outsource): Processed, ticked on the page; then its approval, round by
     round, decided in Notifications; then what is recorded for each worker once it is approved.
     before: the steps before Processed, and after: those after the approval, as steps-table rows. --}}
@php
    $waits = $renewal->isDraft();
    $processed = [
        'label' => 'Processed by Operation',
        'status' => match (true) {
            $renewal->processed_at !== null => ['Done', 'green'],
            $waits => ['Waiting', 'amber'],
            default => ['Not yet', 'zinc'],
        },
        'by' => $renewal->processed_by ?? ($waits ? ($this->processors->join(', ', ' or ') ?: 'No one on its list yet') : null),
        'date' => $renewal->processed_at?->format('d M Y, g:i a'),
    ];
@endphp

@include('livewire.renewals.partials.steps-table', [
    'heading' => 'Status',
    'text' => 'Those on its list tick Processed on this page, which sends the renewal for approval.',
    'rows' => [...$before ?? [], $processed],
])

@if ($renewal->approvalRequests->isEmpty() && $waits)
    <flux:card size="sm">
        <flux:heading>Approval</flux:heading>
        <flux:text class="card-header-text">Not sent for approval yet. Once processed, it goes through {{ $this->stepsAhead->join(', then ') }}.</flux:text>
    </flux:card>
@else
    <x-approval-rounds :requests="$renewal->approvalRequests" what="renewal" />
@endif

{{-- None follow once it is rejected for good --}}
@unless (in_array($renewal->status, ['approval_rejected', 'rejected'], true))
    @include('livewire.renewals.partials.steps-table', [
        'heading' => 'After Approval',
        'text' => 'Each worker goes on alone, so a step can be done for some of them first.',
        'rows' => $after,
    ])
@endunless
