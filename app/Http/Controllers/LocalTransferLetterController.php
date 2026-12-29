<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\ApprovalFlow;
use App\Models\LocalTransfer;
use App\Models\User;
use Illuminate\Contracts\View\View;

/**
 * A local transfer's letters to the receiving contractor (LocalTransfer::LETTERS), print-ready, each once the transfer
 * has got far enough: the Handover Letter, Confirmation Letter and Reminder Notice. Opening one is logged.
 */
class LocalTransferLetterController extends Controller
{
    public function __invoke(LocalTransfer $transfer, string $letter): View
    {
        abort_unless(isset(LocalTransfer::LETTERS[$letter]) && $transfer->hasLetter($letter), 404);
        ActivityLog::recordAction('viewed', 'Letter: '.LocalTransfer::LETTERS[$letter]['label'].' (to print)', $transfer);

        return view('letters.transfer-'.$letter, [
            'transfer' => $transfer->load('fromContractor', 'toContractor', 'workers'),
            'letter' => LocalTransfer::LETTERS[$letter],
            'ceo' => User::ceo(),
            'operationManager' => $this->operationManager(),
        ]);
    }

    /** Who signs for Operation (General Manager, Operations Sector): the General Manager who approves local transfers, or null. */
    private function operationManager(): ?User
    {
        $approvers = ApprovalFlow::ofType('local_transfer')?->steps()->pluck('approver_id')->filter();

        return User::active()->where('rank', 'general_manager')->whereKey($approvers ?? [])->first();
    }
}
