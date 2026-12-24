@php
    $greeting = 'Good '.(now()->hour < 12 ? 'morning' : (now()->hour < 18 ? 'afternoon' : 'evening')).', '.str(auth()->user()->name)->before(' ');
@endphp

@if ($boxes)
    {{-- Settings > Menu: Boxes. A box per module (App\Support\Menu); a group's box opens its pages here. --}}
    {{-- Number keys open the numbered boxes (Configuration > Home > Boxes), as a click would; not while typing, with a modifier (Cmd+1 switches
         browser tabs) or with a dialog open. A placeholder module (no page yet) only shows the press. --}}
    <div
        class="menu-page"
        @unless ($boxes['group'])
            x-data="{
                open(event) {
                    if (! /^[1-9]$/.test(event.key) || event.metaKey || event.ctrlKey || event.altKey || event.repeat) return;
                    if (event.target.closest('input, textarea, select, [contenteditable]') || document.querySelector('dialog[open]')) return;
                    const box = this.$el.querySelector(`[data-shortcut='${event.key}']`);
                    if (! box) return;
                    event.preventDefault();
                    box.parentElement.classList.add('is-pressed');
                    setTimeout(() => box.parentElement.classList.remove('is-pressed'), 160);
                    if (box.hasAttribute('wire:navigate')) Livewire.navigate(box.href);
                },
            }"
            x-on:keydown.window="open($event)"
        @endunless
    >
        @if ($opened = $boxes['group'])
            <x-breadcrumbs :items="[['label' => 'Home', 'href' => route('home')], ['label' => $opened['label']]]" />
        @endif

        {{-- One line: the greeting and the date, and on the right what needs attention today (App\Support\MenuAlerts::summary,
             most urgent first) in a menu, each a link to the list already filtered. The button's dot is the most urgent colour.
             A group's boxes: its name. The photos are on the boxes. --}}
        <div class="menu-intro">
            @if ($opened)
                <div>
                    <flux:heading size="xl" level="1">{{ $opened['label'] }}</flux:heading>
                    <flux:subheading>Choose a page to open.</flux:subheading>
                </div>
            @else
                <div class="menu-greeting">
                    <flux:heading size="xl" level="1">{{ $greeting }}</flux:heading>
                    <flux:text>{{ now()->format('l, j F Y') }}</flux:text>
                </div>

                <div class="menu-summary">
                    @if ($count = count($summary))
                        <flux:dropdown position="bottom" align="end">
                            <flux:button icon:trailing="chevron-down">
                                <span class="summary-chip-dot button-dot" data-color="{{ $summary[0]['color'] }}"></span>
                                {{ $count }} {{ str('thing')->plural($count) }} {{ $count === 1 ? 'needs' : 'need' }} attention
                            </flux:button>

                            <flux:menu>
                                @foreach ($summary as $part)
                                    <flux:menu.item :href="$part['url']" wire:navigate icon:trailing="chevron-right" :title="$part['title']">
                                        <x-slot name="icon"><span class="summary-chip-dot menu-item-dot" data-color="{{ $part['color'] }}"></span></x-slot>
                                        {{ $part['label'] }}
                                    </flux:menu.item>
                                @endforeach
                            </flux:menu>
                        </flux:dropdown>
                    @else
                        <span class="summary-chip">
                            <span class="summary-chip-dot" data-color="green"></span>
                            All clear: nothing needs attention today
                        </span>
                    @endif
                </div>
            @endif
        </div>

        @foreach ($boxes['sections'] as $section)
            {{-- No section names on the boxes (Main, Super Admin): the sections run on as one mosaic; screen readers still hear the name --}}
            <section class="menu-section" aria-label="{{ $section['heading'] }}">
                {{-- A mosaic of photo boxes: wide and narrow (App\Support\Menu::mosaic), each module's photo darkened for its name --}}
                <div class="menu-grid">
                    @foreach ($section['items'] as $item)
                        <div class="menu-tile" data-size="{{ $item['size'] }}">
                            <a
                                href="{{ $item['url'] ?? '#' }}" @if ($item['url']) wire:navigate @endif class="menu-box"
                                @if ($shortcut = $item['shortcut'] ?? null) data-shortcut="{{ $shortcut }}" aria-keyshortcuts="{{ $shortcut }}" @endif
                                @if ($photo = $item['photo']) data-photo style="--box-photo: url('{{ $photo['url'] }}'); --box-focus: {{ $photo['focus'] }}" @endif
                            >
                                <flux:icon :icon="$item['icon']" class="menu-box-icon" />
                                <span class="menu-box-label">{{ $item['label'] }}</span>
                            </a>

                            {{-- A group's pages, and the CEO's Approval requests: what needs attention (App\Support\MenuAlerts), a link to the list already filtered --}}
                            @if ($alert = $alerts[$item['key']] ?? null)
                                <div class="menu-alerts">
                                    <flux:tooltip :content="$alert['title']">
                                        <a href="{{ $alert['url'] }}" wire:navigate class="menu-alert" aria-label="{{ $alert['title'] }}">
                                            <flux:badge variant="solid" :color="$alert['color']" size="sm">{{ $alert['label'] }}</flux:badge>
                                        </a>
                                    </flux:tooltip>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
        @endforeach
    </div>
@else
<div class="settings-page home-page">
    <flux:heading size="xl" level="1">{{ $greeting }}</flux:heading>
    <flux:subheading>What would you like to work on today?</flux:subheading>

    <flux:separator variant="subtle" class="settings-divider" />

    <section class="home-section">
        <flux:heading size="lg">Quick access</flux:heading>

        <div class="module-grid">
            @foreach ($quickLinks as $module)
                <a href="{{ isset($module['route']) ? route($module['route']) : '#' }}" @isset($module['route']) wire:navigate @endisset class="module-link">
                    <flux:card size="sm" class="module-card">
                        <flux:icon :icon="$module['icon']" class="module-icon" />
                        <div>
                            <flux:heading>{{ $module['label'] }}</flux:heading>
                            <flux:text>{{ $module['description'] }}</flux:text>
                        </div>
                    </flux:card>
                </a>
            @endforeach
        </div>
    </section>

    <section class="home-section">
        <flux:heading size="lg">Recent activity</flux:heading>

        <flux:card class="empty-state">
            <flux:icon.clipboard-list class="empty-state-icon" />
            <flux:heading>No recent activity</flux:heading>
            <flux:text>Records you create or update will appear here.</flux:text>
        </flux:card>
    </section>
</div>
@endif
