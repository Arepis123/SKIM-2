<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\SystemAlert;
use Illuminate\Console\Command;

/** A message from SKIM to every user (or one role), e.g. planned downtime. Shown under the bell. */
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

        $this->info('Sent to '.$users->count().' '.str('user')->plural($users->count()).'.');

        return self::SUCCESS;
    }
}
