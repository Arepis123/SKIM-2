{{-- Configuration: one list (App\Support\OptionLists). Drag a row by its handle, or use Move up and Move down in its menu --}}
@php
    $meta = $this->meta;
    $item = $meta['item'];
    $coded = $this->isCoded();
    $groups = $meta['groups'] ?? null;
    $groupLabel = $meta['group_label'] ?? 'Group';
    $columns = 5 + ($coded ? 1 : 0) + ($groups ? 1 : 0);
@endphp

<div class="config-section">
    <div>
        <flux:heading size="lg">{{ $meta['label'] }}</flux:heading>
        <flux:text>
            {{ $meta['description'] }}
            @if ($coded)
                Once records have a {{ $item }}'s code, the code can't change and the {{ $item }} can't be deleted, only hidden; those records keep it.
            @elseif ($this->isSuggestions())
                Renaming a {{ $item }} renames the records that have it too. Once records have one, it can't be deleted, only hidden.
            @else
                Once records have a {{ $item }}, it can't be renamed{{ $groups ? ', regrouped' : '' }} or deleted, only hidden, and those records keep it.
            @endif
            @isset($meta['locked'])
                Locked ones are set or looked for by SKIM itself, so they can only be put in order.
            @endisset
        </flux:text>
    </div>

    <div>
        <form wire:submit="add" @class(['config-add', 'config-add-wide' => $coded || $groups])>
            @if ($coded)
                <flux:input wire:model="newCode" class="config-code-input" placeholder="Code" aria-label="New code" :maxlength="$meta['code']" />
            @endif
            <flux:input wire:model="newValue" :placeholder="'New '.$item" :aria-label="'New '.$item" maxlength="100" />
            @if ($groups)
                <flux:select wire:model="newGroup" class="config-group-input" :aria-label="$groupLabel">
                    @foreach ($groups as $key => $label)
                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif
            <flux:button type="submit" variant="primary" icon="plus">Add</flux:button>
        </form>
        <flux:error name="newCode" />
        <flux:error name="newValue" />
        <flux:error name="newGroup" />
    </div>

    <flux:card class="table-card">
        <flux:table bleed>
            <flux:table.columns>
                <flux:table.column class="config-handle-column"><span class="sr-only">Drag to reorder</span></flux:table.column>
                @if ($coded)
                    <flux:table.column>Code</flux:table.column>
                @endif
                <flux:table.column>{{ ucfirst($item) }}</flux:table.column>
                @if ($groups)
                    <flux:table.column>{{ $groupLabel }}</flux:table.column>
                @endif
                <flux:table.column>Records</flux:table.column>
                <flux:table.column>Shown</flux:table.column>
                <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows wire:sort="move">
                @forelse ($this->options as $i => $option)
                    @php
                        $used = $this->timesUsed($option);
                        $locked = $this->lockedBecause($option);
                    @endphp
                    <flux:table.row :key="$option->id" wire:sort:item="{{ $option->id }}">
                        <flux:table.cell class="config-handle-column">
                            <span class="config-handle" wire:sort:handle title="Drag to reorder" aria-hidden="true">
                                <flux:icon.grip-vertical variant="micro" />
                            </span>
                        </flux:table.cell>
                        @if ($coded)
                            <flux:table.cell class="tabular">{{ $option->code }}</flux:table.cell>
                        @endif
                        <flux:table.cell variant="strong">
                            <span class="config-value">
                                {{ $option->value }}
                                @if ($locked)
                                    <flux:tooltip :content="'Locked: '.$locked">
                                        <flux:icon.lock-closed variant="micro" class="config-lock" />
                                    </flux:tooltip>
                                @endif
                            </span>
                        </flux:table.cell>
                        @if ($groups)
                            <flux:table.cell>{{ $groups[$option->counts_as] ?? '–' }}</flux:table.cell>
                        @endif
                        <flux:table.cell>{{ $used ? number_format($used) : '–' }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$option->is_active ? 'green' : 'zinc'">{{ $option->is_active ? 'Shown' : 'Hidden' }}</flux:badge>
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" :aria-label="'Actions for '.$option->value" />
                                <flux:menu>
                                    @if ($this->isEditable($option))
                                        <flux:menu.item icon="pencil" wire:click="startEdit({{ $option->id }})">{{ $coded ? 'Edit' : 'Rename' }}</flux:menu.item>
                                    @endif
                                    <flux:menu.item icon="arrow-up" wire:click="move({{ $option->id }}, {{ $i - 1 }})" :disabled="$i === 0">Move up</flux:menu.item>
                                    <flux:menu.item icon="arrow-down" wire:click="move({{ $option->id }}, {{ $i + 1 }})" :disabled="$loop->last">Move down</flux:menu.item>
                                    @unless ($locked)
                                        <flux:menu.item :icon="$option->is_active ? 'eye-slash' : 'eye'" wire:click="toggle({{ $option->id }})">
                                            {{ $option->is_active ? 'Hide from new choices' : 'Show again' }}
                                        </flux:menu.item>
                                        @unless ($used)
                                            <flux:menu.separator />
                                            <flux:menu.item icon="trash" variant="danger" wire:click="delete({{ $option->id }})" wire:confirm="Delete {{ $option->value }}?">Delete</flux:menu.item>
                                        @endunless
                                    @endunless
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell :colspan="$columns">
                            <div class="table-empty">
                                <flux:heading>No {{ str($item)->plural() }} yet</flux:heading>
                                <flux:text>Add the first one above.</flux:text>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    <flux:modal name="option-edit" class="w-full max-w-md" wire:close="resetForm">
        @php
            $editing = $this->editing;
            $codeInUse = $editing && $coded && $this->timesUsed($editing) > 0;
            $renamesRecords = $editing && $this->isSuggestions() && $this->timesUsed($editing) > 0; // its records are renamed with it
        @endphp
        <form wire:submit="saveEdit" class="modal-form">
            <div>
                <flux:heading size="lg">{{ $editing ? ($coded ? 'Edit ' : 'Rename ').$editing->value : '' }}</flux:heading>
                <flux:text class="card-header-text">
                    @if ($codeInUse)
                        Records have this code, so it stays; its name changes wherever it shows.
                    @elseif ($renamesRecords)
                        Staff are offered the new wording from now on.
                    @else
                        No record has this {{ $item }} yet.
                    @endif
                </flux:text>
            </div>

            <div class="stack">
                @if ($renamesRecords)
                    @php $used = $this->timesUsed($editing); @endphp
                    <flux:callout color="amber" icon="triangle-exclamation-point" heading="This renames past records too">
                        <flux:callout.text>
                            {{ number_format($used) }} past {{ str('record')->plural($used) }} {{ $used === 1 ? 'has' : 'have' }} "{{ $editing->value }}". {{ $used === 1 ? 'It' : 'They' }} will show the new wording instead.
                        </flux:callout.text>
                    </flux:callout>
                @endif
                @if ($coded)
                    <flux:input wire:model="editCode" label="Code" :maxlength="$meta['code']" :disabled="$codeInUse" />
                @endif
                <flux:input wire:model="editValue" :label="ucfirst($item)" maxlength="100" />
                @if ($groups)
                    <flux:select wire:model="editGroup" :label="$groupLabel">
                        @foreach ($groups as $key => $label)
                            <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif
            </div>

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Save</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
