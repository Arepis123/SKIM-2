{{-- Configuration > Labour > Recruiters: the recruitment agencies on workers and VDR biodata, by name --}}
@php $recruiters = $this->recruiters; @endphp

<div class="config-section">
    <div class="config-section-header">
        <div>
            <flux:heading size="lg">Recruiters</flux:heading>
            <flux:text>
                The recruitment agencies on workers and VDR biodata. Records link to a recruiter, so a corrected name shows on them all.
                Once records have a recruiter, it can't be deleted, only hidden from a worker's or a VDR candidate's details; those records keep it.
            </flux:text>
        </div>

        <flux:button variant="primary" wire:click="startNew">Add recruiter</flux:button>
    </div>

    <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" placeholder="Search by name or country" aria-label="Search recruiters" clearable class="list-search" />

    <flux:card class="table-card">
        <flux:table :paginate="$recruiters" bleed>
            <flux:table.columns>
                <flux:table.column>Recruiter</flux:table.column>
                <flux:table.column>Country</flux:table.column>
                <flux:table.column>Records</flux:table.column>
                <flux:table.column>Shown</flux:table.column>
                <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($recruiters as $recruiter)
                    @php $used = $this->timesUsed($recruiter); @endphp
                    <flux:table.row :key="$recruiter->id">
                        <flux:table.cell variant="strong" class="cell-wrap">{{ $recruiter->name }}</flux:table.cell>
                        <flux:table.cell>{{ $recruiter->country ?? '–' }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($used)
                                <flux:tooltip :content="number_format($recruiter->workers_count).' '.str('worker')->plural($recruiter->workers_count).', '.number_format($recruiter->biodata_count + $recruiter->batch_workers_count).' VDR'">
                                    <span class="tabular">{{ number_format($used) }}</span>
                                </flux:tooltip>
                            @else
                                –
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$recruiter->is_active ? 'green' : 'zinc'">{{ $recruiter->is_active ? 'Shown' : 'Hidden' }}</flux:badge>
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" :aria-label="'Actions for '.$recruiter->name" />
                                <flux:menu>
                                    <flux:menu.item icon="pencil" wire:click="startEdit({{ $recruiter->id }})">Edit</flux:menu.item>
                                    <flux:menu.item :icon="$recruiter->is_active ? 'eye-slash' : 'eye'" wire:click="toggle({{ $recruiter->id }})">
                                        {{ $recruiter->is_active ? 'Hide from new choices' : 'Show again' }}
                                    </flux:menu.item>
                                    @unless ($used)
                                        <flux:menu.separator />
                                        <flux:menu.item icon="trash" variant="danger" wire:click="delete({{ $recruiter->id }})" wire:confirm="Delete {{ $recruiter->name }}?">Delete</flux:menu.item>
                                    @endunless
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="5">
                            <div class="table-empty">
                                <flux:heading>{{ $search !== '' ? 'No recruiters found' : 'No recruiters yet' }}</flux:heading>
                                <flux:text>{{ $search !== '' ? 'Try a different search.' : 'Add the first one above.' }}</flux:text>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    <flux:modal name="recruiter" class="w-full max-w-md" wire:close="resetForm">
        @php $editing = $this->editing; @endphp
        <form wire:submit="save" class="modal-form">
            <div>
                <flux:heading size="lg">{{ $editing ? 'Edit '.$editing->name : 'Add a recruiter' }}</flux:heading>
                <flux:text class="card-header-text">
                    {{ $editing ? 'Records link to it, so a corrected name shows on them all.' : 'It becomes a choice on a worker\'s details.' }}
                </flux:text>
            </div>

            <div class="stack">
                <flux:input wire:model="name" label="Name" maxlength="120" placeholder="e.g. PT Mitra Tenaga Sejahtera" />
                <flux:select wire:model="country" variant="listbox" searchable clearable label="Country" placeholder="Where it recruits" description="From Labour > Nationalities.">
                    @foreach (\App\Support\OptionLists::values('nationalities', $editing?->country) as $option)
                        <flux:select.option :value="$option">{{ $option }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">{{ $editing ? 'Save' : 'Add recruiter' }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
