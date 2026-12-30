<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * More PLKS renewals, at each step of the payments, for trying them: Lanjutan and green cards to ask for, one waiting for
 * Finance, one to process and one with the receipt to come (RenewalSeeder::PAYMENT_CASES). Adds to the renewals there are:
 * none is taken out, so it can run on a database in use. php artisan db:seed --class=PaymentRenewalSeeder
 */
class PaymentRenewalSeeder extends Seeder
{
    public function run(): void
    {
        $seeder = $this->container->make(RenewalSeeder::class);
        if ($this->command) {
            $seeder->setCommand($this->command);
        }
        $added = $seeder->addForPayments();

        $this->command?->info("Added {$added} PLKS ".str('renewal')->plural($added).' at the steps of the payments.');
    }
}
