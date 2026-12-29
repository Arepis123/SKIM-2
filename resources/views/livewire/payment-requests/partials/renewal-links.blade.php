{{-- The renewals a payment request is for ($renewals): the first two, linked, and how many more; a PLKS FOMEMA one has none yet --}}
@forelse ($renewals->take(2) as $renewal)
    <div wire:key="renewal-{{ $renewal->id }}">
        <flux:link :href="route($renewal instanceof \App\Models\PermitRenewal ? 'renewals.show' : 'outsource-renewals.show', $renewal)" variant="ghost" wire:navigate>{{ $renewal->workorder_no }}</flux:link>
    </div>
@empty
    None yet
@endforelse
@if ($renewals->count() > 2)
    <flux:text size="sm">and {{ $renewals->count() - 2 }} more</flux:text>
@endif
