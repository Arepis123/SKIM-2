<?php

namespace App\Http\Controllers;

use App\Models\SpecialPassApplication;
use Illuminate\Support\Facades\Storage;

/** Letters attached to a special pass application: the printable warning letter and the CEO's approval letter. */
class SpecialPassLetterController extends Controller
{
    /** Print-ready warning letter to the contractor, generated from the application. */
    public function warning(SpecialPassApplication $application)
    {
        abort_if($application->cancelled, 404);

        return view('letters.special-pass-warning', [
            'application' => $application->load('contractor', 'passes'),
        ]);
    }

    /** The approval letter uploaded before approvals moved into SKIM, shown in the browser (PDF or image). */
    public function approval(SpecialPassApplication $application)
    {
        abort_unless($application->hasApprovalLetter() && Storage::exists($application->approval_letter_path), 404);

        return Storage::response($application->approval_letter_path, $application->approval_letter_name, [
            'Content-Disposition' => 'inline; filename="'.addslashes($application->approval_letter_name).'"',
        ]);
    }
}
