<?php

namespace Database\Seeders;

use App\Models\LocalTransfer;
use App\Models\PermitRenewal;
use App\Models\User;
use App\Models\VdrBatch;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // User::factory(10)->create();

        // Demo accounts (password: "password") — handy for trying the account switcher.
        foreach ([
            ['name' => 'Redzuan', 'email' => 'test@example.com', 'role' => User::ROLE_SUPER_ADMIN],
            // The CEO: only users ranked CEO decide approval requests.
            ['name' => 'Management', 'email' => 'management@example.com', 'role' => User::ROLE_MANAGEMENT, 'rank' => 'ceo'],
            // A second CEO: each approval request goes to every CEO, and any of them decides it.
            ['name' => 'Datuk Hamid', 'email' => 'ceo@example.com', 'role' => User::ROLE_MANAGEMENT, 'rank' => 'ceo'],
            // CLAB officers: they send approval requests too, and each holds a step of the approval chains.
            ['name' => 'Aida Kamaruddin', 'email' => 'aida.kamaruddin@example.com', 'role' => User::ROLE_STAFF, 'position' => 'operation'],
            ['name' => 'Faizal Rahim', 'email' => 'faizal.rahim@example.com', 'role' => User::ROLE_STAFF, 'position' => 'operation_assistant'],
            ['name' => 'Lim Siew Peng', 'email' => 'lim.siewpeng@example.com', 'role' => User::ROLE_STAFF, 'position' => 'hou_operation'],
            ['name' => 'Chong Mei Ling', 'email' => 'chong.meiling@example.com', 'role' => User::ROLE_STAFF, 'position' => 'finance'],
        ] as $account) {
            User::updateOrCreate(['email' => $account['email']], [
                'name' => $account['name'],
                'role' => $account['role'],
                'position' => $account['position'] ?? null,
                'rank' => $account['rank'] ?? null,
                'modules' => $account['role'] === User::ROLE_STAFF ? array_keys(User::MODULES) : null,
                'password' => 'password',
                'email_verified_at' => now(),
            ]);
        }

        $this->call([ContractorSeeder::class, AddressSeeder::class, CidbSeeder::class, DirectorSeeder::class, ContractorRecordsSeeder::class, OperationsSeeder::class, WorkerProfileSeeder::class, LabourSeeder::class, LocalTransferSeeder::class, NotificationSeeder::class, VdrSeeder::class, ClabReturnSeeder::class, WorkerContractSeeder::class, RenewalSeeder::class, SignInSeeder::class, ActivityLogSeeder::class]);

        // What ended in the demo data is ticked as done, as its last step does.
        VdrBatch::closeOffEnded();
        PermitRenewal::closeOffEnded();
        LocalTransfer::closeOffEnded();
    }
}
