{{-- Configuration > Approvals > Status Lists: who may tick each status with a list (App\Support\StatusLists) --}}
@php
    $members = $this->members;
    $candidates = $this->candidates;
@endphp

<div class="config-section">
    <div class="config-section-header">
        <div>
            <flux:heading size="lg">Status Lists</flux:heading>
            <flux:text>
                Who may tick each of these statuses. Someone on a list ticks it while they may change its module (not view only).
                Super Admins can always tick them. Anyone else who may change the module ticks the other statuses.
            </flux:text>
        </div>
    </div>

    @foreach (collect(\App\Support\StatusLists::LISTS)->groupBy('record', true) as $record => $lists)
        <section class="config-flow" wire:key="record-{{ Str::slug($record) }}">
            <flux:heading size="md" level="3">{{ $record }}</flux:heading>

            @foreach ($lists as $key => $list)
                <flux:card class="config-list-card" wire:key="list-{{ $key }}">
                    <div>
                        <flux:heading>{{ $list['label'] }}</flux:heading>
                        <flux:text>{{ $list['does'] }}</flux:text>
                    </div>

                    @if ($members[$key]->isEmpty())
                        <flux:text class="config-list-empty">No one yet: only Super Admins can tick it.</flux:text>
                    @else
                        <ul class="config-list-members">
                            @foreach ($members[$key] as $member)
                                @php
                                    $user = $member->user;
                                    $problem = match (true) {
                                        $user->isDeactivated() => 'Deactivated',
                                        $user->accessHasEnded() => 'Access ended',
                                        ! $user->canOpen($list['module']) => 'No longer opens '.\App\Models\User::MODULES[$list['module']],
                                        ! $user->canEdit($list['module']) => 'View only in '.\App\Models\User::MODULES[$list['module']],
                                        default => null,
                                    };
                                @endphp
                                <li class="config-list-member" wire:key="member-{{ $key }}-{{ $user->id }}">
                                    <span>
                                        {{ $user->name }}
                                        @if ($problem)
                                            <span class="config-step-problem">{{ $problem }}: can't tick it now</span>
                                        @endif
                                    </span>
                                    <flux:button variant="ghost" size="sm" icon="x-mark" inset="top bottom" wire:click="remove('{{ $key }}', {{ $user->id }})"
                                        :aria-label="'Take '.$user->name.' off the '.$list['label'].' list'" />
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    @if ($candidates[$key]->isNotEmpty())
                        <form wire:submit="add('{{ $key }}')" class="config-add">
                            <flux:select wire:model="adding.{{ $key }}" placeholder="Add someone who may change {{ \App\Models\User::MODULES[$list['module']] }}" :aria-label="'Add to the '.$list['label'].' list'">
                                @foreach ($candidates[$key] as $candidate)
                                    <flux:select.option :value="$candidate->id">{{ $candidate->name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:button type="submit" variant="filled">Add</flux:button>
                        </form>
                        <flux:error name="adding.{{ $key }}" />
                    @endif
                </flux:card>
            @endforeach
        </section>
    @endforeach
</div>
