<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Daily, just after midnight: deactivates the users whose access has ended (the last day Super Admin gave them has
 * passed), and tells Super Admins (User::endAccessIfDue). Their next sign-in or page does it too if it comes first.
 */
class EndAccess extends Command
{
    protected $signature = 'skim:end-access';

    protected $description = 'Deactivate users whose access end date has passed, and tell Super Admins';

    public function handle(): int
    {
        $ended = User::whereNull('deactivated_at')->whereDate('access_until', '<', today())->get()
            ->filter(fn (User $user) => $user->endAccessIfDue());

        $this->info("Deactivated {$ended->count()} ".str('user')->plural($ended->count()).'.');

        return self::SUCCESS;
    }
}
