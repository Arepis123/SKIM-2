{{-- Special Pass tab: the contractor's special pass applications --}}
@php
    $applications = $contractor->specialPassApplications()->withCount('passes')->get();
    $viewing = $this->specialPassApplication();
@endphp

<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Special pass applications</flux:heading>
            <flux:text class="card-header-text">
                {{-- Counts only when there is something to count: the empty state below says the rest. --}}
                @if ($applications->isNotEmpty())
                    {{ $applications->count() }} {{ Str::plural('application', $applications->count()) }},
                    {{ $applications->filter(fn ($a) => $a->status() === 'pending')->count() }} pending approval.
                @endif
                Each approved pass is valid for {{ \App\Models\SpecialPassApplication::VALID_DAYS }} days.
            </flux:text>
        </div>

        @can('edit-module', 'contractor')
            <flux:button size="sm" variant="primary" icon="plus" :href="route('contractors.special-passes.create', $contractor)" wire:navigate>
                New application
            </flux:button>
        @endcan
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column>No.</flux:table.column>
            <flux:table.column>Reference</flux:table.column>
            <flux:table.column align="end">Workers</flux:table.column>
            <flux:table.column>Reason</flux:table.column>
            <flux:table.column>Application date</flux:table.column>
            <flux:table.column>Approval date</flux:table.column>
            <flux:table.column>Expires</flux:table.column>
            <flux:table.column>Status</flux:table.column>
            <flux:table.column align="end"><span class="sr-only">Actions</span></flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($applications as $application)
                @php $status = $application->status(); @endphp
                <flux:table.row :key="'spa-'.$application->id" class="hover-row">
                    <flux:table.cell class="tabular">{{ $loop->iteration }}</flux:table.cell>
                    <flux:table.cell variant="strong">
                        <flux:link as="button" variant="ghost" wire:click="viewApplication({{ $application->id }})">{{ $application->reference_no }}</flux:link>
                    </flux:table.cell>
                    <flux:table.cell align="end" class="tabular">{{ $application->passes_count }}</flux:table.cell>
                    <flux:table.cell>{{ $application->reason }}</flux:table.cell>
                    <flux:table.cell>{{ $application->applied_at->format('d M Y') }}</flux:table.cell>
                    <flux:table.cell>{{ $application->approved_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $application->expiresAt()?->format('d M Y') ?? '—' }}</flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$application->statusColor()" inset="top bottom">{{ $application->statusLabel() }}</flux:badge>
                    </flux:table.cell>
                    <flux:table.cell align="end">
                        <flux:dropdown position="bottom" align="end">
                            <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $application->reference_no }}" />
                            <flux:menu>
                                <flux:menu.item icon="eye" wire:click="viewApplication({{ $application->id }})">View workers</flux:menu.item>
                                @if (! $application->cancelled)
                                    <flux:menu.item icon="printer" :href="route('special-passes.warning-letter', $application)" target="_blank">Print warning letter</flux:menu.item>
                                @endif

                                {{-- The CEO approves in SKIM, which issues the passes; the signed letter uploaded before then can still be opened --}}
                                @if ($application->hasApprovalLetter())
                                    <flux:menu.item icon="file-text" :href="route('special-passes.approval-letter', $application)" target="_blank">View approval letter</flux:menu.item>
                                @endif

                                @if ($application->isOpen() && auth()->user()->can('edit-module', 'contractor'))
                                    <flux:menu.separator />
                                    <flux:menu.item icon="x" variant="danger" wire:click="cancelApplication({{ $application->id }})" wire:confirm="Cancel application {{ $application->reference_no }}? All its passes will be cancelled.">
                                        {{ $status === 'pending' ? 'Withdraw application' : 'Cancel passes' }}
                                    </flux:menu.item>
                                @endif
                            </flux:menu>
                        </flux:dropdown>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="9">
                        <div class="table-empty">
                            <flux:heading>No special pass applications</flux:heading>
                            <flux:text>Apply for one or more of this contractor's workers.</flux:text>                
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>

{{-- Application details --}}
<flux:modal name="special-pass-application" variant="flyout" class="application-flyout">
    @if ($viewing)
        {{-- No status here: the applications list shows it --}}
        <div>
            <flux:heading size="lg">{{ $viewing->reference_no }}</flux:heading>
        </div>

        <div>
            <div>
                <flux:text>Reason</flux:text>
                <flux:heading>{{ $viewing->reason }}</flux:heading>
            </div>
            <div>
                <flux:text>Application date</flux:text>
                <flux:heading>{{ $viewing->applied_at->format('d M Y') }}</flux:heading>
            </div>
            <div>
                <flux:text>Approval date</flux:text>
                <flux:heading>{{ $viewing->approved_at?->format('d M Y') ?? '—' }}</flux:heading>
            </div>
            <div>
                <flux:text>Expires</flux:text>
                <flux:heading>{{ $viewing->expiresAt()?->format('d M Y') ?? '—' }}</flux:heading>
            </div>
            <div>
                <flux:text>Applied by</flux:text>
                <flux:heading>{{ $viewing->applied_by }}</flux:heading>
            </div>
            <div>
                {{-- Who approved it in SKIM, or why the CEO rejected it --}}
                @if ($viewing->status() === 'rejected')
                    <flux:text>Rejection reason</flux:text>
                    <flux:heading>{{ $viewing->approvalRequest?->decision_note ?? '—' }}</flux:heading>
                @else
                    <flux:text>Approved by</flux:text>
                    <flux:heading>{{ $viewing->approved_at ? ($viewing->approvalRequest?->decider?->name ?? '—') : '—' }}</flux:heading>
                @endif
            </div>
        </div>

        @if (! $viewing->cancelled)
            <div class="flyout-actions">
                <flux:button size="sm" icon="printer" :href="route('special-passes.warning-letter', $viewing)" target="_blank">Print warning letter</flux:button>
            </div>
        @endif

        <flux:separator variant="subtle" class="flyout-divider" />

        <flux:heading>Workers ({{ $viewing->passes->count() }})</flux:heading>
        <flux:table class="table-compact flyout-table">
            <flux:table.columns>
                <flux:table.column>Worker</flux:table.column>
                <flux:table.column>Passport no.</flux:table.column>
                <flux:table.column>Pass no.</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($viewing->passes as $pass)
                    <flux:table.row :key="'vp-'.$pass->id">
                        <flux:table.cell variant="strong">
                            {{ $pass->worker_name }}
                            {{-- The PLKS renewal the pass is linked to: opened from here by staff who open Renewal --}}
                            @foreach ($pass->renewalWorkers as $line)
                                <flux:text size="sm" wire:key="vp-renewal-{{ $line->id }}">
                                    PLKS renewal
                                    @can('module', 'renewal')
                                        <flux:link :href="route('renewals.show', ['renewal' => $line->renewal, 'tab' => 'workers'])" wire:navigate>{{ $line->renewal->workorder_no }}</flux:link>
                                    @else
                                        {{ $line->renewal->workorder_no }}
                                    @endcan
                                </flux:text>
                            @endforeach
                        </flux:table.cell>
                        <flux:table.cell>{{ $pass->passport_no }}</flux:table.cell>
                        <flux:table.cell>{{ $pass->pass_no ?? '—' }}</flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif
</flux:modal>
