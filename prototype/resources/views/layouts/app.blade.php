<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('partials.head')
</head>
<body>
    {{-- Collapsible sidebar (desktop: icon-only rail; mobile: slide-over) --}}
    <flux:sidebar sticky collapsible class="app-sidebar">
        <flux:sidebar.header>
            <flux:sidebar.brand href="{{ route(auth()->user()->homeRoute()) }}" name="Sistem {{ config('app.name') }}" logo="{{ asset('images/clab-icon.png') }}" alt="CLAB" />
            <flux:sidebar.collapse />
        </flux:sidebar.header>

        <flux:sidebar.nav>
            {{-- Main --}}
            <flux:sidebar.group heading="Main" class="sidebar-heading" />

            {{-- Management: Dashboard only. Staff: Home and the modules. Super Admin: everything. --}}
            @can('staff')
                <flux:sidebar.item icon="house" href="{{ route('home') }}" :current="request()->routeIs('home')" wire:navigate>Home</flux:sidebar.item>
            @endcan
            @can('management')
                <flux:sidebar.item icon="chart-column" href="{{ route('dashboard') }}" :current="request()->routeIs('dashboard')" wire:navigate>Dashboard</flux:sidebar.item>
            @endcan
            @can('staff')

                <flux:sidebar.group expandable icon="building" heading="Contractor">
                    <flux:sidebar.item href="{{ route('contractors.index') }}" :current="request()->routeIs('contractors.index')" wire:navigate>All contractors</flux:sidebar.item>
                    <flux:sidebar.item href="{{ route('contractors.change-status') }}" :current="request()->routeIs('contractors.change-status')" wire:navigate>Change Status</flux:sidebar.item>
                </flux:sidebar.group>

                <flux:sidebar.group expandable icon="users" heading="Labour">
                    <flux:sidebar.item href="{{ route('labour.workers') }}" :current="request()->routeIs('labour.workers')" wire:navigate>All labours</flux:sidebar.item>
                    <flux:sidebar.item href="{{ route('labour.change-status') }}" :current="request()->routeIs('labour.change-status')" wire:navigate>Change Status</flux:sidebar.item>
                    <flux:sidebar.item href="{{ route('labour.leave') }}" :current="request()->routeIs('labour.leave')" wire:navigate>Leave application</flux:sidebar.item>
                </flux:sidebar.group>
                <flux:sidebar.item icon="arrow-left-right" href="#">Local Transfer</flux:sidebar.item>
                <flux:sidebar.item icon="id-card-lanyard" href="#">VDR</flux:sidebar.item>
                <flux:sidebar.item icon="id-card" href="#">G1G3</flux:sidebar.item>
                <flux:sidebar.item icon="refresh-cw" href="#">Renewal</flux:sidebar.item>
                <flux:sidebar.item icon="wallet" href="#">Finance</flux:sidebar.item>
            @endcan

            @can('super-admin')
                <flux:sidebar.group heading="Super Admin" class="sidebar-heading" />

                <flux:sidebar.item icon="file-text" href="#">Report</flux:sidebar.item>
                <flux:sidebar.item icon="cog" href="#">Configuration</flux:sidebar.item>
                <flux:sidebar.item icon="clipboard-list" href="#">Activity Logs</flux:sidebar.item>
                <flux:sidebar.item icon="user" href="#">Users</flux:sidebar.item>
            @endcan
        </flux:sidebar.nav>
    </flux:sidebar>

    {{-- Sticky top header --}}
    <flux:header sticky class="app-header">
        <flux:sidebar.toggle class="mobile-only" icon="menu" icon:variant="outline" size="sm" inset="left" />

        {{-- Pro: command palette, opens with ⌘K --}}
        <flux:modal.trigger name="search" shortcut="cmd.k">
            <flux:input as="button" class="header-search" icon="search" icon:variant="outline" placeholder="Search passport, company, CLAB ID..." size="sm" kbd="⌘K" />
        </flux:modal.trigger>

        <flux:spacer />

        <flux:tooltip content="Toggle dark mode">
            <flux:button x-data x-on:click="$flux.dark = ! $flux.dark" icon="moon" icon:variant="outline" variant="subtle" size="sm" aria-label="Toggle dark mode" />
        </flux:tooltip>

        {{-- Unread count, latest notifications; "View all" opens the Notifications page --}}
        <livewire:notification-bell />

        <flux:tooltip content="Help">
            <flux:button icon="circle-question-mark" icon:variant="outline" href="#" variant="subtle" size="sm" aria-label="Help" />
        </flux:tooltip>

        <flux:tooltip content="Settings">
            <flux:button icon="settings" icon:variant="outline" href="{{ route('settings') }}" wire:navigate variant="subtle" size="sm" aria-label="Settings" />
        </flux:tooltip>

        <flux:dropdown position="bottom" align="end">
            <flux:profile icon:variant="outline" circle :avatar="auth()->user()->avatarUrl()" avatar:color="auto" :avatar:color:seed="auth()->user()->email" :initials="auth()->user()->initials()" :name="auth()->user()->name" />

            @php
                // Prototype: these accounts are assumed already signed in on this browser.
                $accounts = \App\Models\User::whereIn('email', config('prototype.linked_accounts'))->orderBy('id')->get();
            @endphp

            <flux:menu>
                <flux:menu.group :heading="auth()->user()->email">
                    <flux:menu.item icon="user" href="{{ route('profile') }}" wire:navigate>Profile</flux:menu.item>
                </flux:menu.group>

                <flux:menu.group heading="Switch account">
                    @foreach ($accounts as $account)
                        @if ($account->is(auth()->user()))
                            <flux:menu.item icon:trailing="check" disabled>
                                <flux:avatar size="xs" circle color="auto" :color:seed="$account->email" :src="$account->avatarUrl()" :name="$account->name" :initials="$account->initials()" class="account-avatar" />
                                {{ $account->name }}
                            </flux:menu.item>
                        @else
                            <form method="POST" action="{{ route('accounts.switch', $account) }}">
                                @csrf
                                <flux:menu.item as="button" type="submit">
                                    <flux:avatar size="xs" circle color="auto" :color:seed="$account->email" :src="$account->avatarUrl()" :name="$account->name" :initials="$account->initials()" class="account-avatar" />
                                    {{ $account->name }}
                                </flux:menu.item>
                            </form>
                        @endif
                    @endforeach
                </flux:menu.group>

                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <flux:menu.item as="button" type="submit" icon="log-out">Sign out</flux:menu.item>
                </form>
            </flux:menu>
        </flux:dropdown>
    </flux:header>

    {{-- ⌘K: contractors, labours, applications, actions and menus --}}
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
