{{-- The Tag submenu of a record's actions menu: the colours the user tags it with for themselves (App\Models\Tag), as in
     the Mac's Finder. $model is the Livewire property holding them (a list of Tag::COLORS keys), $tags its value. Each
     tick saves at once; keep-open on each colour keeps the menu open, so several can be ticked in a row. "Remove all
     tags" unticks them all in one go. --}}
@props(['model', 'tags' => []])

<flux:menu.submenu heading="Tag" icon="tag">
    <flux:menu.checkbox.group wire:model.live="{{ $model }}">
        @foreach (\App\Models\Tag::COLORS as $key => $name)
            <flux:menu.checkbox :value="$key" keep-open wire:key="{{ $model }}-{{ $key }}">
                <span class="tag-option"><span class="tag-dot tag-{{ $key }}" aria-hidden="true"></span>{{ $name }}</span>
            </flux:menu.checkbox>
        @endforeach
    </flux:menu.checkbox.group>

    @if ($tags)
        <flux:menu.separator />
        <flux:menu.item icon="x" wire:click="$set('{{ $model }}', [])">Remove all tags</flux:menu.item>
    @endif
</flux:menu.submenu>
