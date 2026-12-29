{{-- Choosing workers from the candidates (PicksVdrBiodata). Needs $workorder and $country. Someone missing is added in
     VDR > Candidates, in a tab of its own: back here, the list is read again. --}}
@php
    $left = $workorder->quotaLeft();
    $selected = count($biodataIds);
    $candidates = $this->candidates;
    $full = $selected >= $left;
    $tradeNames = \App\Support\OptionLists::names('work-trades');
@endphp

<div class="card-header" x-data x-on:visibilitychange.document="document.hidden || $wire.refreshCandidates()">
    <div>
        <flux:heading>Workers{{ $country ? ' from '.$country : '' }}</flux:heading>
        <flux:text class="card-header-text">
            @if ($country)
                {{ $workorder->contractor->name }}'s own candidates (OWN) and CLAB's (CLAB), not applied for yet.
                @can('edit-module', 'vdr')
                    Someone missing? Add them in <flux:link :href="route('vdr.candidates.index')" target="_blank">Candidates</flux:link>.
                @endcan
            @else
                Choose the batch's country to see the candidates.
            @endif
        </flux:text>
    </div>

    @if ($country)
        <flux:input wire:model.live.debounce.300ms="biodataSearch" icon="search" size="sm" placeholder="Search name or passport" clearable class="worker-search" />
    @endif
</div>

{{-- The quota as it will stand: every worker selected uses a place --}}
<div class="approval-callout">
    @if ($problem = $workorder->quotaProblem())
        <flux:callout variant="danger" icon="ticket" :heading="$problem" />
    @else
        <flux:callout :color="$selected > $left ? 'red' : ($full && $selected ? 'amber' : 'sky')" icon="ticket"
            :heading="$selected.' of '.$left.' '.str('place')->plural($left).' left in the quota selected'"
            :text="$workorder->quotaApproved().' approved, '.$workorder->quotaUsed().' applied for so far. '.($selected > $left
                ? 'Take out '.($selected - $left).' to stay within the quota.'
                : ($full ? 'The quota will be used up after this batch.' : max(0, $left - $selected).' will be left after this batch.'))" />
    @endif
</div>

<flux:error name="biodataIds" class="worker-error" />
<flux:error name="biodataIds.*" class="worker-error" />

@if ($country)
    <flux:checkbox.group wire:model.live="biodataIds">
        <flux:table bleed container:class="directors-table" class="table-compact">
            <flux:table.columns>
                <flux:table.column class="check-col">
                    @if ($candidates->count() && $candidates->count() <= $left)
                        <flux:checkbox.all aria-label="Select all workers" />
                    @endif
                </flux:table.column>
                <flux:table.column>Worker</flux:table.column>
                <flux:table.column>Passport no.</flux:table.column>
                <flux:table.column>Biodata</flux:table.column>
                <flux:table.column>Recruiter</flux:table.column>
                <flux:table.column>Trade</flux:table.column>
                <flux:table.column>Received</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($candidates as $candidate)
                    @php $checked = in_array((string) $candidate->id, $biodataIds, true); @endphp
                    <flux:table.row :key="'bio-'.$candidate->id" class="hover-row">
                        <flux:table.cell class="check-col">
                            <flux:checkbox :value="(string) $candidate->id" :disabled="! $checked && $full" aria-label="Select {{ $candidate->name }}" />
                        </flux:table.cell>
                        <flux:table.cell variant="strong">{{ $candidate->name }}</flux:table.cell>
                        <flux:table.cell>{{ $candidate->passport_no }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$candidate->type === 'own' ? 'blue' : 'teal'" inset="top bottom">{{ $candidate->typeLabel() }}</flux:badge>
                        </flux:table.cell>
                        <flux:table.cell>{{ $candidate->recruiter?->name ?? '—' }}</flux:table.cell>
                        <flux:table.cell>{{ $tradeNames[$candidate->trade] ?? $candidate->trade ?? '—' }}</flux:table.cell>
                        <flux:table.cell>{{ $candidate->received_at->format('d M Y') }}</flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="7">
                            <div class="table-empty">
                                <flux:heading>No candidates found</flux:heading>
                                <flux:text>{{ $biodataSearch !== '' ? 'Try a different search.' : 'No candidate from '.$country.' is waiting for a batch.' }}</flux:text>
                                @can('edit-module', 'vdr')
                                    <flux:button size="sm" :href="route('vdr.candidates.create')" target="_blank">Add candidate</flux:button>
                                @endcan
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:checkbox.group>

    @if ($this->candidateCount > $candidates->count())
        <div class="flex items-center justify-between gap-3 px-4 py-3">
            <flux:text size="sm">Showing {{ number_format($candidates->count()) }} of {{ number_format($this->candidateCount) }} candidates. Search to find someone sooner.</flux:text>
            <flux:button size="sm" wire:click="showMoreCandidates">Show {{ min($this::CANDIDATES_PAGE, $this->candidateCount - $candidates->count()) }} more</flux:button>
        </div>
    @endif
@endif
