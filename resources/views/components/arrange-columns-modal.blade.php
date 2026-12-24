{{-- Edit columns, in a list's gear menu (App\Livewire\Concerns\ArrangesColumns): tick the columns to show, and drag them into order.
     list: the App\Support\Lists\ListDefinition class, whose columns, notes and fixed first column it shows. order: the columns
     being shown, in order ($arranging). Shown on the left: unticking one moves it to More columns, on the right, where ticking
     one adds it to the end. --}}
@props(['list', 'order'])

@php
    $columns = $list::COLUMNS;
    $notes = $list::NOTES;
    $more = array_values(array_diff(array_keys($columns), $order));
@endphp

<flux:modal name="arrange-columns" class="arrange-modal">
    <div class="modal-form">
        <div>
            <flux:heading size="lg">Edit columns</flux:heading>
            <flux:text class="card-header-text">Tick the columns to show and drag them into the order you want. Saved to your account, for this list only.</flux:text>
        </div>

        <flux:checkbox.group wire:model.live="picked" class="arrange-columns">
            <section>
                <flux:heading class="arrange-heading">Shown</flux:heading>
                <div class="arrange-list">
                    <div class="arrange-row is-fixed">
                        <span class="config-handle" aria-hidden="true"><flux:icon.lock variant="micro" /></span>
                        <div>
                            <flux:text variant="strong">{{ $list::FIRST }}</flux:text>
                            <flux:text size="sm">Always first</flux:text>
                        </div>
                    </div>

                    <div wire:sort="moveColumn">
                        @foreach ($order as $key)
                            <div class="arrange-row" wire:key="shown-{{ $key }}" wire:sort:item="{{ $key }}">
                                <span class="config-handle" wire:sort:handle title="Drag to reorder" aria-hidden="true">
                                    <flux:icon.grip-vertical variant="micro" />
                                </span>
                                <flux:checkbox :value="$key" :label="$columns[$key]" :description="$notes[$key] ?? null" />
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>

            <section>
                <flux:heading class="arrange-heading">More columns</flux:heading>
                <div class="arrange-list">
                    @forelse ($more as $key)
                        <div class="arrange-row" wire:key="more-{{ $key }}">
                            <flux:checkbox :value="$key" :label="$columns[$key]" :description="$notes[$key] ?? null" />
                        </div>
                    @empty
                        <div class="arrange-row">
                            <flux:text>Every column is shown.</flux:text>
                        </div>
                    @endforelse
                </div>
            </section>
        </flux:checkbox.group>

        <div class="modal-actions">
            <flux:button variant="filled" wire:click="resetColumns" class="me-auto">Reset to default</flux:button>
            <flux:modal.close>
                <flux:button variant="filled">Cancel</flux:button>
            </flux:modal.close>
            <flux:button variant="primary" wire:click="saveColumns">Save</flux:button>
        </div>
    </div>
</flux:modal>
