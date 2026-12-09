<?php

namespace App\Http\Controllers;

use App\Models\LocalTransfer;
use Illuminate\Contracts\View\View;

/** CLAB's contract (usually a year) placing outsourced workers with the receiving contractor. */
class LocalTransferContractController extends Controller
{
    public function __invoke(LocalTransfer $transfer): View
    {
        abort_unless($transfer->hasContract(), 404);

        return view('letters.outsource-contract', ['transfer' => $transfer->load('fromContractor', 'toContractor', 'workers', 'approvalRequest.decider')]);
    }
}
