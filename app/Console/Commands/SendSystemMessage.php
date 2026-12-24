<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\User;
use App\Notifications\SystemAlert;
use Illuminate\Console\Command;

/** A message from SKIM to every user (or one role), e.g. planned downtime. Shown under the bell; in the Activity Logs. */
class SendSystemMessage extends Command
{
    protected $signature = 'skim:message {title} {text} {--role= : Only users with this role (staff, management or super_admin)} {--url= : Link to open} {--action= : Label for the link}';

    protected $description = 'Send a message from SKIM to all users';

    public function handle(): int
    {
        $users = User::query()->when($this->option('role'), fn ($q, $role) => $q->where('role', $role))->get();

        foreach ($users as $user) {
            $user->notify(new SystemAlert(
                key: 'message:'.md5($this->argument('title').$this->argument('text')),
                title: $this->argument('title'),
                text: $this->argument('text'),
                url: $this->option('url'),
                action: $this->option('action'),
                kind: 'message',
            ));
        }

        $sentTo = $users->count().' '.str('user')->plural($users->count());
        ActivityLog::recordAction('messaged', "“{$this->argument('title')}” to {$sentTo}".($this->option('role') ? " ({$this->option('role')})" : ''), module: 'users');
        $this->info("Sent to {$sentTo}.");

        return self::SUCCESS;
    }
}
