{{-- In a renewal's callout stack: contractors asked about their runaway workers who haven't answered for some yet
     (App\Livewire\Concerns\AsksAboutRunaways) --}}
@if (($awaitingRunaways = $this->awaitingRunaways)->isNotEmpty())
    @php
        $awaitedContractors = $awaitingRunaways->pluck('contractor')->unique('id');
        $whose = $awaitedContractors->count() === 1 ? $awaitedContractors->first()->name.'\'s answer' : 'the contractors\' answers';
    @endphp
    <div class="approval-callout">
        <flux:callout color="amber" icon="user-x" :heading="'Awaiting '.$whose.' · '.($awaitingRunaways->count() <= 3 ? $awaitingRunaways->pluck('name')->join(', ', ' and ') : $awaitingRunaways->count().' runaway workers')" inline>
            <flux:callout.text>
                Asked whether {{ $awaitingRunaways->count() === 1 ? 'this runaway worker is' : 'these runaway workers are' }} still with them on {{ $awaitingRunaways->map(fn ($worker) => $worker->latestRunawayCheck->asked_on)->min()->format('d M Y') }}.
                <x-info about="the runaway workers">
                    <p>Record each answer once it comes. Still with them: the worker is set back to Hired.</p>
                    <p>No longer with them: the contractor makes a police report and pays CLAB the Cancel Permit fee, for CLAB to cancel the permit at JIM.</p>
                </x-info>
            </flux:callout.text>
            @if ($editsRenewals)
                <x-slot name="actions">
                    <flux:button size="sm" wire:click="startRunawayAnswers">Record answers</flux:button>
                </x-slot>
            @endif
        </flux:callout>
    </div>
@endif
