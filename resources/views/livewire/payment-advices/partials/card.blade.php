{{-- The payment advice of a PLKS renewal or a VDR batch ($record, HasPaymentAdvices), on its Documents & Payment tab: issue it,
     or use one issued before there was an application; then where it stands, to print, correct or withdraw (ChangesPaymentAdvices) --}}
@php
    $what = $record->advisedAs();
    $advice = $record->currentAdvice();
    $noNeed = $advice ? null : $record->needsNoAdvice();
    $work = $noNeed ? null : $record->advisedWork();
    $problem = $advice ? null : $work?->problem();
    $edits = auth()->user()->can('edit-module', $record::MODULE);
    $toUse = $edits ? $record->advicesToUse() : collect();
    $changes = $advice?->canBeChangedInModuleBy(auth()->user()) ?? false;
    $rm = fn ($amount) => 'RM '.number_format((float) $amount, 2);
    $pages = $record::MODULE === 'vdr' ? 'vdr.advices' : 'renewals.advices';
@endphp
<flux:card size="sm">
    <div class="card-header">
        <div>
            <flux:heading>Payment advice</flux:heading>
            <flux:text class="card-header-text">
                {{ match (true) {
                    $advice?->isWaiting() => 'What the contractor was asked to pay. Once it is paid, Finance issue the receipt from it, and its no. is filled in on the '.$what.'.',
                    $advice !== null => 'What the contractor was asked to pay.',
                    $noNeed !== null => $noNeed.' It needs no payment advice.',
                    $problem !== null => $problem,
                    default => 'What the contractor is to pay, with every fee worked out by SKIM. Print it for them; Finance issue the receipt once it is paid.',
                } }}
            </flux:text>
        </div>
        @if ($advice)
            <flux:badge size="sm" :color="$advice->statusColor()">{{ $advice->statusLabel() }}</flux:badge>
        @elseif ($noNeed)
            <flux:badge size="sm">Not needed</flux:badge>
        @elseif ($problem)
            <flux:badge size="sm" color="amber">Can't be issued yet</flux:badge>
        @elseif ($edits)
            <flux:button size="sm" :href="route($pages.'.create', [$what => $record->id])" wire:navigate>Issue payment advice</flux:button>
        @endif
    </div>

    @if ($advice || $toUse->isNotEmpty())
        <div class="item-list">
            @if ($advice)
                <div class="item-row" wire:key="advice-{{ $advice->id }}">
                    <div class="item-row-text">
                        <flux:text variant="strong">
                            @can('module', 'finance')
                                <flux:link :href="route('finance.advices.show', $advice)" variant="ghost" wire:navigate>{{ $advice->advice_no }}</flux:link>
                            @else
                                {{ $advice->advice_no }}
                            @endcan
                            · {{ $rm($advice->total) }}
                        </flux:text>
                        <flux:text size="sm">
                            {{ $advice->workersLabel() }} · issued on {{ $advice->issued_on->format('d M Y') }} by {{ $advice->created_by_name }}
                            @if ($advice->receipt)
                                · paid with receipt {{ $advice->receipt->receipt_no }} on {{ $advice->receipt->received_on->format('d M Y') }}
                            @endif
                        </flux:text>
                    </div>
                    <div class="flex flex-wrap justify-end gap-2">
                        @if ($changes)
                            <flux:button size="sm" wire:click="startWithdrawAdvice({{ $advice->id }})">Withdraw</flux:button>
                            <flux:button size="sm" :href="route($pages.'.edit', $advice)" wire:navigate>Edit</flux:button>
                        @endif
                        <flux:button size="sm" :href="route('finance.advices.print', $advice)" target="_blank">Print</flux:button>
                    </div>
                </div>
            @endif

            {{-- Issued to the contractor before there was an application: one of them may be for this one --}}
            @foreach ($toUse as $candidate)
                <div class="item-row" wire:key="use-advice-{{ $candidate->id }}">
                    <div class="item-row-text">
                        <flux:text variant="strong">{{ $candidate->advice_no }} · {{ $rm($candidate->total) }} · {{ $candidate->statusLabel() }}</flux:text>
                        <flux:text size="sm">
                            Issued to this contractor on {{ $candidate->issued_on->format('d M Y') }} for {{ $candidate->workersLabel() ?? 'no number of workers' }}, before there was an application.
                            @unless ($work->matches($candidate->workers_count, $candidate->country))
                                This {{ $what }} has {{ $work->label() }}.
                            @endunless
                        </flux:text>
                    </div>
                    <div>
                        <flux:button size="sm" wire:click="useAdvice({{ $candidate->id }})">Use for this {{ $what }}</flux:button>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    {{-- The workers changed after it was issued, so it asks for the wrong amount --}}
    @if ($advice && ! $record->hasEnded() && ! $work->matches($advice->workers_count, $advice->country))
        <div class="card-form">
            <flux:callout color="amber" icon="triangle-exclamation-point"
                :heading="'It is for '.($advice->workersLabel() ?? 'no number of workers').', but the '.$what.' has '.$work->label()"
                :text="$advice->isWaiting() ? 'Withdraw it and issue a new one, so that the contractor pays the right amount.' : 'It is paid already: tell Finance about the difference.'" />
        </div>
    @endif
</flux:card>
