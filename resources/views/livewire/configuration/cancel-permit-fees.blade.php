{{-- Configuration > Labour > Cancel Permit Fees: each nationality's fee to cancel a runaway worker's permit at JIM --}}
@php $runaways = $this->runaways; @endphp

<div class="config-section">
    <div class="config-section-header">
        <div>
            <flux:heading size="lg">Cancel Permit Fees</flux:heading>
            <flux:text>
                What a contractor pays CLAB, by the worker's nationality, to cancel the permit at JIM of a runaway worker no longer with them.
                PLKS renewal shows it beside each runaway worker the contractor is asked about. The nationalities are Labour > Nationalities.
            </flux:text>
        </div>
    </div>

    <flux:card class="table-card">
        <flux:table bleed>
            <flux:table.columns>
                <flux:table.column>Nationality</flux:table.column>
                <flux:table.column align="end">Cancel Permit fee</flux:table.column>
                <flux:table.column align="end">Runaway now</flux:table.column>
                <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($this->nationalities as $nationality)
                    <flux:table.row :key="$nationality->id">
                        <flux:table.cell variant="strong">
                            {{ $nationality->value }}
                            @unless ($nationality->is_active)
                                <flux:badge size="sm" color="zinc" inset="top bottom">Hidden</flux:badge>
                            @endunless
                        </flux:table.cell>
                        <flux:table.cell align="end" class="tabular">
                            {{ $nationality->cancel_permit_fee !== null ? 'RM '.number_format((float) $nationality->cancel_permit_fee, 2) : 'Not set' }}
                        </flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ number_format($runaways[$nationality->value] ?? 0) ?: '–' }}</flux:table.cell>
                        <flux:table.cell align="end">
                            <flux:button variant="ghost" size="sm" icon="pencil" inset="top bottom" wire:click="startEdit({{ $nationality->id }})" :aria-label="'Change the fee for '.$nationality->value" />
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    </flux:card>

    <flux:modal name="cancel-permit-fee" class="w-full max-w-md">
        @if ($editing = $this->editing)
            <form wire:submit="save" class="modal-form">
                <div>
                    <flux:heading size="lg">Cancel Permit fee for {{ $editing->value }}</flux:heading>
                    <flux:text class="card-header-text">Per worker. Leave it blank if there is none.</flux:text>
                </div>

                <flux:input wire:model="fee" label="Fee (RM)" type="number" min="0" step="0.01" placeholder="e.g. 750" />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Save</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
