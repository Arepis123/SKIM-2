<div class="settings-page">
    @if (auth()->user()->usesBoxMenu())
        {{-- No sidebar with the box menu: the way back to Home --}}
        <x-breadcrumbs :items="[['label' => 'Settings']]" />
    @endif

    <flux:heading size="xl" level="1">Settings</flux:heading>

    <flux:separator variant="subtle" class="settings-divider" />

    {{-- Menu (saved to the account). Everyone chooses, Management too: their boxes are the Dashboard and what needs them. --}}
    <section class="settings-section">
        <div>
            <flux:heading size="lg">Menu</flux:heading>
            <flux:subheading>Choose how you move around SKIM. Saved to your account, so it follows you to any device.</flux:subheading>
        </div>

        <flux:radio.group wire:model.live="menuLayout" variant="cards" class="flex-col">
            <flux:radio value="sidebar">
                <div class="menu-choice">
                    <div class="menu-preview" aria-hidden="true">
                        <div class="menu-preview-header"></div>
                        <div class="menu-preview-body">
                            <div class="menu-preview-sidebar"><span></span><span></span><span></span><span></span></div>
                            <div class="menu-preview-lines"><span></span><span></span><span></span></div>
                        </div>
                    </div>
                    <div>
                        <flux:heading>Sidebar</flux:heading>
                        <flux:subheading size="sm">The menu stays on the left of every page.</flux:subheading>
                    </div>
                </div>
                <flux:radio.indicator />
            </flux:radio>

            <flux:radio value="boxes">
                <div class="menu-choice">
                    <div class="menu-preview" aria-hidden="true">
                        <div class="menu-preview-header"></div>
                        <div class="menu-preview-boxes"><span></span><span></span><span></span><span></span><span></span><span></span><span></span></div>
                    </div>
                    <div>
                        <flux:heading>Boxes</flux:heading>
                        <flux:subheading size="sm">No sidebar. Home shows each module as a large box, and the CLAB logo takes you back there.</flux:subheading>
                    </div>
                </div>
                <flux:radio.indicator />
            </flux:radio>
        </flux:radio.group>
    </section>

    {{-- Away, for approvers: who stands in for them (its own separator, as others don't have the section) --}}
    <livewire:settings.away />

    <flux:separator variant="subtle" />

    {{-- Preferences (this device) --}}
    <section class="settings-section">
        <div>
            <flux:heading size="lg">Preferences</flux:heading>
            <flux:subheading>Customise how SKIM looks on this device. Changes apply instantly.</flux:subheading>
        </div>

        <div class="settings-body">
            <flux:field>
                <flux:label>Appearance</flux:label>
                <flux:description>Choose light or dark, or follow your device's setting.</flux:description>
                <flux:radio.group x-data variant="segmented" x-model="$flux.appearance">
                    <flux:radio value="light" icon="sun">Light</flux:radio>
                    <flux:radio value="system" icon="monitor">System</flux:radio>
                    <flux:radio value="dark" icon="moon">Dark</flux:radio>
                </flux:radio.group>
            </flux:field>

            <flux:separator variant="subtle" />

            <flux:field
                x-data="{ size: window.SkimTextSize.get() }"
                x-init="$watch('size', value => window.SkimTextSize.set(value))"
            >
                <flux:label>Text size</flux:label>
                <flux:description>Make text and controls smaller or larger across SKIM.</flux:description>
                <flux:radio.group variant="segmented" x-model="size">
                    <flux:radio value="small">Small</flux:radio>
                    <flux:radio value="default">Default</flux:radio>
                    <flux:radio value="large">Large</flux:radio>
                </flux:radio.group>
            </flux:field>
        </div>
    </section>

    <flux:separator variant="subtle" />

    {{-- Email notifications (saved to the account) --}}
    <section class="settings-section">
        <div>
            <flux:heading size="lg">Email notifications</flux:heading>
            <flux:subheading>Choose which emails you'd like to receive from SKIM.</flux:subheading>
            <flux:text
                size="sm"
                class="saved-indicator"
                x-data="{ shown: false, timer: null }"
                x-on:settings-saved.window="shown = true; clearTimeout(timer); timer = setTimeout(() => shown = false, 2000)"
                x-show="shown"
                x-transition.opacity
                x-cloak
            >Saved</flux:text>
        </div>

        <div class="setting-rows">
            <div class="setting-row">
                <flux:switch
                    wire:model.live="notifications.applications"
                    label="Application updates"
                    description="When the status of an application or submission changes."
                />
            </div>

            <flux:separator variant="subtle" />

            <div class="setting-row">
                <flux:switch
                    wire:model.live="notifications.reminders"
                    label="Reminders"
                    description="Upcoming deadlines, renewals and expiring documents."
                />
            </div>

            <flux:separator variant="subtle" />

            <div class="setting-row">
                <flux:switch
                    wire:model.live="notifications.announcements"
                    label="Announcements"
                    description="News, policy changes and updates from CLAB."
                />
            </div>

            <flux:separator variant="subtle" />

            <div class="setting-row">
                <flux:switch
                    wire:model="notifications.security"
                    label="Security alerts"
                    description="New sign-ins and changes to your account. Always on to keep your account safe."
                    disabled
                />
            </div>
        </div>
    </section>
</div>
