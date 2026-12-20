<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Support\Reports\Report;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** A report from the Report page, with the filters it had there, laid out to print (A4 landscape), in its own tab. */
class ReportPrintController extends Controller
{
    public function __invoke(Request $request, string $report): View
    {
        $class = Report::find($report) ?? abort(404);
        abort_unless($request->user()->canOpen($class::MODULE), 403);

        $definition = new $class((array) $request->query('filters', []));
        $count = $definition->count();
        ActivityLog::recordDownload('exported', $class::NAME.' ('.$class::CODE."): {$count} ".str('row')->plural($count).' (printed)', module: $class::MODULE);

        return view('reports.print', [
            'report' => $definition,
            'rows' => $definition->printRows(),
            'count' => $count,
        ]);
    }
}
