{{--
    The question before an application is taken back to its draft (ApprovalRequest::takeBack).
    <x-take-back-text :request="$leave->approvalRequest" :what="'leave '.$leave->reference_no">What it is then, and how it is sent again.</x-take-back-text>
--}}
@props(['request' => null, 'what'])

@php $doneSteps = $request?->steps->filter->isDecided()->pluck('name') ?? collect(); @endphp

<div>
    <flux:heading size="lg">Take back {{ $what }}?</flux:heading>
    <flux:text class="card-header-text">
        {{ $slot }}
        @if ($doneSteps->isNotEmpty())
            It then starts again from the first step, so {{ $doneSteps->join(', ', ' and ') }} {{ $doneSteps->count() === 1 ? 'is' : 'are' }} done again.
        @endif
    </flux:text>
</div>
