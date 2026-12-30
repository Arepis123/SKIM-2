{{-- Home with the sidebar: the user's own work first, then their modules' figures. Settings > Menu: Boxes has home-boxes instead. --}}
<div class="home-page">
    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">{{ $greeting }}</flux:heading>
            <flux:subheading>{{ now()->format('l, j F Y') }}</flux:subheading>
        </div>

        @if ($actions)
            <flux:dropdown position="bottom" align="end">
                <flux:button variant="primary" icon:trailing="chevron-down">New</flux:button>

                <flux:menu>
                    @foreach ($actions as $action)
                        <flux:menu.item :icon="$action['icon']" :href="$action['url']" wire:navigate>{{ ucfirst($action['label']) }}</flux:menu.item>
                    @endforeach
                </flux:menu>
            </flux:dropdown>
        @endif
    </div>

    <div class="home-columns">
        <div class="home-column">
            <flux:card size="sm">
                <div class="card-header">
                    <flux:heading level="2">Waiting for you</flux:heading>
                    @if ($waiting['total'])
                        <flux:badge size="sm" color="amber">{{ $waiting['total'] }}</flux:badge>
                    @endif
                </div>

                @if ($waiting['items'])
                    <div class="due-list home-list">
                        @foreach ($waiting['items'] as $item)
                            <x-home-item :item="$item" wire:key="waiting-{{ $item['key'] }}" />
                        @endforeach
                    </div>

                    @if ($waiting['total'] > \App\Livewire\Home::WAITING_SHOWN)
                        <div class="home-more">
                            <flux:button variant="filled" size="sm" wire:click="toggleAllWaiting">{{ $allWaiting ? 'Show fewer' : "View all {$waiting['total']}" }}</flux:button>
                        </div>
                    @endif
                @else
                    <div class="empty-state">
                        <flux:icon.circle-check class="empty-state-icon" />
                        <flux:heading>Nothing is waiting for you</flux:heading>
                        <flux:text>What you need to approve, process, pay or correct is listed here.</flux:text>
                    </div>
                @endif
            </flux:card>

            @if ($sent['items'])
                <flux:card size="sm">
                    <flux:heading level="2">My requests</flux:heading>
                    <flux:text class="card-header-text">What you sent for approval, and where each one waits.</flux:text>

                    <div class="due-list home-list">
                        @foreach ($sent['items'] as $item)
                            <x-home-item :item="$item" wire:key="sent-{{ $item['key'] }}" />
                        @endforeach
                    </div>

                    @if ($sent['total'] > count($sent['items']))
                        <div class="home-more">
                            <flux:button variant="filled" size="sm" :href="route('notifications', ['tab' => 'approvals', 'status' => ''])" wire:navigate>View all {{ $sent['total'] }}</flux:button>
                        </div>
                    @endif
                </flux:card>
            @endif
        </div>

        @if ($figures || $recent->isNotEmpty())
            <div class="home-column">
                @if ($figures)
                    <flux:card size="sm">
                        <flux:heading level="2">In your modules</flux:heading>

                        <div class="due-list home-list">
                            @foreach ($figures as $figure)
                                <a href="{{ $figure['url'] }}" wire:navigate class="due-row home-figure" wire:key="figure-{{ $loop->index }}">
                                    <span class="summary-chip-dot" data-color="{{ $figure['color'] }}"></span>
                                    <div class="due-row-text">
                                        <flux:text variant="strong">{{ $figure['label'] }}</flux:text>
                                        <flux:text size="sm">{{ $figure['title'] }}</flux:text>
                                    </div>
                                </a>
                            @endforeach
                        </div>
                    </flux:card>
                @endif

                @if ($recent->isNotEmpty())
                    <flux:card size="sm">
                        <flux:heading level="2">Recently opened</flux:heading>

                        <div class="due-list home-list">
                            @foreach ($recent as $record)
                                @php $isWorker = $record instanceof \App\Models\Worker; @endphp
                                <a href="{{ $isWorker ? route('labour.workers.show', $record) : route('contractors.show', $record) }}" wire:navigate class="due-row home-item" wire:key="recent-{{ $isWorker ? 'worker' : 'contractor' }}-{{ $record->id }}">
                                    <div class="notification-icon">
                                        <flux:icon :name="$isWorker ? 'user' : 'building'" variant="micro" />
                                    </div>
                                    <div class="due-row-text">
                                        <flux:text variant="strong" class="truncate">{{ $record->name }}</flux:text>
                                        <flux:text size="sm" class="truncate">{{ implode(' · ', array_filter($isWorker ? [$record->passport_no, $record->contractor?->name] : [$record->clab_id, $record->state])) }}</flux:text>
                                    </div>
                                </a>
                            @endforeach
                        </div>
                    </flux:card>
                @endif
            </div>
        @endif
    </div>
</div>
