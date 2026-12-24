<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\PaymentAdvice;
use Illuminate\Contracts\View\View;

/** The payment advice, print-ready, for Finance and for Operation in the module it belongs to. Opening it is in the Activity Logs. */
class PaymentAdvicePrintController extends Controller
{
    public function __invoke(PaymentAdvice $advice): View
    {
        abort_unless($advice->canBeSeenBy(auth()->user()), 403);

        ActivityLog::recordAction('viewed', 'Payment advice (to print)', $advice);

        return view('letters.payment-advice', ['advice' => $advice->load('lines')]);
    }
}
