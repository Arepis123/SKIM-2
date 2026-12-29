{{-- Super Admin > Configuration: the sections by area on the left, the one open on the right --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Configuration', 'href' => route('configuration')],
        ['label' => $this->sectionLabel()],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Configuration</flux:heading>
            <flux:subheading>What SKIM offers staff, kept by Super Admin. A change applies at once, for everyone.</flux:subheading>
        </div>
    </div>

    <div class="config-layout">
        <nav class="config-nav" aria-label="Configuration sections">
            <flux:navlist>
                @foreach ($this->areas as $area => $sections)
                    <flux:navlist.group :heading="$area" class="config-nav-group">
                        @foreach ($sections as $key => $label)
                            <flux:navlist.item :href="route('configuration', $key)" :current="$section === $key" wire:navigate>{{ $label }}</flux:navlist.item>
                        @endforeach
                    </flux:navlist.group>
                @endforeach
            </flux:navlist>
        </nav>

        <div class="config-body">
            @if ($section === 'clab-systems')
                <livewire:configuration.clab-systems />
            @elseif ($section === 'sign-in-form')
                <livewire:configuration.sign-in-form />
            @elseif ($section === 'two-step')
                <livewire:configuration.two-step-sign-in />
            @elseif ($section === 'home-boxes')
                <livewire:configuration.home-boxes />
            @elseif ($section === 'approval-steps')
                <livewire:configuration.approval-steps />
            @elseif ($section === 'stand-ins')
                <livewire:configuration.stand-ins />
            @elseif ($section === 'status-lists')
                <livewire:configuration.status-lists />
            @elseif ($section === 'cancel-permit-fees')
                <livewire:configuration.cancel-permit-fees />
            @elseif ($section === 'recruiters')
                <livewire:configuration.recruiters />
            @elseif ($section === 'fomema-fees')
                <livewire:configuration.fomema-fees />
            @elseif ($section === 'green-card-fee')
                <livewire:configuration.green-card-fee />
            @elseif ($section === 'receipt-fees')
                <livewire:configuration.receipt-fees />
            @elseif ($section === 'country-fees')
                <livewire:configuration.country-fees />
            @else
                <livewire:configuration.option-list :list="$section" :key="$section" />
            @endif
        </div>
    </div>
</div>
