{{-- Settings > Away: the days an approver is away, and who stands in for them. For approvers only --}}
<div>
    @if ($this->steps->isNotEmpty() || $this->periods->isNotEmpty())
        @php $steps = $this->steps; @endphp
        <flux:separator variant="subtle" />

        <section class="settings-section" id="away">
            <div>
                <flux:heading size="lg">Away</flux:heading>
                <flux:subheading>Name who decides your approval steps while you're away. You can still decide them too: the first decision counts.</flux:subheading>
            </div>

            <div class="settings-body">
                @if ($steps->isNotEmpty())
                    <div>
                        <flux:heading>Your approval steps</flux:heading>
                        <ul class="user-steps">
                            @foreach ($steps as $step)
                                <li wire:key="away-step-{{ $step->id }}">{{ $step->flow->label() }}: {{ $step->name }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($this->periods->isNotEmpty())
                    <ul class="away-periods">
                        @foreach ($this->periods as $period)
                            @php $status = $period->status(); @endphp
                            <li class="away-period" wire:key="away-{{ $period->id }}">
                                <div>
                                    <div class="away-period-title">
                                        <flux:heading>{{ $period->stand_in_name }} stands in</flux:heading>
                                        <flux:badge size="sm" :color="$period->statusColor()">{{ $period->statusLabel() }}</flux:badge>
                                    </div>
                                    <flux:text>{{ $period->dates() }} · {{ $period->reason }}</flux:text>
                                    @if ($period->set_by_id !== $period->approver_id || $period->ended_at)
                                        <flux:text size="sm">
                                            {{ implode(' · ', array_filter([
                                                $period->set_by_id !== $period->approver_id ? 'Set by '.$period->set_by_name : null,
                                                $period->ended_at ? $period->statusLabel().' by '.$period->ended_by_name.' on '.$period->ended_at->format('d M Y') : null,
                                            ])) }}
                                        </flux:text>
                                    @endif
                                    @if (in_array($status, ['now', 'upcoming'], true) && $problem = $period->problem())
                                        <span class="config-step-problem">{{ $problem }} Name someone else.</span>
                                    @endif
                                </div>
                                @if ($status === 'now')
                                    <flux:button size="sm" wire:click="end({{ $period->id }})" wire:confirm="End it now? {{ $period->stand_in_name }} can no longer decide your approval steps.">End now</flux:button>
                                @elseif ($status === 'upcoming')
                                    <flux:button size="sm" wire:click="end({{ $period->id }})" wire:confirm="Cancel it? {{ $period->stand_in_name }} won't stand in for you.">Cancel</flux:button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($steps->isNotEmpty())
                    <flux:button wire:click="start">Name a stand-in</flux:button>
                @endif
            </div>
        </section>

        <flux:modal name="away-period" class="w-full max-w-md" wire:close="resetForm">
            <form wire:submit="save" class="modal-form">
                <div>
                    <flux:heading size="lg">Name a stand-in</flux:heading>
                    <flux:text class="card-header-text">On these days they decide what waits at your approval steps, marked as your stand-in. They and Super Admins are told.</flux:text>
                </div>

                @include('livewire.partials.stand-in-fields')

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Save</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif
</div>
