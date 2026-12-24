{{-- The CEO's Approval requests in the sidebar: the requests waiting for their decision as its badge --}}
<div wire:poll.30s.visible>
    @php $waiting = $this->waiting; @endphp
    <flux:sidebar.item icon="clipboard-check" :href="route('notifications')" :current="$current" wire:navigate
        :badge="$waiting ? ($waiting > 99 ? '99+' : $waiting) : null" badge:color="amber"
        :aria-label="$waiting ? 'Approval Requests, '.$waiting.' waiting for your decision' : null">Approval Requests</flux:sidebar.item>
</div>
