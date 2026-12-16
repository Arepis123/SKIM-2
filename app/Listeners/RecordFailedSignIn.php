<?php

namespace App\Listeners;

use App\Models\SignIn;
use App\Models\User;
use Illuminate\Auth\Events\Failed;

/** A wrong password for a user's email (SignIn); an email no user has is not recorded. */
class RecordFailedSignIn
{
    public function handle(Failed $event): void
    {
        if ($event->user instanceof User) {
            SignIn::record($event->user, 'wrong_password');
        }
    }
}
