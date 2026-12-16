<?php

namespace App\Console\Commands;

use App\Models\Contractor;
use App\Models\User;
use App\Notifications\SystemAlert;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Daily: suspend active contractors that have a worker permit expired without an update to CLAB, and tell those who
 * open the Contractor module which were suspended.
 */
class SuspendContractorsWithExpiredPermits extends Command
{
    protected $signature = 'skim:suspend-expired-permits';

    protected $description = 'Suspend active contractors with expired worker permits that were not updated with CLAB';

    public function handle(): int
    {
        $suspended = Contractor::where('status', 'active')
            ->whereHas('workerRecords', fn ($q) => $q->where('status', 'active')->whereDate('permit_expires_at', '<', today()))
            ->get()
            ->filter(fn (Contractor $c) => $c->suspendForExpiredPermits());

        if ($suspended->isNotEmpty()) {
            $this->tellContractorStaff($suspended);
        }

        $this->info("Suspended {$suspended->count()} ".str('contractor')->plural($suspended->count()).'.');

        return self::SUCCESS;
    }

    /** @param  Collection<int, Contractor>  $suspended */
    private function tellContractorStaff(Collection $suspended): void
    {
        $count = $suspended->count();
        $names = $suspended->pluck('name');
        $named = $count <= 3 ? $names->join(', ', ' and ') : $names->take(3)->join(', ').' and '.($count - 3).' more';

        $alert = new SystemAlert(
            key: 'contractors-suspended:'.today()->toDateString().':'.md5($suspended->pluck('id')->join(',')),
            title: $count.' '.str('contractor')->plural($count).' suspended: worker permits expired without an update to CLAB',
            text: 'Suspended under CLAB rules: '.rtrim($named, '.').'. '.($count === 1 ? 'It has' : 'Each has')
                .' a worker whose work permit (PLKS) expired without an update to CLAB, and stays suspended until every expired permit is updated with CLAB.',
            url: route('contractors.index', ['status' => 'suspended']),
            action: 'View contractors',
            color: 'red',
        );

        $alert->sendTo(User::active()->get()->filter(fn (User $user) => $user->canOpen('contractor')));
    }
}
