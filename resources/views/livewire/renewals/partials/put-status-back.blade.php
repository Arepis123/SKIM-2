{{-- Closing a renewal (PLKS or outsource): its workers still Renewal In-Progress go back to the status from before it, if ticked --}}
@php
    [$canGoBack, $unknown] = $renewal->workers->whereNull('outcome')->filter->needsStatusChoice()->partition->canBePutBack();
@endphp
@if ($canGoBack->isNotEmpty())
    <flux:checkbox wire:model="putStatusBack" label="Put each worker's status back"
        :description="($canGoBack->count() === 1 ? $canGoBack->first()->name.' is' : $canGoBack->count().' workers are').' still Renewal In-Progress. Tick to give '.($canGoBack->count() === 1 ? 'them' : 'each').' the status from before this renewal. Otherwise it stays Renewal In-Progress.'" />
@endif
@if ($unknown->isNotEmpty())
    <flux:text size="sm">{{ $unknown->count() === 1 ? $unknown->first()->name.' was' : $unknown->count().' workers were' }} Renewal In-Progress before this renewal, and will stay so: change it in Labour if needed.</flux:text>
@endif
