{{-- The contractors' runaway workers (RunawayCheck), in a renewal (App\Livewire\Concerns\AsksAboutRunaways): asked about
     when told the ePass is ready, with the answer for each when given there and then; or later, in Record answers. Those
     their contractor already said are no longer with it are named only: their police report and fee are still to come.
     With more than one contractor (an outsource renewal), each worker's is named. --}}
@php
    $toAsk = $this->runawaysToAsk;
    $alreadyGone = $this->runaways->diff($toAsk);
    $runawayContractors = $this->runaways->pluck('contractor')->unique('id');
    $oneContractor = $runawayContractors->count() === 1 ? $runawayContractors->first() : null;
    $fees = \App\Support\OptionLists::cancelPermitFees();
@endphp

@if ($toAsk->isNotEmpty() || $alreadyGone->isNotEmpty())
    <flux:field>
        <flux:label>Runaway workers</flux:label>
        <flux:description>
            @if ($toAsk->isNotEmpty())
                {{ $oneContractor ? 'Ask whether each is still with '.$oneContractor->name.'.' : 'Ask each one\'s contractor whether they are still with it.' }}
            @endif
            @if ($alreadyGone->isNotEmpty())
                {{ $alreadyGone->pluck('name')->join(', ', ' and ') }}: no longer with {{ $oneContractor ? 'them' : 'their contractor' }}, the police report and Cancel Permit fee still to come.
            @endif
            <x-info about="runaway workers">
                <p>Still with them: the worker is set back to Hired.</p>
                <p>No longer with them: the contractor makes a police report and pays CLAB the Cancel Permit fee, for CLAB to cancel the permit at JIM. Then set the worker to Cancel Permit in Labour > Change Status.</p>
                <p>No answer yet: record it on the Workers tab once it comes.</p>
            </x-info>
        </flux:description>

        @if ($toAsk->isNotEmpty())
            <div @class(['item-list progress-workers', 'progress-workers-grid' => $toAsk->count() > 4])>
                @foreach ($toAsk as $worker)
                    @php $check = $worker->latestRunawayCheck; @endphp
                    <div class="item-row" wire:key="runaway-{{ $worker->id }}">
                        <div class="item-row-text">
                            <flux:text variant="strong">{{ $worker->name }}</flux:text>
                            <flux:text size="sm">
                                {{ $oneContractor ? '' : $worker->contractor->name.' · ' }}{{ $worker->passport_no }} · {{ $worker->nationality }} · Cancel Permit {{ $fees[$worker->nationality] ?? 'fee not set' }}{{ $check && ! $check->isAnswered() ? ' · Asked '.$check->asked_on->format('d M Y') : '' }}
                            </flux:text>
                        </div>
                        <div class="item-row-value">
                            <flux:select wire:model="runawayAnswers.{{ $worker->id }}" size="sm" aria-label="{{ $worker->name }}">
                                <flux:select.option value="">No answer yet</flux:select.option>
                                @foreach (\App\Models\RunawayCheck::ANSWERS as $key => $answer)
                                    <flux:select.option :value="$key">{{ $answer['label'] }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
        <flux:error name="runawayAnswers" />
    </flux:field>
@endif
