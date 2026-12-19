<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * More PLKS renewals approved by the CEO and still to submit to JIM, each of at least two workers and some of ten or
 * more, for trying the split submission to JIM (RenewalSeeder::APPROVED_CASES). Adds to the renewals there are: none
 * is taken out, so it can run on a database in use. php artisan db:seed --class=ApprovedRenewalSeeder
 */
class ApprovedRenewalSeeder extends Seeder
{
    public function run(): void
    {
        $seeder = $this->container->make(RenewalSeeder::class);
        if ($this->command) {
            $seeder->setCommand($this->command);
        }
        $added = $seeder->addApproved();

        $this->command?->info("Added {$added} ".str('renewal')->plural($added).' approved by the CEO, to submit to JIM.');
    }
}
