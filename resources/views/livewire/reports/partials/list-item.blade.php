{{-- One report in the list (livewire/reports/index): its code, name and description, and its module in what the
     search found ($withModule). It opens below, on the tab shown now. Shown only if it has what was searched for. --}}
@php($withModule ??= false)
<a href="{{ route('reports.index', ['report' => $item::KEY] + $keepTab) }}" x-bind:href="onSameTab(@js(route('reports.index', $item::KEY)))" wire:navigate
    wire:key="{{ $withModule ? 'found' : 'report' }}-{{ $item::KEY }}"
    @class(['report-list-item', 'report-list-wide' => $withModule, 'is-current' => $item::KEY === $report])
    @if ($item::KEY === $report) aria-current="page" @endif
    @if ($withModule) x-show="matches(texts[@js($item::KEY)])" @endif>
    <span class="report-code">{{ $item::CODE }}</span>
    <span class="report-list-text">
        <span class="report-list-name">{{ $item::NAME }}</span>
        <span class="report-list-description">{{ $item::DESCRIPTION }}</span>
    </span>
    @if ($withModule)
        <span class="report-list-module">{{ \App\Models\User::MODULES[$item::MODULE] }}</span>
    @endif
</a>
