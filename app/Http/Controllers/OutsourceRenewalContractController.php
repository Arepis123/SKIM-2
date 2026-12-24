<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\WorkerContract;
use Illuminate\Contracts\View\View;

/**
 * CLAB's new contract (usually a year) placing renewed outsource workers with their contractor again: printed by one
 * of its workers' contracts, with every renewed worker placed with that contractor for the same dates. Opening it is
 * in the Activity Logs, on the renewal.
 */
class OutsourceRenewalContractController extends Controller
{
    public function __invoke(WorkerContract $contract): View
    {
        abort_if($contract->outsource_renewal_id === null, 404);

        $contracts = WorkerContract::onRenewalLetterWith($contract)
            ->with(['worker', 'contractor', 'outsourceRenewal'])->orderBy('id')->get();
        ActivityLog::recordAction('viewed', "Contract with {$contract->contractor?->name} (to print)", $contract->outsourceRenewal, 'renewal');

        return view('letters.renewal-contract', ['contracts' => $contracts]);
    }
}
