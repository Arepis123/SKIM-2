<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Receipt;
use Illuminate\Contracts\View\View;

/** The official receipt, print-ready. Opening it is in the Activity Logs. */
class ReceiptPrintController extends Controller
{
    public function __invoke(Receipt $receipt): View
    {
        ActivityLog::recordAction('viewed', 'Official receipt (to print)', $receipt);

        return view('letters.receipt', ['receipt' => $receipt->load('contractor', 'lines')]);
    }
}
