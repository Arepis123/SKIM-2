{{-- Skill tab: trade and skill accreditation (SKK), CIDB Green Card and biometric registration --}}
@php
    $greenCardTone = \App\Models\Contractor::expiryTone($worker->green_card_expires_at);
    [$greenCardColor, $greenCardState] = match (true) {
        ! $worker->green_card_no => ['zinc', 'Not registered'],
        $greenCardTone === 'expired' => ['red', 'Expired'],
        $greenCardTone === 'soon' => ['amber', 'Expiring'],
        default => ['green', 'Valid'],
    };
@endphp

<flux:card size="sm">
    <div class="card-header">
        <div>
            <flux:heading>Trade and skill</flux:heading>
            <flux:text class="card-header-text">The worker's trade, and the CIDB skill competency certificate (SKK) if accredited.</flux:text>
        </div>

        @can('edit-module', 'labour')
            <flux:button size="sm" variant="ghost" icon="pencil" inset="top bottom" :href="route('labour.workers.edit', ['worker' => $worker, 'section' => 'skill'])" wire:navigate aria-label="Edit trade and skill">Edit</flux:button>
        @endcan
    </div>
    <div>
        <div>
            <flux:text>Work trade</flux:text>
            <flux:heading>{{ $worker->workTradeLabel() ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Skill certificate (SKK)</flux:text>
            <flux:badge size="sm" :color="$worker->scc_ref_no ? 'green' : 'zinc'">{{ $worker->scc_ref_no ? 'Accredited' : 'Not accredited' }}</flux:badge>
        </div>

        <div>
            <flux:text>Date accredited</flux:text>
            <flux:heading>{{ $worker->scc_accredited_at?->format('d M Y') ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Certificate ref. no.</flux:text>
            <flux:heading>{{ $worker->scc_ref_no ?? '—' }}</flux:heading>
        </div>
    </div>
</flux:card>

<flux:card size="sm">
    <div class="card-header">
        <div>
            <flux:heading>CIDB Green Card</flux:heading>
            <flux:text class="card-header-text">CIDB registration for construction personnel, needed to work on site.</flux:text>
        </div>

        @can('edit-module', 'labour')
            <flux:button size="sm" variant="ghost" icon="pencil" inset="top bottom" :href="route('labour.workers.edit', ['worker' => $worker, 'section' => 'green_card'])" wire:navigate aria-label="Edit CIDB Green Card">Edit</flux:button>
        @endcan
    </div>
    <div>
        <div>
            <flux:text>Card no.</flux:text>
            <flux:heading>{{ $worker->green_card_no ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Status</flux:text>
            <flux:badge size="sm" :color="$greenCardColor">{{ $greenCardState }}</flux:badge>
        </div>

        <div>
            <flux:text>Expiry</flux:text>
            <x-expiry-date :date="$worker->green_card_expires_at" field />
        </div>

        <div>
            <flux:text>Biometric</flux:text>
            <flux:badge size="sm" :color="$worker->biometric_registered ? 'green' : 'zinc'">{{ $worker->biometric_registered ? 'Registered' : 'Not registered' }}</flux:badge>
        </div>
    </div>
</flux:card>
