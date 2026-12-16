{{-- "Done" next to an application's stage once it is marked as done (CanBeMarkedDone). <x-done-badge :record="$renewal" inset="top bottom" /> --}}
@props(['record', 'inset' => null])

@if ($record->isDone())
    <flux:badge size="sm" color="green" icon="lock" :inset="$inset">Done</flux:badge>
@endif
