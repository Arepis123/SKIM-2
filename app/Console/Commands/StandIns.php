<?php

namespace App\Console\Commands;

use App\Models\ApprovalDelegation;
use Illuminate\Console\Command;

/**
 * Daily, just after midnight, for the approvers away and those standing in for them (ApprovalDelegation): what a
 * stand-in was sent leaves their unread list once their last day has passed, and those starting today are sent what
 * waits. Who may decide goes by the dates themselves, so a night missed only delays the notices.
 */
class StandIns extends Command
{
    protected $signature = 'skim:stand-ins';

    protected $description = 'Tell stand-ins whose period starts what waits for them, and close the notices of those whose period is over';

    public function handle(): int
    {
        // First, so one whose next period follows at once isn't left with the last one's
        $over = ApprovalDelegation::with('standIn')->whereNull('closed_at')->whereDate('ends_on', '<', today())->get()->each->close();
        $started = ApprovalDelegation::with('standIn', 'approver')->current()->whereNull('opened_at')->get()->each(fn (ApprovalDelegation $period) => $period->open());

        $this->info("Stand-ins: {$started->count()} started, {$over->count()} over.");

        return self::SUCCESS;
    }
}
