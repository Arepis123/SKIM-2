<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\LocalTransfer;
use Illuminate\Contracts\View\View;

/** CLAB's contract (usually a year) placing outsourced workers with the receiving contractor; opening it is logged. */
class LocalTransferContractController extends Controller
{
    public function __invoke(LocalTransfer $transfer): View
    {
        abort_unless($transfer->hasContract(), 404);
        ActivityLog::recordAction('viewed', 'Contract (to print)', $transfer);

        return view('letters.outsource-contract', ['transfer' => $transfer->load('fromContractor', 'toContractor', 'workers', 'approvalRequest.steps')]);
    }
}
