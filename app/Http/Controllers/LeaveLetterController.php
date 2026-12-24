<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\LeaveApplication;

/** CLAB's letter to Immigration for an approved home leave; opening it is in the Activity Logs. */
class LeaveLetterController extends Controller
{
    public function __invoke(LeaveApplication $leave)
    {
        abort_unless($leave->hasLetter(), 404);
        ActivityLog::recordAction('viewed', 'Letter: Immigration, home leave (to print)', $leave);

        return view('letters.leave-immigration', ['leave' => $leave->load('worker', 'contractor')]);
    }
}
