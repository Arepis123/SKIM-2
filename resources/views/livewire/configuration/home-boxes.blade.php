{{-- Configuration > Home > Boxes: Home as the box menu shows it, then each section's boxes in order. Drag a row by its handle,
     or use Move up and Move down in its menu; its select is its number key; Change picture opens the photo dialog. --}}
<div class="config-section">
    <div class="config-section-header">
        <div>
            <flux:heading size="lg">Boxes</flux:heading>
            <flux:text>Home for staff who chose Boxes in Settings &gt; Menu. Put the boxes in order, give each a number key and choose its picture.</flux:text>
        </div>
    </div>

    {{-- The mosaic as it stands: the order decides the sizes, two wide boxes, then narrow, wide, narrow, in turn --}}
    <flux:card size="sm" class="config-mosaic-card">
        <div class="config-mosaic-header">
            <div>
                <flux:heading>Home, as {{ ['super-admin' => 'Super Admin see it', 'management' => 'Management see it'][$previewAs] ?? 'staff see it' }}</flux:heading>
                <flux:text size="sm">The order sets the sizes: two wide boxes, then narrow, wide, narrow, in turn. On a phone every box is the same size. Staff see only their modules' boxes (Users).</flux:text>
            </div>
            <flux:radio.group wire:model.live="previewAs" variant="segmented" size="sm" aria-label="Show Home as">
                <flux:radio value="staff" label="Staff" />
                <flux:radio value="management" label="Management" />
                <flux:radio value="super-admin" label="Super Admin" />
            </flux:radio.group>
        </div>

        @foreach ($this->preview['sections'] as $section)
            <div class="config-mosaic" aria-label="{{ $section['heading'] }}" wire:key="mosaic-{{ $previewAs }}-{{ $loop->index }}">
                @foreach ($section['items'] as $item)
                    <div class="skim-preview-box" data-size="{{ $item['size'] }}" wire:key="mosaic-{{ $item['key'] }}"
                        @if ($photo = $item['photo']) style="--box-photo: url('{{ $photo['url'] }}'); --box-focus: {{ $photo['focus'] }}" @endif>
                        @if ($item['shortcut'])
                            <span class="config-mosaic-key" title="Number key">{{ $item['shortcut'] }}</span>
                        @endif
                        <flux:icon :icon="$item['icon']" class="skim-preview-icon" />
                        <span>{{ $item['label'] }}</span>
                    </div>
                @endforeach
            </div>
        @endforeach
    </flux:card>

    @foreach ($this->sections as $heading => $items)
        <div class="config-box-section" wire:key="section-{{ $heading }}">
            <flux:heading>{{ $heading }}</flux:heading>
            <flux:text size="sm">{{ $heading === 'Main' ? 'Everyone, each with the boxes they may open. Staff have no Dashboard box.' : 'Super Admin only.' }}</flux:text>

            <flux:card class="table-card">
                <flux:table bleed>
                    <flux:table.columns>
                        <flux:table.column class="config-handle-column"><span class="sr-only">Drag to reorder</span></flux:table.column>
                        <flux:table.column>Box</flux:table.column>
                        <flux:table.column class="config-key-column">Number key</flux:table.column>
                        <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows wire:sort="move">
                        @foreach ($items as $i => $item)
                            @php $box = $item['box']; $photo = $box->boxPhoto(); @endphp
                            <flux:table.row :key="$box->id" wire:sort:item="{{ $box->id }}">
                                <flux:table.cell class="config-handle-column">
                                    <span class="config-handle" wire:sort:handle title="Drag to reorder" aria-hidden="true">
                                        <flux:icon.grip-vertical variant="micro" />
                                    </span>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <div class="config-system">
                                        <span class="skim-preview-box config-box-thumb" aria-hidden="true"
                                            @if ($photo) style="--box-photo: url('{{ $photo['url'] }}'); --box-focus: {{ $photo['focus'] }}" @endif>
                                            <flux:icon :icon="$item['icon']" class="skim-preview-icon" />
                                        </span>
                                        <div class="config-system-text">
                                            <flux:heading>{{ $item['label'] }}</flux:heading>
                                            <flux:text size="sm">
                                                {{ ! $photo ? 'No photo: teal box' : ($box->hasOriginalPhoto() ? 'Original photo' : 'Uploaded photo') }}@if ($item['onlyFor'] && $heading === 'Main') · {{ $item['onlyFor'] }} only @endif
                                            </flux:text>
                                        </div>
                                    </div>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <flux:select size="sm" wire:model.live="shortcuts.{{ $box->id }}" class="config-key-select" :aria-label="'Number key for '.$item['label']">
                                        <flux:select.option value="">None</flux:select.option>
                                        @foreach (range(1, 9) as $number)
                                            <flux:select.option :value="$number">{{ $number }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                    <flux:error name="shortcuts.{{ $box->id }}" />
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    <flux:dropdown position="bottom" align="end">
                                        <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" :aria-label="'Actions for '.$item['label']" />
                                        <flux:menu>
                                            <flux:menu.item icon="photo" wire:click="startPhoto({{ $box->id }})">Change picture</flux:menu.item>
                                            <flux:menu.item icon="arrow-up" wire:click="move({{ $box->id }}, {{ $i - 1 }})" :disabled="$i === 0">Move up</flux:menu.item>
                                            <flux:menu.item icon="arrow-down" wire:click="move({{ $box->id }}, {{ $i + 1 }})" :disabled="$loop->last">Move down</flux:menu.item>
                                        </flux:menu>
                                    </flux:dropdown>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </flux:card>
        </div>
    @endforeach

    {{-- A box's picture: upload a photo, the one SKIM came with, or none (the teal box). Clicking the photo, or the arrow
         keys on it, sets the point kept in view; the two boxes below show the crop as Home will. --}}
    <flux:modal name="home-box-photo" class="w-full max-w-2xl">
        @if ($box = $this->photoBox)
            <form wire:submit="savePhoto" class="modal-form">
                <div>
                    <flux:heading size="lg">{{ $photoLabel }}'s picture</flux:heading>
                    <flux:text class="card-header-text">
                        {{ $photoPreview ? 'Click the photo at the part to keep in view: a box shows only some of it.' : 'No photo: the box is teal, as a group’s pages are.' }}
                    </flux:text>
                </div>

                <div class="stack"
                    x-data="{
                        x: $wire.entangle('focusX'),
                        y: $wire.entangle('focusY'),
                        pick(event) {
                            const r = this.$refs.photo.getBoundingClientRect();
                            this.x = Math.round(Math.min(Math.max((event.clientX - r.left) / r.width, 0), 1) * 100);
                            this.y = Math.round(Math.min(Math.max((event.clientY - r.top) / r.height, 0), 1) * 100);
                        },
                        nudge(across, down) {
                            this.x = Math.min(Math.max(this.x + across, 0), 100);
                            this.y = Math.min(Math.max(this.y + down, 0), 100);
                        },
                    }"
                    @if ($photoPreview) style="--box-photo: url('{{ $photoPreview }}')" @endif
                >
                    @if ($photoPreview)
                        <div>
                            <div
                                class="config-focus" tabindex="0" role="group"
                                aria-label="Part of the photo kept in view. Use the arrow keys to move it."
                                x-on:click="pick($event)"
                                x-on:keydown.arrow-left.prevent="nudge(-5, 0)" x-on:keydown.arrow-right.prevent="nudge(5, 0)"
                                x-on:keydown.arrow-up.prevent="nudge(0, -5)" x-on:keydown.arrow-down.prevent="nudge(0, 5)"
                            >
                                <img x-ref="photo" src="{{ $photoPreview }}" alt="" draggable="false">
                                <span class="config-focus-marker" x-bind:style="'left: ' + x + '%; top: ' + y + '%'"></span>
                            </div>
                            <flux:text size="sm" class="config-focus-note" aria-live="polite">
                                Kept in view: <span x-text="x + '% across, ' + y + '% down'">{{ $focusX }}% across, {{ $focusY }}% down</span>
                            </flux:text>
                        </div>
                    @endif

                    <div class="config-crops">
                        <figure class="config-crop" data-size="wide">
                            <div class="skim-preview-box" x-bind:style="'--box-focus: ' + x + '% ' + y + '%'">
                                <flux:icon :icon="$photoIcon" class="skim-preview-icon" />
                                <span>{{ $photoLabel }}</span>
                            </div>
                            <figcaption>Wide box</figcaption>
                        </figure>
                        <figure class="config-crop" data-size="narrow">
                            <div class="skim-preview-box" x-bind:style="'--box-focus: ' + x + '% ' + y + '%'">
                                <flux:icon :icon="$photoIcon" class="skim-preview-icon" />
                                <span>{{ $photoLabel }}</span>
                            </div>
                            <figcaption>Narrow box, and on a phone</figcaption>
                        </figure>
                    </div>

                    <flux:field>
                        <div class="config-photo-actions">
                            <flux:file-upload wire:model="upload" accept="image/png,image/jpeg,image/webp">
                                <flux:button icon="image-up">
                                    <span wire:loading.remove wire:target="upload">{{ $photoPreview ? 'Upload another photo' : 'Upload a photo' }}</span>
                                    <span wire:loading wire:target="upload">Uploading…</span>
                                </flux:button>
                            </flux:file-upload>

                            @if ($box->originalPhoto() && ! ($background === 'original' || ($background === 'current' && $box->hasOriginalPhoto())))
                                <flux:button icon="undo-2" wire:click="useOriginal">Use the original photo</flux:button>
                            @endif

                            @if ($photoPreview)
                                <flux:button variant="ghost" icon="swatch" wire:click="useTeal">No photo: teal box</flux:button>
                            @endif
                        </div>
                        <flux:description>JPG, PNG or WEBP, landscape, about 1400 pixels wide. Max 4 MB.</flux:description>
                        <flux:error name="upload" />
                    </flux:field>
                </div>

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Save</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
