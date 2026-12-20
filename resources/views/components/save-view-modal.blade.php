{{-- Names the search and filters in use as a saved view (App\Livewire\Concerns\SavesViews). Outside the filter bar,
     so it takes no room there. example: a view name that fits the page. --}}
@props(['example'])

<flux:modal name="save-view" class="save-view-modal">
    <form wire:submit="saveView" class="modal-form">
        <div>
            <flux:heading size="lg">Save view</flux:heading>
            <flux:text class="card-header-text">Keep the current search and filters so you can reapply them in one click.</flux:text>
        </div>

        <flux:input wire:model="viewName" label="View name" :placeholder="'e.g. '.$example" autofocus />

        <div class="modal-actions">
            <flux:modal.close>
                <flux:button variant="filled">Cancel</flux:button>
            </flux:modal.close>
            <flux:button type="submit" variant="primary">Save view</flux:button>
        </div>
    </form>
</flux:modal>
