<?php

namespace App\Http\Controllers;

use App\Models\LeaveApplication;

/** CLAB's letter to Immigration for an approved home leave. */
class LeaveLetterController extends Controller
{
    public function __invoke(LeaveApplication $leave)
    {
        abort_unless($leave->hasLetter(), 404);

        return view('letters.leave-immigration', ['leave' => $leave->load('worker', 'contractor')]);
    }
}
