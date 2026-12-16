<?php

namespace App\Console\Commands;

use App\Models\Setting;
use Illuminate\Console\Command;

/**
 * Turns two-step sign-in on or off from the server, or says whether it is on: the way back in if SKIM's email stops
 * working while it is on, and no Super Admin can sign in to turn it off in Configuration.
 */
class TwoStepSignIn extends Command
{
    protected $signature = 'skim:two-step {state? : on or off; left out, says which it is}';

    protected $description = 'Turn two-step sign-in (an emailed code on new browsers) on or off';

    public function handle(): int
    {
        $state = $this->argument('state');

        if ($state === null) {
            $this->info('Two-step sign-in is '.(Setting::valueOf(Setting::TWO_STEP_SIGN_IN) ? 'on' : 'off').'.');

            return self::SUCCESS;
        }

        if (! in_array($state, ['on', 'off'], true)) {
            $this->error('Say "on" or "off".');

            return self::FAILURE;
        }

        Setting::put(Setting::TWO_STEP_SIGN_IN, $state === 'on');
        $this->info($state === 'on'
            ? 'Two-step sign-in is on. Make sure SKIM can send email: new browsers need the code.'
            : 'Two-step sign-in is off: a password is enough to sign in.');

        return self::SUCCESS;
    }
}
