<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\WorkerContract;
use Illuminate\Contracts\View\View;

/**
 * CLAB's contract (usually a year) placing outsource workers with the contractor they are already with, made in Labour >
 * Outsource Contracts: printed by one of its workers' contracts, with every worker placed that way with that contractor
 * for the same dates. Those of a VDR batch, a local transfer or a renewal are printed from there. Opening it is logged.
 */
class WorkerContractController extends Controller
{
    public function __invoke(WorkerContract $contract): View
    {
        abort_unless($contract->isDirect(), 404);

        $contracts = WorkerContract::onLetterWith($contract)->with(['worker', 'contractor', 'outsourceRenewal'])->orderBy('id')->get();
        ActivityLog::recordAction('viewed', "Contract with {$contract->contractor?->name} (to print)", $contract->contractor, 'labour');

        return view('letters.placement-contract', ['contracts' => $contracts]);
    }
}
