{{-- Configuration > Sign-in page > CLAB systems: the carousel's systems in order. Drag a row by its handle, or use Move up and Move down in its menu --}}
<div class="config-section">
    <div class="config-section-header">
        <div>
            <flux:heading size="lg">CLAB systems</flux:heading>
            <flux:text>The carousel beside the sign-in form introduces CLAB's systems to staff, in this order. A hidden system stays here but isn't shown.</flux:text>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="startNew">Add system</flux:button>
    </div>

    <flux:card class="table-card">
        <flux:table bleed>
            <flux:table.columns>
                <flux:table.column class="config-handle-column"><span class="sr-only">Drag to reorder</span></flux:table.column>
                <flux:table.column>System</flux:table.column>
                <flux:table.column>Shown</flux:table.column>
                <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows wire:sort="move">
                @foreach ($this->systems as $i => $system)
                    <flux:table.row :key="$system->id" wire:sort:item="{{ $system->id }}">
                        <flux:table.cell class="config-handle-column">
                            <span class="config-handle" wire:sort:handle title="Drag to reorder" aria-hidden="true">
                                <flux:icon.grip-vertical variant="micro" />
                            </span>
                        </flux:table.cell>
                        <flux:table.cell>
                            <div class="config-system">
                                @if ($system->is_skim)
                                    <span class="config-thumb config-thumb-skim" aria-hidden="true"><img src="{{ asset('images/clab-icon.png') }}" alt=""></span>
                                @elseif ($url = $system->screenshotUrl())
                                    <img class="config-thumb" src="{{ $url }}" alt="" loading="lazy">
                                @else
                                    <span class="config-thumb" aria-hidden="true"></span>
                                @endif
                                <div class="config-system-text">
                                    <flux:heading>{{ $system->name }}</flux:heading>
                                    <flux:text size="sm">{{ $system->description }}</flux:text>
                                    @if ($system->url)
                                        <flux:link :href="$system->url" target="_blank" rel="noopener" class="config-system-url">{{ str($system->url)->after('://')->rtrim('/') }}</flux:link>
                                    @elseif (! $system->is_skim)
                                        <flux:text size="sm" class="config-system-url">No web address: no "Go to" button yet</flux:text>
                                    @endif
                                </div>
                            </div>
                        </flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$system->is_visible ? 'green' : 'zinc'">{{ $system->is_visible ? 'Shown' : 'Hidden' }}</flux:badge>
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" :aria-label="'Actions for '.$system->name" />
                                <flux:menu>
                                    <flux:menu.item icon="pencil" wire:click="startEdit({{ $system->id }})">Edit</flux:menu.item>
                                    <flux:menu.item icon="arrow-up" wire:click="move({{ $system->id }}, {{ $i - 1 }})" :disabled="$i === 0">Move up</flux:menu.item>
                                    <flux:menu.item icon="arrow-down" wire:click="move({{ $system->id }}, {{ $i + 1 }})" :disabled="$loop->last">Move down</flux:menu.item>
                                    <flux:menu.item :icon="$system->is_visible ? 'eye-slash' : 'eye'" wire:click="toggle({{ $system->id }})">
                                        {{ $system->is_visible ? 'Hide from the sign-in page' : 'Show on the sign-in page' }}
                                    </flux:menu.item>
                                    @unless ($system->is_skim)
                                        <flux:menu.separator />
                                        <flux:menu.item icon="trash" variant="danger" wire:click="delete({{ $system->id }})" wire:confirm="Delete {{ $system->name }} from the sign-in page?">Delete</flux:menu.item>
                                    @endunless
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    </flux:card>

    <flux:modal name="clab-system" class="w-full max-w-lg">
        @php $editing = $this->editing; @endphp
        <form wire:submit="save" class="modal-form">
            <div>
                <flux:heading size="lg">{{ $editing ? 'Edit '.$editing->name : 'Add a system' }}</flux:heading>
                <flux:text class="card-header-text">
                    {{ $editing ? 'As it shows on the sign-in page.' : 'It shows last on the sign-in page. Move it afterwards if it belongs elsewhere.' }}
                </flux:text>
            </div>

            <div class="stack">
                <flux:input wire:model="name" label="Name" maxlength="60" placeholder="e.g. e-Tuntutan" />
                <flux:textarea wire:model="description" label="Description" rows="2" maxlength="200" resize="none" description="One line under the name: what the system does." />
                @unless ($editing?->is_skim)
                    <flux:input wire:model="url" type="url" label="Web address" badge="Optional" placeholder="https://" description="Where its &quot;Go to&quot; button on the sign-in page opens, in a new tab. Blank: no button." />
                @endunless

                @if ($editing?->is_skim)
                    <flux:callout icon="information-circle" color="zinc" text="SKIM's slide shows its Home boxes, so it has no screenshot." />
                @else
                    <flux:field>
                        <flux:label>Screenshot of its sign-in page</flux:label>
                        <flux:description>JPG, PNG or WEBP, landscape, about 1600 pixels wide. Max 4 MB.</flux:description>

                        @php $preview = $screenshot && method_exists($screenshot, 'isPreviewable') && $screenshot->isPreviewable() ? $screenshot->temporaryUrl() : $editing?->screenshotUrl(); @endphp
                        @if ($preview)
                            <img class="config-preview" src="{{ $preview }}" alt="">
                        @endif

                        <div>
                            <flux:file-upload wire:model="screenshot" accept="image/png,image/jpeg,image/webp">
                                <flux:button icon="image-up">
                                    <span wire:loading.remove wire:target="screenshot">{{ $preview ? 'Replace screenshot' : 'Choose screenshot' }}</span>
                                    <span wire:loading wire:target="screenshot">Uploading…</span>
                                </flux:button>
                            </flux:file-upload>
                        </div>
                        <flux:error name="screenshot" />
                    </flux:field>
                @endif
            </div>

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">{{ $editing ? 'Save' : 'Add system' }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
