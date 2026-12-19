{{-- Asks before the user's own colour comes off every record the list shows (removeTag, App\Livewire\Concerns\TagsListRows).
     Outside the filter bar, so it takes no room there. type: a Tag::TYPES key; tag and total as x-remove-tag-button. --}}
@props(['type', 'tag', 'total'])

@php
    $name = \App\Models\Tag::COLORS[$tag] ?? null;
    $noun = \App\Models\Tag::TYPES[$type]['noun'];
@endphp
<flux:modal name="remove-tag" class="save-view-modal">
    @if ($name && $total)
        <div class="modal-form">
            <div>
                <flux:heading size="lg">Remove {{ $name }} from {{ $total }} {{ str($noun)->plural($total) }}?</flux:heading>
                <flux:text class="card-header-text">
                    Every {{ $noun }} the list shows, on every page. Only your own {{ $name }} tag comes off: your other colours, and other people's tags, stay.
                </flux:text>
            </div>

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" icon="tag" wire:click="removeTag">Remove {{ $name }}</flux:button>
            </div>
        </div>
    @endif
</flux:modal>
