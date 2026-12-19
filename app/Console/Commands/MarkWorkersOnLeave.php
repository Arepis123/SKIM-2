<?php

namespace App\Console\Commands;

use App\Models\LeaveApplication;
use Illuminate\Console\Command;

/**
 * Nightly: workers whose approved leave starts today (or started and wasn't marked yet) are set to Leave With Notice
 * until they're back (LeaveApplication::markAway).
 */
class MarkWorkersOnLeave extends Command
{
    protected $signature = 'skim:mark-workers-on-leave';

    protected $description = 'Set workers whose approved leave has started to Leave With Notice';

    public function handle(): int
    {
        $marked = LeaveApplication::showingStatus('on_leave')->whereNull('worker_away_at')->with('worker')->get()
            ->filter(fn (LeaveApplication $leave) => $leave->markAway())
            ->count();

        $this->info("Marked {$marked} ".str('worker')->plural($marked).' as away on leave.');

        return self::SUCCESS;
    }
}
