<div class="settings-page home-page">
    <flux:heading size="xl" level="1">
        Good {{ now()->hour < 12 ? 'morning' : (now()->hour < 18 ? 'afternoon' : 'evening') }}, {{ str(auth()->user()->name)->before(' ') }}
    </flux:heading>
    <flux:subheading>What would you like to work on today?</flux:subheading>

    <flux:separator variant="subtle" class="settings-divider" />

    <section class="home-section">
        <flux:heading size="lg">Quick access</flux:heading>

        <div class="module-grid">
            @foreach ($modules as $module)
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
