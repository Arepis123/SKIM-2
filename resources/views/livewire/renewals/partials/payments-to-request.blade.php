{{-- The workorders whose payment nobody has asked for yet ($lists, App\Support\PaymentsToRequest), on a tab of the Renewal
     dashboard ($kind: plks or outsource), or the batches, on VDR's (vdr): FOMEMA, Lanjutan or PLKS, and green card side by
     side, each opening the workorder, with a button to ask for it for those who can change the module --}}
@php $module = \App\Models\PaymentRequest::moduleOf($kind); @endphp
<flux:card size="sm" class="dashboard-span-2 flex flex-col gap-3">
    <div>
        <div class="flex items-center gap-2">
            <flux:heading>Payments to request</flux:heading>
            <x-info about="payments to request">
                @if ($kind === 'plks')
                    <p>FOMEMA: not submitted to FWCMS/JIM yet, and no FOMEMA request for the workers in the last {{ \App\Models\PaymentRequest::PAID_MONTHS }} months. Days since it was received.</p>
                    <p>Lanjutan: days since it was submitted to FWCMS/JIM.</p>
                    <p>Green card: days since it was received from JIM, or since a replacement was opened.</p>
                @elseif ($kind === 'vdr')
                    <p>FOMEMA: days since the workers arrived, until they are submitted to JIM.</p>
                    <p>PLKS: days since they were submitted to JIM.</p>
                    <p>Green card: days since their PLKS was received from JIM.</p>
                @else
                    <p>FOMEMA: days since the workers were registered on FOMEMA, or appealed.</p>
                    <p>Lanjutan: days since it was submitted to FWCMS/JIM.</p>
                    <p>Green card: days since the ePass was received, or since a replacement was opened.</p>
                @endif
            </x-info>
        </div>
        <flux:text class="card-header-text">{{ $kind === 'vdr' ? 'Batches' : 'Workorders' }} with a payment not requested yet, the longest waiting first.</flux:text>
    </div>

    <div class="grid items-start gap-6 lg:grid-cols-3">
        @foreach ($lists as $list => $waiting)
            <div class="flex min-w-0 flex-col gap-2" wire:key="to-request-{{ $kind }}-{{ $list }}">
                <div class="flex items-center gap-2">
                    <flux:heading level="3">{{ $waiting['label'] }}</flux:heading>
                    <flux:badge size="sm" :color="$waiting['total'] ? 'amber' : 'zinc'">{{ number_format($waiting['total']) }}</flux:badge>
                </div>

                <div class="due-list">
                    @forelse ($waiting['rows'] as $row)
                        <div class="due-row" wire:key="to-request-{{ $row['key'] }}">
                            <div class="due-row-text">
                                <div class="flex items-center gap-2">
                                    <flux:link :href="$row['url']" variant="ghost" class="text-sm" wire:navigate>{{ $row['workorder_no'] }}</flux:link>
                                    @if ($row['note'])
                                        <flux:badge size="sm">{{ $row['note'] }}</flux:badge>
                                    @endif
                                </div>
                                <flux:text size="sm" class="truncate" :title="$row['text']">{{ $row['text'] }}</flux:text>
                                <flux:text size="sm">{{ $row['workers'] }} {{ str('worker')->plural($row['workers']) }}{{ $row['since'] ? ' · '.\App\Support\WorkToDo::waited($row['since']) : '' }}</flux:text>
                            </div>
                            @can('edit-module', $module)
                                <flux:button size="sm" class="flex-none" :href="$row['request_url']" :aria-label="'Request '.$waiting['label'].' payment for '.$row['workorder_no']" wire:navigate>Request</flux:button>
                            @endcan
                        </div>
                    @empty
                        <flux:text class="px-2">Nothing to request.</flux:text>
                    @endforelse
                </div>

                @if ($waiting['total'] > \App\Support\PaymentsToRequest::SHOWN)
                    @php $whole = in_array("{$kind}.{$list}", $this->wholeLists, true); @endphp
                    <div>
                        <flux:button variant="subtle" size="sm" inset="left" wire:click="toggleList('{{ $kind }}', '{{ $list }}')">
                            {{ $whole ? 'Show fewer' : 'Show all '.number_format($waiting['total']) }}
                        </flux:button>
                    </div>
                @endif
            </div>
        @endforeach
    </div>
</flux:card>
