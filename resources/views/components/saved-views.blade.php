{{-- A list page's saved views (App\Livewire\Concerns\SavesViews), in its filter bar beside the Filters button: each
     applies its search and filters in one click; Save view names the ones in use (with <x-save-view-modal />).
     canSave: whether any filter is on. --}}
@props(['views', 'active' => null, 'canSave' => false])

<div class="saved-views">
    @foreach ($views as $view)
        <flux:badge wire:key="view-{{ $view['id'] }}" :color="$active === $view['id'] ? 'teal' : 'zinc'">
            <button type="button" wire:click="applyView('{{ $view['id'] }}')" aria-pressed="{{ $active === $view['id'] ? 'true' : 'false' }}">{{ $view['name'] }}</button>
            <flux:badge.close wire:click="deleteView('{{ $view['id'] }}')" aria-label="Delete view {{ $view['name'] }}" />
        </flux:badge>
    @endforeach

    <flux:modal.trigger name="save-view">
        <flux:button variant="filled" icon="plus" :disabled="! $canSave">Save view</flux:button>
    </flux:modal.trigger>
</div>
