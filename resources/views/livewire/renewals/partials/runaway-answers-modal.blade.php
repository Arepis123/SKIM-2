{{-- The contractors' answers about their runaway workers, once they give them (App\Livewire\Concerns\AsksAboutRunaways) --}}
<flux:modal name="runaway-answers" class="save-view-modal">
    @if ($this->runawayRenewal()->asksAboutRunaways() && $this->runawaysToAsk->isNotEmpty())
        @php $askedContractors = $this->runaways->pluck('contractor')->unique('id'); @endphp
        <form wire:submit="saveRunawayAnswers" class="modal-form">
            <div>
                <flux:heading size="lg">Record {{ $askedContractors->count() === 1 ? $askedContractors->first()->name.'\'s answers' : 'the contractors\' answers' }}</flux:heading>
                <flux:text class="card-header-text">Whether each runaway worker is still with them. One with no answer yet waits for it.</flux:text>
            </div>

            @include('livewire.renewals.partials.runaway-answers')
            <flux:date-picker wire:model="actionDate" label="Date answered" :max="today()->toDateString()" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Record answers</flux:button>
            </div>
        </form>
    @endif
</flux:modal>
