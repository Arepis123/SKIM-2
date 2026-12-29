<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Contractor'],
        ['label' => 'All Contractors', 'href' => route('contractors.index')],
        ['label' => 'Contractor Details'],
    ]" />

    {{-- Header --}}
    <div class="list-header">
        <div>
            <flux:heading size="xl">Contractor Details</flux:heading>
            {{-- Who this page is about: visible on every tab --}}
            <div class="identity-line">
                <flux:text variant="strong">{{ $contractor->name }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text variant="strong">{{ $contractor->clab_id }}</flux:text>
                <flux:badge size="sm" :color="$contractor->statusColor()">{{ $contractor->statusLabel() }}</flux:badge>
            </div>
        </div>

        {{-- CLAB's own record isn't a contractor: nothing to edit or change --}}
        @if (! $contractor->isClab() && auth()->user()->can('edit-module', 'contractor'))
            <flux:dropdown position="bottom" align="end">
                <flux:button icon:trailing="chevron-down">Actions</flux:button>
                <flux:menu>
                    <flux:menu.item icon="pencil" :href="route('contractors.edit', $contractor)" wire:navigate>Edit contractor</flux:menu.item>
                    <flux:menu.item icon="refresh-cw" :href="route('contractors.change-status', ['contractor' => $contractor->id])" wire:navigate>Change status</flux:menu.item>
                </flux:menu>
            </flux:dropdown>
        @endif
    </div>


    {{-- Key figures --}}
    @php
        $cidbTone = \App\Models\Contractor::expiryTone($contractor->cidb_expires_at);
        $memberTone = \App\Models\Contractor::expiryTone($contractor->membership_expires_at);
        $expiryText = fn ($date, $tone) => match (true) {
            ! $date => 'No expiry date yet',
            $tone === 'expired' => 'Expired '.$date->format('d M Y'),
            default => 'Expires '.$date->format('d M Y'),
        };
    @endphp
    <flux:card class="stat-strip">
        <x-stat label="Workers" icon="users" color="blue" :value="number_format($contractor->workers)">
            {{ $contractor->isClab() ? 'Held by CLAB' : 'On record with CLAB' }}
        </x-stat>

        <x-stat label="CIDB grade" icon="badge-check" color="violet" :value="$contractor->cidb_grade" :tone="$cidbTone">
            {{ $expiryText($contractor->cidb_expires_at, $cidbTone) }}
        </x-stat>

        <x-stat label="CLAB membership" icon="id-card" color="teal" :value="$contractor->membershipLabel()" :tone="$memberTone">
            {{ $expiryText($contractor->membership_expires_at, $memberTone) }}
        </x-stat>

        {{-- Special passes: every application the contractor has made, and how many are in force --}}
        @php
            $applications = $contractor->specialPassApplications;
            $activeApplications = $applications->filter(fn ($a) => in_array($a->status(), ['active', 'expiring'], true))->count();
        @endphp
        <x-stat label="Special pass applications" icon="id-card-lanyard" color="amber" :value="$applications->count()">
            {{ $activeApplications ? $activeApplications.' active now' : 'None active now' }}
        </x-stat>
    </flux:card>

    {{-- CLAB's own record (Contractor::CLAB_ID): not a contractor, and left out of contractor lists and counts --}}
    @if ($contractor->isClab())
        <div class="approval-callout" x-data="{ open: true }" x-show="open">
            <flux:callout icon="building" heading="This is CLAB's own record, not a contractor"
                text="Workers returned to CLAB by local transfer are held here until a new contractor takes them by a transfer from CLAB. It is left out of contractor lists and counts.">
                <x-slot name="controls">
                    <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
                </x-slot>
            </flux:callout>
        </div>
    @endif

    {{-- Tabs --}}
    @php
        // Tab badges flag work waiting on staff, not general counts.
        // Waiting for approval (which issues the passes), or a draft to put right and send again.
        $pendingPasses = $contractor->specialPassApplications()->whereNull('approved_at')->where('cancelled', false)->where('approval_status', '!=', 'rejected')->count();
        $pendingDocs = $contractor->documents->where('status', 'pending')->count();
    @endphp
    <flux:tab.group class="detail-tabs">
        <flux:tabs wire:model.live="tab" scrollable>
            <flux:tab name="overview">Overview</flux:tab>
            <flux:tab name="membership">Membership</flux:tab>
            <flux:tab name="status">Status</flux:tab>
            <flux:tab name="special-pass">
                Special Pass
                @if ($pendingPasses)
                    <flux:badge size="sm" color="amber" class="tab-count">{{ $pendingPasses }}</flux:badge>
                @endif
            </flux:tab>
            <flux:tab name="workers">Workers</flux:tab>
            <flux:tab name="documents">
                Documents
                @if ($pendingDocs)
                    <flux:badge size="sm" color="amber" class="tab-count">{{ $pendingDocs }}</flux:badge>
                @endif
            </flux:tab>
        </flux:tabs>

        <flux:tab.panel name="overview" class="tab-panel">
            <div class="detail-grid">
                <flux:card size="sm">
                    <flux:heading>Company</flux:heading>
                    <div>
                        <div>
                            <flux:text>Company name</flux:text>
                            <flux:heading>{{ $contractor->name }}</flux:heading>
                        </div>

                        <div>
                            <flux:text>CLAB ID</flux:text>
                            <flux:heading>{{ $contractor->clab_id }}</flux:heading>
                        </div>

                        <div>
                            <flux:text>Email</flux:text>
                            <flux:heading>{{ $contractor->email ?? '—' }}</flux:heading>
                        </div>

                        <div>
                            <flux:text>Person in charge</flux:text>
                            <flux:heading>{{ $contractor->pic_name }}</flux:heading>
                        </div>

                        <div>
                            <flux:text>PIC phone</flux:text>
                            <flux:heading>{{ $contractor->phone }}</flux:heading>
                        </div>

                        <div>
                            <flux:text>SSM no.</flux:text>
                            <flux:heading>{{ $contractor->ssm_no }}</flux:heading>
                        </div>

                        <div class="sm:col-span-2">
                            <flux:text>Address</flux:text>
                            <flux:heading>{{ implode(', ', $contractor->hqAddressLines()) }}</flux:heading>
                        </div>

                        <div>
                            <flux:text>CIDB grade</flux:text>
                            <flux:heading>{{ $contractor->cidb_grade }}</flux:heading>
                        </div>

                        <div>
                            <flux:text>CIDB category</flux:text>
                            <div>
                                @forelse ($contractor->categories() as $code => $name)
                                    <flux:badge size="sm">{{ $code }} – {{ $name }}</flux:badge>
                                @empty
                                    <flux:heading>—</flux:heading>
                                @endforelse
                            </div>
                        </div>

                        <div>
                            <flux:text>Specialization</flux:text>
                            <div>
                                @forelse ($contractor->specializations() as $code => $name)
                                    <flux:badge size="sm">{{ $code }} – {{ $name }}</flux:badge>
                                @empty
                                    <flux:heading>—</flux:heading>
                                @endforelse
                            </div>
                        </div>

                    </div>
                </flux:card>

                <flux:card size="sm" class="activity-card">
                    @php $activity = $this->activity(); @endphp
                    <div class="card-header">
                        <flux:heading>Activity</flux:heading>
                        <flux:modal.trigger name="activity-log">
                            <flux:button variant="subtle" size="xs" inset="top bottom right">View more</flux:button>
                        </flux:modal.trigger>
                    </div>
                    <flux:timeline align="start" class="activity">
                        @foreach (array_slice($activity, 0, 6) as $event)
                            <flux:timeline.item>
                                <flux:timeline.indicator :color="($event['alert'] ?? false) ? 'red' : null">
                                    <flux:icon :name="$event['icon']" variant="micro" />
                                </flux:timeline.indicator>
                                <flux:timeline.content>
                                    <div class="activity-row">
                                        <flux:text variant="strong">{{ $event['title'] }}</flux:text>
                                        <flux:text>{{ $event['date']->format('d M Y') }}</flux:text>
                                    </div>
                                </flux:timeline.content>
                            </flux:timeline.item>
                        @endforeach
                    </flux:timeline>
                </flux:card>
            </div>

            {{-- Directors, as registered with SSM. SKIM keeps contact details only (no position, shares or appointment date). --}}
            @php $directors = $contractor->directors; @endphp
            <flux:card size="sm" class="table-card">
                <div class="card-header">
                    <div>
                        <flux:heading>Directors</flux:heading>
                        <flux:text class="card-header-text">
                            {{ $directors->count() }} {{ Str::plural('director', $directors->count()) }} registered with SSM.
                        </flux:text>
                    </div>
                </div>

                <flux:table bleed container:class="directors-table" class="table-compact">
                    <flux:table.columns>
                        <flux:table.column>Name</flux:table.column>
                        <flux:table.column>IC no.</flux:table.column>
                        <flux:table.column>Phone</flux:table.column>
                        <flux:table.column>Email</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @forelse ($directors as $director)
                            <flux:table.row :key="$director->id" class="hover-row">
                                <flux:table.cell variant="strong">{{ $director->name }}</flux:table.cell>
                                <flux:table.cell>{{ $director->ic_no }}</flux:table.cell>
                                <flux:table.cell>{{ $director->phone ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $director->email ?? '—' }}</flux:table.cell>
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell colspan="4">
                                    <div class="table-empty">
                                        <flux:heading>No directors on record</flux:heading>
                                        <flux:text>Director details from SSM will appear here.</flux:text>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </flux:card>
        </flux:tab.panel>

        <flux:tab.panel name="membership" class="tab-panel">
            @include('livewire.contractors.tabs.membership')
        </flux:tab.panel>

        <flux:tab.panel name="status" class="tab-panel">
            @include('livewire.contractors.tabs.status')
        </flux:tab.panel>

        <flux:tab.panel name="special-pass" class="tab-panel">
            @include('livewire.contractors.tabs.special-pass')
        </flux:tab.panel>

        <flux:tab.panel name="workers" class="tab-panel">
            @include('livewire.contractors.tabs.workers')
        </flux:tab.panel>

        <flux:tab.panel name="documents" class="tab-panel">
            @include('livewire.contractors.tabs.documents')
        </flux:tab.panel>
    </flux:tab.group>

    {{-- Full activity log --}}
    <flux:modal name="activity-log" variant="flyout" class="activity-flyout">
        <div>
            <flux:heading size="lg">Activity</flux:heading>
            <flux:text class="card-header-text">{{ $contractor->name }} · {{ $contractor->clab_id }}</flux:text>
        </div>

        <flux:timeline align="start" class="activity-full">
            @foreach ($activity as $event)
                <flux:timeline.item>
                    <flux:timeline.indicator :color="($event['alert'] ?? false) ? 'red' : null">
                        <flux:icon :name="$event['icon']" variant="micro" />
                    </flux:timeline.indicator>
                    <flux:timeline.content>
                        <flux:heading>{{ $event['title'] }}</flux:heading>
                        <flux:text>{{ $event['text'] }}</flux:text>
                        <flux:text size="sm" class="activity-date tabular">{{ $event['date']->format('d M Y') }}</flux:text>
                    </flux:timeline.content>
                </flux:timeline.item>
            @endforeach
        </flux:timeline>
    </flux:modal>
</div>
