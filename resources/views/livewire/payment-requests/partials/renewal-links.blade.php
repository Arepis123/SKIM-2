{{-- The renewals, VDR batches or green card replacements a payment request ($request) is for: the first two, linked, and how many more; a PLKS FOMEMA one has none yet --}}
@php $renewals = $request->renewals(); @endphp
@forelse ($renewals->take(2) as $renewal)
    <div wire:key="renewal-{{ $renewal->id }}">
        <flux:link :href="$request->applicationPage($renewal)" variant="ghost" wire:navigate>{{ \App\Models\PaymentRequest::numberOf($renewal) }}</flux:link>
    </div>
@empty
    None yet
@endforelse
@if ($renewals->count() > 2)
    <flux:text size="sm">and {{ $renewals->count() - 2 }} more</flux:text>
@endif
