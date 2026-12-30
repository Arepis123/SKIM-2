<?php

namespace App\Livewire\Reports;

use App\Models\ActivityLog;
use App\Models\User;
use App\Support\Reports\Report;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Report (the menu's Report page): across the top, laid out as Configuration, the modules the user opens on the left
 * and the reports of the one picked on the right, by code; below, the report picked, a page at a time, with its
 * filters, to print or export for Excel, as the report viewer the user showed (20 Dec 2026).
 * Reports: App\Support\Reports\Report.
 */
#[Layout('layouts.app')]
class Index extends Component
{
    use WithPagination;

    /** The report shown (a Report::KEY), or null before one is picked. */
    #[Locked]
    public ?string $report = null;

    /** The module whose reports are listed first (?module=), a User::MODULES key; none for the open report's, or the first of the user's. */
    #[Locked]
    #[Url(except: '')]
    public string $module = '';

    /** @var array<string, mixed> the report's filters, by its fields' keys */
    #[Url]
    public array $filters = [];

    /** Its rows ("table", the Report tab) or its charts ("charts", the Visualisation tab), with the same filters. */
    #[Url(except: 'table')]
    public string $tab = 'table';

    public function mount(?string $report = null): void
    {
        if ($report === null) {
            $this->authorizeModule();

            return;
        }

        $this->report = $report;
        $this->authorizeReport();
        $this->filters = $this->definition()->filters;
    }

    /** Checked again on every request: Super Admin may have taken the module away since the page opened. */
    public function hydrate(): void
    {
        if ($this->report !== null) {
            $this->authorizeReport();
        }
    }

    /** A filter changed: keep it only if valid, and start again from the first page. */
    public function updatedFilters(): void
    {
        $this->filters = $this->definition()->filters;
        $this->resetPage();
    }

    /** Only the two tabs: anything else is the Report tab. */
    public function updatedTab(): void
    {
        $this->tab = $this->tab === 'charts' ? 'charts' : 'table';
    }

    /** The report shown, with its filters. */
    public function definition(): ?Report
    {
        $class = $this->report === null ? null : Report::find($this->report);

        return $class === null ? null : new $class($this->filters);
    }

    /** The report laid out to print, with these filters: a range cleared stays cleared (any time), not its default. */
    public function printUrl(): string
    {
        return route('reports.print', ['report' => $this->report, 'filters' => array_map(fn (mixed $value) => $value ?? '', $this->filters)]);
    }

    /** Every row, as on screen, as CSV for Excel. */
    public function export(): StreamedResponse
    {
        $report = $this->definition() ?? abort(404);
        $count = $report->count();
        ActivityLog::recordAction('exported', $report->loggedAs($count, 'CSV'), module: $report::MODULE);

        return response()->streamDownload(function () use ($report) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel opens it as UTF-8
            $no = fn (string|int $value): array => $report::EXPORTS_NUMBERED ? [$value] : [];
            fputcsv($out, [...$no('No.'), ...array_column($report->columns(), 'label')], escape: '');
            $number = 0;
            foreach ($report->everyRow() as $row) {
                fputcsv($out, [...$no(++$number), ...array_map(fn (mixed $cell) => Report::exported($cell), $report->cells($row))], escape: '');
            }
            fclose($out);
        }, 'skim-'.$report::KEY.'-'.today()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    public function render()
    {
        $report = $this->definition();
        $charts = $this->tab === 'charts';
        $modules = Report::byModuleFor(auth()->user());

        return view('livewire.reports.index', [
            'modules' => $modules,
            'current' => $report ? $report::MODULE : ($this->module ?: array_key_first($modules)),
            'definition' => $report,
            'charts' => $charts ? $report?->charts() : null,
            'rows' => $charts ? null : $report?->paginate(),
        ])->title($report ? $report::NAME : 'Report');
    }

    /** A module asked for: 404 for no such module or one without reports, 403 when the user doesn't open it. */
    private function authorizeModule(): void
    {
        if ($this->module === '') {
            return;
        }

        abort_unless(isset(User::MODULES[$this->module]) && collect(Report::ALL)->contains(fn (string $report) => $report::MODULE === $this->module), 404);
        abort_unless(auth()->user()->canOpen($this->module), 403);
    }

    /** 404 for no such report, 403 when the user doesn't open its module. */
    private function authorizeReport(): void
    {
        $class = Report::find($this->report) ?? abort(404);

        abort_unless(auth()->user()->canOpen($class::MODULE), 403);
    }
}
