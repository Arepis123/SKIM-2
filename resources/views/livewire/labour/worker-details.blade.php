{{-- Labour > All labours > Labour details: same layout as Contractor details --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Labour'],
        ['label' => 'All Labours', 'href' => route('labour.workers')],
        ['label' => 'Labour Details'],
    ]" />

    {{-- Header --}}
    <div class="list-header">
        <div class="flex items-center gap-4">
            @if ($worker->photo)
                {{-- Click the photo to see it larger --}}
                <flux:modal.trigger name="photo-view">
                    <flux:avatar as="button" wire:click="viewPhoto" size="lg" :src="$worker->photoUrl()" :name="$worker->name" :initials="$worker->initials()" tooltip="View photo" aria-label="View photo of {{ $worker->name }}" />
                </flux:modal.trigger>
            @else
                <flux:avatar size="lg" :name="$worker->name" :initials="$worker->initials()" />
            @endif
            <div>
                <flux:heading size="xl">Labour Details</flux:heading>
                {{-- Who this page is about: visible on every tab --}}
                <div class="identity-line">
                    <flux:text variant="strong">{{ $worker->name }}</flux:text>
                    <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                    <flux:text variant="strong">{{ $worker->passport_no }}</flux:text>
                    <flux:badge size="sm" :color="$worker->statusColor()">{{ $worker->statusLabel() }}</flux:badge>
                    @if ($worker->contractor?->isClab())
                        <flux:badge size="sm" color="teal" icon="building">Held by CLAB</flux:badge>
                    @endif
                </div>
            </div>
        </div>

        @php
            $editsLabour = auth()->user()->can('edit-module', 'labour');
            $opensContractor = $worker->contractor && auth()->user()->can('module', 'contractor');
            // Edit worker opens at the first card of the tab being looked at, and comes back to that tab
            $editSection = collect(\App\Livewire\Labour\EditWorker::SECTIONS)->search(fn (array $section) => $section['tab'] === $tab) ?: null;
        @endphp
        @if ($editsLabour || $opensContractor)
            <flux:dropdown position="bottom" align="end">
                <flux:button icon:trailing="chevron-down">Actions</flux:button>
                <flux:menu>
                    @if ($editsLabour)
                        <flux:menu.item icon="pencil" :href="route('labour.workers.edit', array_filter(['worker' => $worker, 'section' => $editSection]))" wire:navigate>Edit worker</flux:menu.item>
                        <flux:menu.item icon="refresh-cw" :href="route('labour.change-status', ['worker' => $worker->id])" wire:navigate>Change status</flux:menu.item>
                        <flux:menu.item icon="calendar" :href="route('labour.leave.create', ['worker' => $worker->id])" wire:navigate>Apply for leave</flux:menu.item>
                        <flux:modal.trigger name="worker-photo">
                            <flux:menu.item icon="image-up">{{ $worker->photo ? 'Change photo' : 'Add photo' }}</flux:menu.item>
                        </flux:modal.trigger>
                    @endif
                    @if ($editsLabour && $opensContractor)
                        <flux:menu.separator />
                    @endif
                    @if ($opensContractor)
                        <flux:menu.item icon="building" :href="route('contractors.show', ['contractor' => $worker->contractor, 'tab' => 'workers'])" wire:navigate>View contractor</flux:menu.item>
                    @endif
                </flux:menu>
            </flux:dropdown>
        @endif
    </div>

    {{-- Key figures --}}
    @php
        [$permitState, $permitTone] = \App\Livewire\Labour\WorkerDetails::validity($worker->permit_expires_at);
        [$passportState, $passportTone] = \App\Livewire\Labour\WorkerDetails::validity($worker->passport_expires_at);
        $expiryText = fn ($date) => match (true) {
            ! $date => 'No expiry date on record',
            $date->isPast() => 'Expired '.$date->format('d M Y'),
            default => 'Expires '.$date->format('d M Y'),
        };
    @endphp
    {{-- Away on leave: its dates under the status, in red once the return date has passed with no return recorded --}}
    @php
        $leave = $worker->currentLeave();
        $leaveFromFormat = $leave && $leave->leave_from->year === $leave->return_by->year ? 'd M' : 'd M Y';
    @endphp
    <flux:card class="stat-strip">
        <x-stat label="Movement status" icon="user-check" color="teal" :value="$worker->substatusLabel()">
            {{ $worker->statusLabel() }} · {{ $worker->typeLabel() }} worker
            @if ($leave)
                <span @class(['stat-note-line', 'expiry-expired' => $leave->status() === 'overdue'])>{{ $leave->statusLabel() }} · {{ $leave->leave_from->format($leaveFromFormat) }} – {{ $leave->return_by->format('d M Y') }}</span>
            @endif
        </x-stat>

        <x-stat label="Work permit (PLKS)" icon="id-card" color="blue" :value="$permitState" :tone="$permitTone">
            {{ $expiryText($worker->permit_expires_at) }}
        </x-stat>

        <x-stat label="Passport" icon="book-user" color="violet" :value="$passportState" :tone="$passportTone">
            {{ $expiryText($worker->passport_expires_at) }}
        </x-stat>

        @php
            $workLimit = $worker->workLimitDate();
            $workLimitTone = $worker->workLimitTone();
        @endphp
        <x-stat label="In Malaysia" icon="plane-landing" color="amber" :value="$worker->yearsInMalaysia() ?? '—'"
            :tone="match ($workLimitTone) { 'over' => 'expired', 'soon' => 'soon', default => null }">
            {{ match (true) { ! $workLimit => 'No entry date on record', (bool) $workLimitTone => '13-year limit '.$workLimit->format('d M Y'), default => 'Entered '.$worker->entered_at->format('d M Y') } }}
        </x-stat>
    </flux:card>

    {{-- Foreign workers may work in Malaysia for 13 years from entry (Worker::MAX_YEARS_IN_MALAYSIA). Staff can close it for this visit. --}}
    @if ($workLimitTone)
        <div class="approval-callout" x-data="{ open: true }" x-show="open">
            <flux:callout :color="$workLimitTone === 'over' ? 'red' : 'amber'" icon="plane-landing"
                :heading="($workLimitTone === 'over' ? 'Past the 13-year limit on ' : 'Reaches the 13-year limit on ').$workLimit->format('d M Y')"
                :text="$workLimitTone === 'over'
                    ? 'Foreign workers may work in Malaysia for 13 years from their entry date. This worker can only be returned to CLAB: no transfer to a contractor and no new contract.'
                    : 'Foreign workers may work in Malaysia for 13 years from their entry date. No contract can run past this date, and the worker can only be returned to CLAB after it.'">
                <x-slot name="controls">
                    <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
                </x-slot>
            </flux:callout>
        </div>
    @endif

    {{-- Tabs --}}
    <flux:tab.group class="detail-tabs">
        <flux:tabs wire:model.live="tab" scrollable>
            <flux:tab name="overview">Overview</flux:tab>
            <flux:tab name="biodata">Biodata</flux:tab>
            <flux:tab name="skill">Skill</flux:tab>
            <flux:tab name="employment">Employment</flux:tab>
            <flux:tab name="documents">Documents</flux:tab>
        </flux:tabs>

        <flux:tab.panel name="overview" class="tab-panel">
            @include('livewire.labour.worker-tabs.overview')
        </flux:tab.panel>

        <flux:tab.panel name="biodata" class="tab-panel">
            @include('livewire.labour.worker-tabs.biodata')
        </flux:tab.panel>

        <flux:tab.panel name="skill" class="tab-panel">
            @include('livewire.labour.worker-tabs.skill')
        </flux:tab.panel>

        <flux:tab.panel name="employment" class="tab-panel">
            @include('livewire.labour.worker-tabs.employment')
        </flux:tab.panel>

        <flux:tab.panel name="documents" class="tab-panel">
            @include('livewire.labour.worker-tabs.documents')
        </flux:tab.panel>
    </flux:tab.group>

    {{-- Photo, larger: opened by clicking the photo in the header --}}
    @if ($worker->photo)
        <flux:modal name="photo-view">
            <div class="modal-form w-80 sm:w-96">
                <div>
                    <flux:heading size="lg">Photo</flux:heading>
                    <flux:text class="card-header-text">{{ $worker->name }} · {{ $worker->passport_no }}</flux:text>
                </div>

                <img src="{{ $worker->photoUrl() }}" alt="Photo of {{ $worker->name }}" class="max-h-[65vh] w-full rounded-lg bg-zinc-100 object-contain dark:bg-zinc-800">

                <flux:text size="sm">{{ $worker->photo->file_name }}, uploaded {{ $worker->photo->uploaded_at->format('d M Y') }}.</flux:text>
            </div>
        </flux:modal>
    @endif

    {{-- Photo: add or change it --}}
    <flux:modal name="worker-photo" class="save-view-modal">
        <div class="modal-form">
            <div>
                <flux:heading size="lg">Photo</flux:heading>
                <flux:text class="card-header-text">
                    Passport-style photo of {{ $worker->name }}, taken with each permit renewal.
                    JPG, PNG or WEBP, up to 2 MB. A new photo becomes the current one; earlier photos stay in Documents.
                </flux:text>
            </div>

            <div class="flex justify-center">
                <flux:avatar size="xl" :src="$worker->photoUrl()" :name="$worker->name" :initials="$worker->initials()" />
            </div>

            <flux:error name="photo" />

            @if ($worker->photo)
                <div class="text-center">
                    <flux:text size="sm">Current: {{ $worker->photo->file_name }}, uploaded {{ $worker->photo->uploaded_at->format('d M Y') }}.</flux:text>
                </div>
            @endif

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Close</flux:button>
                </flux:modal.close>

                <flux:file-upload wire:model="photo" accept="image/png,image/jpeg,image/webp">
                    <flux:button variant="primary">
                        <span wire:loading.remove wire:target="photo">{{ $worker->photo ? 'Upload new photo' : 'Upload photo' }}</span>
                        <span wire:loading wire:target="photo">Uploading…</span>
                    </flux:button>
                </flux:file-upload>
            </div>
        </div>
    </flux:modal>
</div>
