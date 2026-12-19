{{-- A list's filter by the user's own colour tags (App\Livewire\Concerns\TagsListRows) --}}
<flux:select wire:model.live="tag" variant="listbox" placeholder="Any tag" class="list-tag" clearable>
    @foreach (\App\Models\Tag::COLORS as $key => $name)
        <flux:select.option :value="$key">
            <span class="tag-option"><span class="tag-dot tag-{{ $key }}" aria-hidden="true"></span>{{ $name }}</span>
        </flux:select.option>
    @endforeach
</flux:select>
