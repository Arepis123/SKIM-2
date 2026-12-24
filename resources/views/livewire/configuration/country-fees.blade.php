{{-- Configuration > Finance > Fees by Country: each nationality's visa fee and security deposit --}}
@php $rm = fn (?string $amount) => $amount !== null ? 'RM '.number_format((float) $amount, 2) : 'Not set'; @endphp

<div class="config-section">
    <div class="config-section-header">
        <div>
            <flux:heading size="lg">Fees by Country</flux:heading>
            <flux:text>
                For a new receipt's amounts, a worker: JIM's visa fee, and the security deposit the Insurance Guarantee (IG) premium is a percentage of.
                Cancel Permit fees are in Labour > Cancel Permit Fees. The nationalities are Labour > Nationalities.
            </flux:text>
        </div>
    </div>

    <flux:card class="table-card">
        <flux:table bleed>
            <flux:table.columns>
                <flux:table.column>Nationality</flux:table.column>
                <flux:table.column align="end">Visa fee</flux:table.column>
                <flux:table.column align="end">Security deposit</flux:table.column>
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
                        <flux:table.cell align="end" class="tabular">{{ $rm($nationality->visa_fee) }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ $rm($nationality->security_deposit) }}</flux:table.cell>
                        <flux:table.cell align="end">
                            <flux:button variant="ghost" size="sm" icon="pencil" inset="top bottom" wire:click="startEdit({{ $nationality->id }})" :aria-label="'Change the fees for '.$nationality->value" />
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    </flux:card>

    <flux:modal name="country-fee" class="w-full max-w-md">
        @if ($editing = $this->editing)
            <form wire:submit="save" class="modal-form">
                <div>
                    <flux:heading size="lg">Fees for {{ $editing->value }}</flux:heading>
                    <flux:text class="card-header-text">Per worker. Leave one blank if there is none: staff then key in the amount.</flux:text>
                </div>

                <flux:input wire:model="visaFee" label="Visa fee (RM)" type="number" min="0" step="0.01" />
                <flux:input wire:model="securityDeposit" label="Security deposit (RM)" type="number" min="0" step="0.01" />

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
