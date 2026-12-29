{{-- VDR dashboard > Summary: a table of one of the papers (step: a VdrProgress::STEPS key) by the date it was submitted.
     Dates still waiting come first, oldest on top; past the first ten, the rest are shown on request. --}}
@php
    $rows = $this->submissions($step);
    $limit = 10;
@endphp

<flux:card size="sm" class="table-card" x-data="{ all: false }">
    <flux:heading>{{ $title }}</flux:heading>

    <flux:table bleed container:class="directors-table" class="table-compact [&_:is(td,th):not(:first-child):not(:last-child)]:px-2">
        <flux:table.columns>
            <flux:table.column>Date</flux:table.column>
            <flux:table.column align="end">Submitted</flux:table.column>
            @if ($step !== 'plks')
                <flux:table.column align="end">Processed</flux:table.column>
            @endif
            <flux:table.column align="end">Printed</flux:table.column>
            <flux:table.column align="end">Not printed</flux:table.column>
            <flux:table.column align="end">Count Day</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($rows as $row)
                <flux:table.row :key="$step.'-'.$row->date->toDateString()" class="hover-row" x-show="{{ $loop->iteration <= $limit ? 'true' : 'all' }}" :x-cloak="$loop->iteration > $limit">
                    <flux:table.cell class="tabular">{{ $row->date->format('d M Y') }}</flux:table.cell>
                    <flux:table.cell align="end" class="tabular">{{ number_format($row->submitted) }}</flux:table.cell>
                    @if ($step !== 'plks')
                        <flux:table.cell align="end" class="tabular"><span class="text-blue-700 dark:text-blue-400">{{ number_format($row->processed) }}</span></flux:table.cell>
                    @endif
                    <flux:table.cell align="end" class="tabular"><span class="text-green-700 dark:text-green-400">{{ number_format($row->printed) }}</span></flux:table.cell>
                    <flux:table.cell align="end" class="tabular">
                        @if ($row->waiting)
                            <a href="{{ $this->detailsUrl("{$step}_waiting", $row->date) }}" wire:navigate class="font-medium text-pink-700 underline underline-offset-4 dark:text-pink-400" aria-label="{{ $row->waiting }} not printed, submitted on {{ $row->date->format('d M Y') }}">{{ number_format($row->waiting) }}</a>
                        @else
                            0
                        @endif
                    </flux:table.cell>
                    <flux:table.cell align="end">
                        @if ($row->processed)
                            <x-count-day :days="$row->days" :age="$row->age" />
                        @else
                            —
                        @endif
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="6">
                        <div class="table-empty">
                            <flux:text>{{ match ($step) {
                                'cv' => 'No worker of this period has a Calling Visa printed, or waits for one.',
                                'evisa' => 'No eVisa recorded in this period. Record them on the batch page once the batch is with FWCMS.',
                                'plks' => 'No worker of this period was submitted to JIM.',
                            } }}</flux:text>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse

            @if ($rows->isNotEmpty())
                <flux:table.row key="{{ $step }}-total">
                    <flux:table.cell variant="strong">Total</flux:table.cell>
                    <flux:table.cell variant="strong" align="end" class="tabular">{{ number_format($rows->sum('submitted')) }}</flux:table.cell>
                    @if ($step !== 'plks')
                        <flux:table.cell variant="strong" align="end" class="tabular">{{ number_format($rows->sum('processed')) }}</flux:table.cell>
                    @endif
                    <flux:table.cell variant="strong" align="end" class="tabular">{{ number_format($rows->sum('printed')) }}</flux:table.cell>
                    <flux:table.cell variant="strong" align="end" class="tabular">{{ number_format($rows->sum('waiting')) }}</flux:table.cell>
                    <flux:table.cell align="end">–</flux:table.cell>
                </flux:table.row>
            @endif
        </flux:table.rows>
    </flux:table>

    @if ($rows->count() > $limit)
        <div class="mt-3">
            <flux:button size="sm" variant="filled" x-on:click="all = ! all" x-bind:aria-expanded="all">
                <span x-show="! all">Show all {{ $rows->count() }} dates</span>
                <span x-show="all" x-cloak>Show fewer</span>
            </flux:button>
        </div>
    @endif
</flux:card>
