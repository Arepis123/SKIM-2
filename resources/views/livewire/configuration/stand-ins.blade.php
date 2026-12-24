{{-- Configuration > Approvals > Stand-Ins: the periods approvers are away, and who stands in for each --}}

<div class="config-section">
    <div class="config-section-header">
        <div>
            <flux:heading size="lg">Stand-Ins</flux:heading>
            <flux:text>
                Who decides for an approver who is away. On those days both can decide, the first decision counts, and the stand-in's is marked.
                Approvers set their own in Settings > Away. Periods are kept for good.
            </flux:text>
        </div>

        <flux:button variant="primary" wire:click="start">Add stand-in</flux:button>
    </div>

    <section class="config-flow">
        <flux:heading size="md" level="3">Now and Upcoming</flux:heading>
        <flux:card class="table-card">
            <flux:table bleed>
                <flux:table.columns>
                    <flux:table.column>Approver</flux:table.column>
                    <flux:table.column>Stand-in</flux:table.column>
                    <flux:table.column>Dates</flux:table.column>
                    <flux:table.column>Status</flux:table.column>
                    <flux:table.column align="end"><span class="sr-only">Actions</span></flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @forelse ($this->open as $period)
                        @php $now = $period->status() === 'now'; @endphp
                        <flux:table.row :key="'open-'.$period->id">
                            <flux:table.cell variant="strong">{{ $period->approver_name }}</flux:table.cell>
                            <flux:table.cell>
                                {{ $period->stand_in_name }}
                                @if ($problem = $period->problem())
                                    <span class="config-step-problem">{{ $problem }}</span>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell class="cell-wrap">
                                {{ $period->dates() }}
                                <flux:text size="sm">{{ $period->reason }} · Set by {{ $period->set_by_name }}</flux:text>
                            </flux:table.cell>
                            <flux:table.cell><flux:badge size="sm" :color="$period->statusColor()" inset="top bottom">{{ $period->statusLabel() }}</flux:badge></flux:table.cell>
                            <flux:table.cell align="end">
                                <flux:button size="sm" inset="top bottom" wire:click="end({{ $period->id }})"
                                    wire:confirm="{{ $now ? 'End' : 'Cancel' }} it? {{ $period->stand_in_name }} {{ $now ? 'can no longer decide' : 'won\'t decide' }} for {{ $period->approver_name }}.">{{ $now ? 'End now' : 'Cancel' }}</flux:button>
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="5">
                                <div class="table-empty">
                                    <flux:heading>No stand-ins now</flux:heading>
                                    <flux:text>Each approver decides their own steps.</flux:text>
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </flux:card>
    </section>

    @if ($this->past->total())
        <section class="config-flow">
            <flux:heading size="md" level="3">Past</flux:heading>
            <flux:card class="table-card">
                <flux:table :paginate="$this->past" bleed>
                    <flux:table.columns>
                        <flux:table.column>Approver</flux:table.column>
                        <flux:table.column>Stand-in</flux:table.column>
                        <flux:table.column>Dates</flux:table.column>
                        <flux:table.column>Status</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($this->past as $period)
                            <flux:table.row :key="'past-'.$period->id">
                                <flux:table.cell variant="strong">{{ $period->approver_name }}</flux:table.cell>
                                <flux:table.cell>{{ $period->stand_in_name }}</flux:table.cell>
                                <flux:table.cell class="cell-wrap">
                                    {{ $period->dates() }}
                                    <flux:text size="sm">{{ $period->reason }} · Set by {{ $period->set_by_name }}</flux:text>
                                </flux:table.cell>
                                <flux:table.cell class="cell-wrap">
                                    <flux:badge size="sm" :color="$period->statusColor()" :inset="$period->ended_at ? null : 'top bottom'">{{ $period->statusLabel() }}</flux:badge>
                                    @if ($period->ended_at)
                                        <flux:text size="sm">{{ $period->ended_at->format('d M Y') }}, by {{ $period->ended_by_name }}</flux:text>
                                    @endif
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </flux:card>
        </section>
    @endif

    <flux:modal name="stand-in" class="w-full max-w-md" wire:close="resetForm">
        <form wire:submit="save" class="modal-form">
            <div>
                <flux:heading size="lg">Add stand-in</flux:heading>
                <flux:text class="card-header-text">On these days they decide what waits at the approver's steps, marked as their stand-in. Both are told.</flux:text>
            </div>

            <flux:select wire:model.live="approver" label="Approver away" placeholder="Pick who is away">
                @foreach ($this->approvers as $user)
                    <flux:select.option :value="$user->id" wire:key="approver-{{ $user->id }}">{{ $user->name }}</flux:select.option>
                @endforeach
            </flux:select>

            @if ($approver !== '')
                @include('livewire.partials.stand-in-fields')
            @endif

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Add</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
