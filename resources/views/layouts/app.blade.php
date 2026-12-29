<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('partials.head')
</head>
<body>
    @php
        // Settings > Menu: Boxes hides the sidebar; Home shows the modules as boxes instead.
        $boxMenu = auth()->user()->usesBoxMenu();
        // Sidebar groups the user closed on this device (resources/js/sidebar-groups.js), kept closed on every page.
        $closedGroups = explode(',', (string) request()->cookie('skim_sidebar_closed'));
        // Search shortcut: ⌘K on Apple keyboards (Mac, iPad, iPhone), Ctrl K on Windows and Linux.
        $appleKeyboard = str_contains((string) request()->userAgent(), 'Mac OS X');
    @endphp

    @unless ($boxMenu)
        {{-- Collapsible sidebar (desktop: icon-only rail; mobile: slide-over). Items: App\Support\Menu --}}
        <flux:sidebar sticky collapsible class="app-sidebar">
            <flux:sidebar.header>
                <flux:sidebar.brand href="{{ route(auth()->user()->homeRoute()) }}" name="Sistem {{ config('app.name') }}" logo="{{ asset('images/clab-icon.png') }}" alt="CLAB" />
                <flux:sidebar.collapse />
            </flux:sidebar.header>

            <flux:sidebar.nav>
                @foreach (\App\Support\Menu::for(auth()->user()) as $section)
                    <flux:sidebar.group :heading="$section['heading']" class="sidebar-heading" />

                    @foreach ($section['items'] as $item)
                        @if ($item['children'])
                            <flux:sidebar.group expandable :expanded="! in_array($item['key'], $closedGroups, true)" :icon="$item['icon']" :heading="$item['label']" :data-menu-group="$item['key']">
                                @foreach ($item['children'] as $child)
                                    <flux:sidebar.item :href="$child['url'] ?? '#'" :current="$child['current']" :wire:navigate="(bool) $child['url']">{{ $child['label'] }}</flux:sidebar.item>
                                @endforeach
                            </flux:sidebar.group>
                        @elseif ($item['key'] === 'approval-requests')
                            {{-- The CEO's, with the requests waiting for them as its badge, kept up to date --}}
                            <livewire:approval-requests-menu-item :current="(bool) $item['current']" />
                        @else
                            <flux:sidebar.item :icon="$item['icon']" :href="$item['url'] ?? '#'" :current="$item['current']" :wire:navigate="(bool) $item['url']">{{ $item['label'] }}</flux:sidebar.item>
                        @endif
                    @endforeach
                @endforeach
            </flux:sidebar.nav>
        </flux:sidebar>
    @endunless

    {{-- Sticky top header. Box menu: a teal header; the logo and the icons take equal sides, so the search sits in the middle.
         On teal, "dark" (on plain wrappers) gives the Flux brand, buttons and profile their light text; the dropdowns stay outside it. --}}
    <flux:header sticky :class="$boxMenu ? 'app-header box-menu-header' : 'app-header'">
        @if ($boxMenu)
            {{-- No sidebar: the logo goes back to the boxes on Home. Phones get the logo alone, so the header fits. --}}
            <div class="header-side dark">
                <flux:brand href="{{ route(auth()->user()->homeRoute()) }}" wire:navigate name="Sistem {{ config('app.name') }}" class="header-brand">
                    <x-slot name="logo"><img src="{{ asset('images/clab-icon.png') }}" alt="CLAB" class="header-logo-image" /></x-slot>
                </flux:brand>
                <a href="{{ route(auth()->user()->homeRoute()) }}" wire:navigate class="header-logo" aria-label="Home">
                    <img src="{{ asset('images/clab-icon.png') }}" alt="CLAB" class="header-logo-image" />
                </a>
            </div>
        @else
            <flux:sidebar.toggle class="mobile-only" icon="menu" icon:variant="outline" size="sm" inset="left" />
        @endif

        {{-- Pro: command palette, opens with ⌘K (Ctrl K on Windows) --}}
        <flux:modal.trigger name="search" :shortcut="$appleKeyboard ? 'cmd.k' : 'ctrl.k'">
            <flux:input as="button" class="header-search" icon="search" icon:variant="outline" placeholder="Search passport, company, CLAB ID..." size="sm" :kbd="$appleKeyboard ? '⌘K' : 'Ctrl K'" />
        </flux:modal.trigger>

        @unless ($boxMenu)
            <flux:spacer />
        @endunless

        <div class="header-actions">
            <div @class(['header-group', 'dark' => $boxMenu])>
                <flux:tooltip content="Toggle dark mode">
                    <flux:button x-data x-on:click="$flux.dark = ! $flux.dark" icon="moon" icon:variant="outline" :variant="$boxMenu ? 'ghost' : 'subtle'" size="sm" aria-label="Toggle dark mode" />
                </flux:tooltip>
            </div>

            {{-- Unread count, latest notifications; "View all" opens the Notifications page. The CEO have Approval requests in the menu instead. --}}
            @unless (auth()->user()->isCeo())
                <livewire:notification-bell />
            @endunless

            <div @class(['header-group', 'dark' => $boxMenu])>
                <flux:tooltip content="Help">
                    <flux:button icon="circle-question-mark" icon:variant="outline" href="#" :variant="$boxMenu ? 'ghost' : 'subtle'" size="sm" aria-label="Help" />
                </flux:tooltip>

                <flux:tooltip content="Settings">
                    <flux:button icon="settings" icon:variant="outline" href="{{ route('settings') }}" wire:navigate :variant="$boxMenu ? 'ghost' : 'subtle'" size="sm" aria-label="Settings" />
                </flux:tooltip>
            </div>

            <flux:dropdown position="bottom" align="end">
                <div @class(['header-group', 'dark' => $boxMenu])>
                    <flux:profile icon:variant="outline" circle :avatar="auth()->user()->avatarUrl()" avatar:color="auto" :avatar:color:seed="auth()->user()->email" :initials="auth()->user()->initials()" :name="auth()->user()->name" />
                </div>

                @php
                    $other = \App\Support\SignedInAccounts::other();
                    $demoAccounts = \App\Support\SignedInAccounts::demoAccounts()->reject(fn ($account) => $account->is($other));
                @endphp

                <flux:menu>
                    <flux:menu.group :heading="auth()->user()->email">
                        <flux:menu.item icon="user" href="{{ route('profile') }}" wire:navigate>Profile</flux:menu.item>
                    </flux:menu.group>

                    {{-- At most two accounts on one browser, each signed in with its own password --}}
                    <flux:menu.group heading="Switch account">
                        @if ($other)
                            <flux:menu.item icon:trailing="check" disabled>
                                <x-account-label :account="auth()->user()" />
                            </flux:menu.item>
                            <form method="POST" action="{{ route('accounts.switch', $other) }}">
                                @csrf
                                <flux:menu.item as="button" type="submit">
                                    <x-account-label :account="$other" />
                                </flux:menu.item>
                            </form>
                        @else
                            <flux:menu.item icon="user-plus" href="{{ route('accounts.add') }}">Sign in to another account</flux:menu.item>
                        @endif
                    </flux:menu.group>

                    {{-- Test copies only: no password asked (config/prototype.php) --}}
                    @if ($demoAccounts->isNotEmpty())
                        <flux:menu.group heading="Demo accounts">
                            @foreach ($demoAccounts as $account)
                                <form method="POST" action="{{ route('accounts.switch', $account) }}">
                                    @csrf
                                    <flux:menu.item as="button" type="submit">
                                        <x-account-label :account="$account" />
                                    </flux:menu.item>
                                </form>
                            @endforeach
                        </flux:menu.group>
                    @endif

                    @if ($other)
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <input type="hidden" name="only" value="{{ auth()->id() }}">
                            <flux:menu.item as="button" type="submit" icon="log-out">Sign out of {{ auth()->user()->name }}</flux:menu.item>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <flux:menu.item as="button" type="submit" icon="log-out">{{ $other ? 'Sign out of both accounts' : 'Sign out' }}</flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </div>
    </flux:header>

    {{-- ⌘K / Ctrl K: contractors, labours, applications, actions and menus --}}
    <flux:modal name="search" variant="bare" class="search-modal">
        <livewire:global-search />
    </flux:modal>

    <flux:main class="app-main">
        {{ $slot }}
    </flux:main>

    {{-- Pro: toast notifications (Flux::toast()) --}}
    <flux:toast />

    @livewireScripts
    @fluxScripts
</body>
</html>
