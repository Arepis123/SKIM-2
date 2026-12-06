<?php

namespace App\Console\Commands;

use App\Models\Contractor;
use Illuminate\Console\Command;

/** Daily: suspend active contractors that have a worker permit expired without an update to CLAB. */
class SuspendContractorsWithExpiredPermits extends Command
{
    protected $signature = 'skim:suspend-expired-permits';

    protected $description = 'Suspend active contractors with expired worker permits that were not updated with CLAB';

    public function handle(): int
    {
        $suspended = Contractor::where('status', 'active')
            ->whereHas('workerRecords', fn ($q) => $q->where('status', 'active')->where('type', 'normal')->whereDate('permit_expires_at', '<', today()))
            ->get()
            ->filter(fn (Contractor $c) => $c->suspendForExpiredPermits());

        $this->info("Suspended {$suspended->count()} ".str('contractor')->plural($suspended->count()).'.');

        return self::SUCCESS;
    }
}
