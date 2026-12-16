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
                    @php $awaitingLetter = $applications->filter(fn ($a) => $a->status() === 'awaiting_letter')->count(); @endphp
                    {{ $applications->count() }} {{ Str::plural('application', $applications->count()) }},
                    {{ $applications->filter(fn ($a) => $a->status() === 'pending')->count() }} pending approval{{ $awaitingLetter ? ", {$awaitingLetter} awaiting the signed letter" : '' }}.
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

                                {{-- The CEO approves in SKIM; the CEO's signed letter then issues the passes --}}
                                @if ($status === 'awaiting_letter')
                                    @can('edit-module', 'contractor')
                                        <flux:menu.item icon="upload" wire:click="startApprovalLetter({{ $application->id }})">Upload approval letter</flux:menu.item>
                                    @endcan
                                @elseif ($application->hasApprovalLetter())
                                    <flux:menu.item icon="file-text" :href="route('special-passes.approval-letter', $application)" target="_blank">View approval letter</flux:menu.item>
                                @endif

                                @if ($application->isOpen() && auth()->user()->can('edit-module', 'contractor'))
                                    <flux:menu.separator />
                                    <flux:menu.item icon="x" variant="danger" wire:click="cancelApplication({{ $application->id }})" wire:confirm="Cancel application {{ $application->reference_no }}? All its passes will be cancelled.">
                                        {{ in_array($status, ['pending', 'awaiting_letter'], true) ? 'Withdraw application' : 'Cancel passes' }}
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
        <div>
            <flux:heading size="lg">{{ $viewing->reference_no }}</flux:heading>
            <div class="status-now">
                <flux:badge size="sm" :color="$viewing->statusColor()">{{ $viewing->statusLabel() }}</flux:badge>
            </div>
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
                <flux:text>Approval letter</flux:text>
                @if ($viewing->hasApprovalLetter())
                    <flux:link :href="route('special-passes.approval-letter', $viewing)" target="_blank">{{ $viewing->approval_letter_name }}</flux:link>
                    <flux:text>Uploaded by {{ $viewing->approval_letter_uploaded_by }} on {{ $viewing->approval_letter_uploaded_at->format('d M Y') }}</flux:text>
                @else
                    <flux:heading>{{ in_array($viewing->status(), ['pending', 'awaiting_letter'], true) ? 'Not uploaded yet' : '—' }}</flux:heading>
                @endif
            </div>
        </div>

        <x-approval-callout :request="$viewing->approvalRequest" :next="$viewing->status() === 'awaiting_letter'" />

        @if (! $viewing->cancelled)
            <div class="flyout-actions">
                <flux:button size="sm" icon="printer" :href="route('special-passes.warning-letter', $viewing)" target="_blank">Print warning letter</flux:button>
                @if ($viewing->status() === 'awaiting_letter')
                    @can('edit-module', 'contractor')
                        <flux:button size="sm" variant="primary" icon="upload" wire:click="startApprovalLetter({{ $viewing->id }})">Upload approval letter</flux:button>
                    @endcan
                @endif
            </div>
        @endif

        <flux:separator variant="subtle" class="flyout-divider" />

        <flux:heading>Workers ({{ $viewing->passes->count() }})</flux:heading>
        <flux:table class="table-compact flyout-table">
            <flux:table.columns>
                <flux:table.column>Worker</flux:table.column>
                <flux:table.column>Passport no.</flux:table.column>
                <flux:table.column>Pass no.</flux:table.column>
                <flux:table.column>Status</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($viewing->passes as $pass)
                    <flux:table.row :key="'vp-'.$pass->id">
                        <flux:table.cell variant="strong">{{ $pass->worker_name }}</flux:table.cell>
                        <flux:table.cell>{{ $pass->passport_no }}</flux:table.cell>
                        <flux:table.cell>{{ $pass->pass_no ?? '—' }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$pass->statusColor()" inset="top bottom">{{ $pass->statusLabel() }}</flux:badge>
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif
</flux:modal>

{{-- Upload approval letter (from CLAB's CEO) --}}
<flux:modal name="approval-letter" class="save-view-modal">
    @php $approving = $this->approvingApplicationModel; @endphp
    <form wire:submit="uploadApprovalLetter" class="modal-form">
        <div>
            <flux:heading size="lg">Upload approval letter</flux:heading>
            <flux:text class="card-header-text">
                Upload the approval letter signed by CLAB's CEO{{ $approving ? ' for '.$approving->reference_no : '' }}.
                The application is approved as of the letter date, and each pass is valid for {{ \App\Models\SpecialPassApplication::VALID_DAYS }} days from then.
            </flux:text>
        </div>

        <flux:date-picker wire:model="approvalDate" label="Letter date" :max="today()->toDateString()" />

        <div>
            <flux:file-upload wire:model="approvalLetter" label="Approval letter" accept=".pdf,.jpg,.jpeg,.png">
                <flux:file-upload.dropzone heading="Drop the letter or click to browse" text="PDF, JPG or PNG, up to 10 MB" inline with-progress />
            </flux:file-upload>

            @if ($approvalLetter)
                <flux:file-item class="upload-preview" :heading="$approvalLetter->getClientOriginalName()" :size="$approvalLetter->getSize()">
                    <x-slot name="actions">
                        <flux:file-item.remove wire:click="$set('approvalLetter', null)" />
                    </x-slot>
                </flux:file-item>
            @endif
        </div>

        <div class="modal-actions">
            <flux:modal.close>
                <flux:button variant="ghost">Cancel</flux:button>
            </flux:modal.close>
            <flux:button type="submit" variant="primary">Upload and approve</flux:button>
        </div>
    </form>
</flux:modal>
