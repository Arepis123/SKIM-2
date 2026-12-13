<?php

namespace Database\Seeders;

use App\Models\User;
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
            ['name' => 'Management', 'email' => 'management@example.com', 'role' => User::ROLE_MANAGEMENT],
            // CLAB officers: they send approval requests too, and each holds a step of the VDR approval chain.
            ['name' => 'Aida Kamaruddin', 'email' => 'aida.kamaruddin@example.com', 'role' => User::ROLE_STAFF, 'position' => 'operation'],
            ['name' => 'Faizal Rahim', 'email' => 'faizal.rahim@example.com', 'role' => User::ROLE_STAFF, 'position' => 'operation_assistant'],
            ['name' => 'Lim Siew Peng', 'email' => 'lim.siewpeng@example.com', 'role' => User::ROLE_STAFF, 'position' => 'hou_operation'],
            ['name' => 'Chong Mei Ling', 'email' => 'chong.meiling@example.com', 'role' => User::ROLE_STAFF, 'position' => 'finance'],
        ] as $account) {
            User::updateOrCreate(['email' => $account['email']], [
                'name' => $account['name'],
                'role' => $account['role'],
                'position' => $account['position'] ?? null,
                'password' => 'password',
                'email_verified_at' => now(),
            ]);
        }

        $this->call([ContractorSeeder::class, AddressSeeder::class, CidbSeeder::class, DirectorSeeder::class, ContractorRecordsSeeder::class, OperationsSeeder::class, WorkerProfileSeeder::class, LabourSeeder::class, LocalTransferSeeder::class, NotificationSeeder::class, VdrSeeder::class, ClabReturnSeeder::class, WorkerContractSeeder::class, RenewalSeeder::class]);
    }
}
