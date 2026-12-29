{{-- Configuration > Approvals > Approval Steps: each kind of application's approval steps and the approver of each --}}

<div class="config-section">
    <div class="config-section-header">
        <div>
            <flux:heading size="lg">Approval Steps</flux:heading>
            <flux:text>
                Each kind of application that needs approval, with its steps in order and the one user who approves each.
                Approvers decide in their notifications. An approver needs to open the module, viewing it only is enough; the CEO needs none.
                While one is away, whoever stands in for them can decide too. Super Admins can decide any step.
            </flux:text>
        </div>
    </div>

    @foreach ($this->flows as $flow)
        @php $count = $flow->steps->count(); @endphp
        <section class="config-flow" wire:key="flow-{{ $flow->id }}">
            <div class="config-flow-header">
                <div>
                    <flux:heading size="md" level="3">{{ $flow->label() }}</flux:heading>
                    <flux:text>{{ $flow->location() }}</flux:text>
                </div>
                <div class="config-flow-actions">
                    <flux:switch wire:model.live="rejects.{{ $flow->id }}" label="Approvers may reject" align="left" />
                    <flux:button size="sm" wire:click="startAdd({{ $flow->id }})">Add step</flux:button>
                </div>
            </div>

            <flux:card class="table-card">
                <flux:table bleed>
                    <flux:table.columns>
                        <flux:table.column>Step</flux:table.column>
                        <flux:table.column>Approver</flux:table.column>
                        <flux:table.column align="end"><span class="sr-only">Actions</span></flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($flow->steps as $i => $step)
                            <flux:table.row :key="$step->id">
                                <flux:table.cell variant="strong">
                                    <span class="config-step-no">{{ $loop->iteration }}</span>{{ $step->name }}
                                </flux:table.cell>
                                <flux:table.cell>
                                    @if ($step->approver)
                                        {{ $step->approver->name }}
                                        @php $standIn = $step->standIn(); @endphp
                                        @if ($standIn)
                                            <flux:text size="sm">Away until {{ $step->approver->awayNow->ends_on->format('d M Y') }}: {{ $standIn->name }} stands in</flux:text>
                                        @endif
                                        @if ($problem = $step->approverProblem())
                                            <span class="config-step-problem">{{ $problem }} Only {{ $standIn ? 'their stand-in and ' : '' }}Super Admins can decide it until you pick someone else.</span>
                                        @endif
                                    @else
                                        <span class="config-step-problem">No one picked yet: only Super Admins can decide it</span>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    <flux:dropdown position="bottom" align="end">
                                        <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" :aria-label="'Actions for '.$step->name" />
                                        <flux:menu>
                                            <flux:menu.item icon="pencil" wire:click="startEdit({{ $step->id }})">Edit</flux:menu.item>
                                            <flux:menu.item icon="arrow-up" wire:click="move({{ $step->id }}, {{ $i - 1 }})" :disabled="$loop->first">Move up</flux:menu.item>
                                            <flux:menu.item icon="arrow-down" wire:click="move({{ $step->id }}, {{ $i + 1 }})" :disabled="$loop->last">Move down</flux:menu.item>
                                            @if ($count > 1)
                                                <flux:menu.separator />
                                                <flux:menu.item icon="trash" variant="danger" wire:click="delete({{ $step->id }})"
                                                    wire:confirm="Delete “{{ $step->name }}”? New applications go without it. Those already sent still finish on it.">Delete</flux:menu.item>
                                            @endif
                                        </flux:menu>
                                    </flux:dropdown>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach

                        {{-- Deleted, but requests sent before still wait at it --}}
                        @foreach ($this->finishing[$flow->id] ?? [] as $step)
                            @php $waiting = $step->waitingRequests()->count(); @endphp
                            <flux:table.row :key="'finishing-'.$step->id">
                                <flux:table.cell>
                                    <span class="config-step-no">–</span>{{ $step->name }}
                                    <span class="config-step-problem">Deleted: {{ $waiting }} {{ str('request')->plural($waiting) }} sent before still {{ $waiting === 1 ? 'waits' : 'wait' }} at it</span>
                                </flux:table.cell>
                                <flux:table.cell>
                                    {{ $step->approver?->name ?? 'No one picked yet' }}
                                    @if ($step->approver && $problem = $step->approverProblem())
                                        <span class="config-step-problem">{{ $problem }} Only {{ $step->standIn() ? 'their stand-in and ' : '' }}Super Admins can decide it until you pick someone else.</span>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    <flux:button size="sm" inset="top bottom" wire:click="startEdit({{ $step->id }})">Edit</flux:button>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </flux:card>
        </section>
    @endforeach

    <flux:text class="config-footnote">
        Approvers may always return an application, for its requester to put right and send again. With Reject on, they may also end it for good; the switch counts at once, for applications already waiting too.
        Once a VDR batch or a renewal is rejected, whoever sent it chooses what to undo, such as giving the quota places back.
    </flux:text>

    <flux:modal name="approval-step" class="w-full max-w-md" wire:close="resetForm">
        @if ($flow = $this->flow)
            @php
                $step = $this->step;
                $waiting = $step?->waitingRequests()->count() ?? 0;
                $current = $step?->approver;
                $module = \App\Models\User::MODULES[$flow->module()];
            @endphp
            <form wire:submit="save" class="modal-form">
                <div>
                    <flux:heading size="lg">{{ $step ? 'Edit step' : 'Add a step' }}</flux:heading>
                    <flux:text class="card-header-text">
                        @if ($step)
                            {{ $flow->label() }}. A new name shows on applications sent from now on.
                        @else
                            {{ $flow->label() }}. It goes before the last step, the final approval; you can move it after. Applications already sent go on without it.
                        @endif
                    </flux:text>
                </div>

                <div class="stack">
                    <flux:input wire:model="stepName" label="Step name" placeholder="e.g. Checked by Operation Officer" maxlength="120" />

                    <flux:select wire:model="approver" label="Approver" placeholder="Pick who approves it"
                        :description="'Active Staff and Management who open '.$module.', and the CEO.'">
                        @if ($current && ! $this->approvers->contains('id', $current->id))
                            <flux:select.option :value="$current->id">{{ $current->name }} (can't approve it now)</flux:select.option>
                        @endif
                        @foreach ($this->approvers as $user)
                            <flux:select.option :value="$user->id">{{ $user->name }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    @if ($waiting)
                        <flux:text>
                            {{ $waiting }} {{ str('request')->plural($waiting) }} {{ $waiting === 1 ? 'waits' : 'wait' }} at this step now. A new approver takes {{ $waiting === 1 ? 'it' : 'them' }} over.
                        </flux:text>
                    @endif
                </div>

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">{{ $step ? 'Save' : 'Add' }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
