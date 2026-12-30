{{-- Record FOMEMA and a new payment request (PicksWorkersByContractor): the renewal workers a card a contractor, each with
     its own tick-all, as staff often do one contractor's workers at a time (the user, 23 Dec 2026).
     $groups: byContractor(); $scope: what the cards are for, so they start afresh when it changes; $live: each tick sent
     at once, for a page that follows the workers ticked; $table: the view of one card, contractor-table unless given;
     $hint: what to say of one contractor's, whose workers start ticked unless given. --}}
@php $table ??= 'livewire.outsource-renewals.partials.contractor-table'; @endphp
<div class="contractor-cards">
    <div>
        <flux:heading>Workers</flux:heading>
        <flux:text class="card-header-text">
            {{ count($groups) > 1 ? count($groups).' contractors: tick a contractor to tick all its workers.' : ($hint ?? 'Untick a worker to leave them for later.') }}
        </flux:text>
        <flux:error name="ticks" class="worker-error" />
    </div>

    @foreach ($groups as $key => $group)
        <flux:card size="sm" class="table-card" wire:key="ticks-{{ $scope }}-{{ $key }}">
            @if ($live ?? false)
                <flux:checkbox.group wire:model.live="ticks.{{ $key }}">
                    @include($table)
                </flux:checkbox.group>
            @else
                <flux:checkbox.group wire:model="ticks.{{ $key }}">
                    @include($table)
                </flux:checkbox.group>
            @endif
        </flux:card>
    @endforeach
</div>
