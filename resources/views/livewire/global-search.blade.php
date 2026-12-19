{{--
    ⌘K (Ctrl K) search: records, actions and menus, found on the server (Flux's own filtering is off).
    After each update the input is focused again so Flux highlights the first result: Enter opens it.
    A result's link is written with {{ }}: Blade directives such as @js are not run inside a component's attributes.
--}}
<div
    x-data
    x-init="$wire.$hook('commit', ({ succeed }) => succeed(() => $nextTick(() => {
        const input = $el.querySelector('input');
        if (document.activeElement === input) { input.blur(); input.focus(); }
    })))"
>
    <flux:command :filter="false" class="search-command">
        <flux:command.input wire:model.live.debounce.250ms="query" placeholder="Search passport no., company name, CLAB ID, reference..." closable autofocus />

        <div class="search-scroll">
        <flux:command.items>
            @foreach ($groups as $group)
                <div class="search-group" wire:key="group-{{ $group['key'] }}">
                    <flux:text size="sm">{{ $group['heading'] }}</flux:text>
                </div>

                @foreach ($group['items'] as $item)
                    <flux:command.item :icon="$item['icon']" wire:key="item-{{ $item['key'] }}" x-on:click="Livewire.navigate({{ \Illuminate\Support\Js::from($item['url']) }})">
                        <span class="search-result">
                            <span class="search-title">{{ $item['title'] }}</span>
                            @if (! empty($item['meta']))
                                <span class="search-meta">{{ $item['meta'] }}</span>
                            @endif
                        </span>
                        @if (! empty($item['note']))
                            <span class="search-note">{{ $item['note'] }}</span>
                        @endif
                        @if (! empty($item['badge']))
                            <flux:badge size="sm" :color="$item['badge'][1]" inset="top bottom">{{ $item['badge'][0] }}</flux:badge>
                        @endif
                    </flux:command.item>
                @endforeach

                @if ($group['more'])
                    <flux:command.item icon="search" wire:key="more-{{ $group['key'] }}" x-on:click="Livewire.navigate({{ \Illuminate\Support\Js::from($group['more']['url']) }})">
                        <span class="search-more">{{ $group['more']['label'] }}</span>
                    </flux:command.item>
                @endif
            @endforeach
        </flux:command.items>
        </div>
    </flux:command>

</div>
