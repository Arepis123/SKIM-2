{{-- Contractor > All contractors > Contractor details > Edit: what the Overview shows, one card per section
     (EditContractor::SECTIONS), and the directors. Save changes lists the changes to confirm, and leaving with changes
     not saved asks first (ConfirmsChanges). --}}
<div class="list-page">
    @php
        $labels = \App\Livewire\Contractors\EditContractor::LABELS;
        $directorLabels = \App\Livewire\Contractors\EditContractor::DIRECTOR_LABELS;
        $sections = \App\Livewire\Contractors\EditContractor::SECTIONS;
        $backUrl = route('contractors.show', $contractor);
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Contractor'],
        ['label' => 'All contractors', 'href' => route('contractors.index')],
        ['label' => 'Contractor details', 'href' => $backUrl],
        ['label' => 'Edit'],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Edit contractor</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">{{ $contractor->name }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text variant="strong">{{ $contractor->clab_id }}</flux:text>
            </div>
        </div>

        <div class="detail-actions">
            <flux:button variant="ghost" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button variant="primary" icon="check" wire:click="review">Save changes</flux:button>
        </div>
    </div>

    <form wire:submit="review" class="application-form">
        <flux:card size="sm" id="section-company" class="edit-section">
            <flux:heading>{{ $sections['company']['title'] }}</flux:heading>
            <flux:text class="card-header-text">The CLAB ID can't be changed.</flux:text>
            <div class="form-grid card-form">
                <flux:field class="span-2">
                    <flux:label>{{ $labels['name'] }}</flux:label>
                    <flux:input wire:model="form.name" />
                    <flux:error name="form.name" />
                </flux:field>
                <flux:input wire:model="form.ssm_no" :label="$labels['ssm_no']" placeholder="e.g. 202001012345" />
                <flux:input wire:model="form.email" type="email" :label="$labels['email']" />
                <flux:input wire:model="form.pic_name" :label="$labels['pic_name']" />
                <flux:phone wire:model="form.phone" :label="$labels['phone']" country="MY" :country-order="['MY']" :countries="\App\Support\PhoneNumber::countries()" />
            </div>
        </flux:card>

        <flux:card size="sm" id="section-address" class="edit-section">
            <flux:heading>{{ $sections['address']['title'] }}</flux:heading>
            <div class="form-grid card-form">
                <flux:field class="span-2">
                    <flux:label>{{ $labels['address_line_1'] }}</flux:label>
                    <flux:input wire:model="form.address_line_1" />
                    <flux:error name="form.address_line_1" />
                </flux:field>
                <flux:input wire:model="form.address_line_2" :label="$labels['address_line_2']" />
                <flux:input wire:model="form.postcode" :label="$labels['postcode']" maxlength="5" />
                <flux:input wire:model="form.hq_city" :label="$labels['hq_city']" />
                <flux:select wire:model="form.state" variant="listbox" :label="$labels['state']" placeholder="Choose">
                    @foreach ($this->states() as $state)
                        <flux:select.option :value="$state">{{ $state }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        </flux:card>

        <flux:card size="sm" id="section-cidb" class="edit-section">
            <flux:heading>{{ $sections['cidb']['title'] }}</flux:heading>
            <flux:text class="card-header-text">The CIDB categories follow from the specializations.</flux:text>
            <div class="form-grid card-form">
                <flux:select wire:model="form.cidb_grade" variant="listbox" :label="$labels['cidb_grade']" placeholder="Choose">
                    @foreach ($this->grades() as $grade)
                        <flux:select.option :value="$grade">{{ $grade }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:field class="span-2">
                    <flux:label>{{ $labels['cidb_specializations'] }}</flux:label>
                    <flux:pillbox wire:model="form.cidb_specializations" multiple searchable placeholder="Choose specializations" search:placeholder="Search specializations">
                        @foreach ($this->specializationOptions() as $code => $name)
                            <flux:pillbox.option :value="$code">{{ $code === $name ? $code : $code.' – '.$name }}</flux:pillbox.option>
                        @endforeach
                    </flux:pillbox>
                    <flux:error name="form.cidb_specializations" />
                    <flux:error name="form.cidb_specializations.*" />
                </flux:field>
            </div>
        </flux:card>

        <flux:card size="sm" id="section-directors" class="edit-section">
            <div class="card-header">
                <div>
                    <flux:heading>{{ $sections['directors']['title'] }}</flux:heading>
                    <flux:text class="card-header-text">As registered with SSM. The phone and email are optional.</flux:text>
                </div>
                <flux:button size="sm" icon="plus" wire:click="addDirector">Add director</flux:button>
            </div>

            @forelse ($form['directors'] ?? [] as $i => $director)
                <div class="director-row" wire:key="director-{{ $director['key'] }}">
                    <div class="director-fields">
                        <flux:field>
                            <flux:label class="director-label">{{ $directorLabels['name'] }}</flux:label>
                            <flux:input wire:model="form.directors.{{ $i }}.name" />
                            <flux:error name="form.directors.{{ $i }}.name" />
                        </flux:field>
                        <flux:field>
                            <flux:label class="director-label">{{ $directorLabels['ic_no'] }}</flux:label>
                            <flux:input wire:model="form.directors.{{ $i }}.ic_no" placeholder="e.g. 800101-14-5678" />
                            <flux:error name="form.directors.{{ $i }}.ic_no" />
                        </flux:field>
                        <flux:field>
                            <flux:label class="director-label">{{ $directorLabels['phone'] }}</flux:label>
                            <flux:phone wire:model="form.directors.{{ $i }}.phone" country="MY" :country-order="['MY']" :countries="\App\Support\PhoneNumber::countries()" />
                            <flux:error name="form.directors.{{ $i }}.phone" />
                        </flux:field>
                        <flux:field>
                            <flux:label class="director-label">{{ $directorLabels['email'] }}</flux:label>
                            <flux:input wire:model="form.directors.{{ $i }}.email" type="email" />
                            <flux:error name="form.directors.{{ $i }}.email" />
                        </flux:field>
                    </div>
                    <flux:button size="sm" variant="ghost" icon="trash" class="director-remove" wire:click="removeDirector('{{ $director['key'] }}')"
                        aria-label="Remove director {{ $director['name'] ?: ($i + 1) }}" />
                </div>
            @empty
                <flux:text class="director-none">No directors on record. Add each one registered with SSM.</flux:text>
            @endforelse
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="ghost" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" icon="check">Save changes</flux:button>
        </div>
    </form>

    <x-confirm-changes :changes="$this->changeList" />
    <x-unsaved-changes :saved="$saved" what="this contractor" />
</div>
