<?php

namespace Database\Seeders;

use App\Models\ApprovalFlowStep;
use App\Models\LocalTransfer;
use App\Models\PermitRenewal;
use App\Models\StatusListMember;
use App\Models\User;
use App\Models\VdrBatch;
use App\Support\StatusLists;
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

        // Demo accounts (password: "password"), listed in the header's menu on test copies (config/prototype.php).
        foreach ([
            ['name' => 'Redzuan', 'email' => 'test@example.com', 'role' => User::ROLE_SUPER_ADMIN],
            // Management who follow every approval request but don't decide them.
            ['name' => 'Management', 'email' => 'management@example.com', 'role' => User::ROLE_MANAGEMENT, 'rank' => 'general_manager'],
            // The CEO, the one user ranked CEO: the last step of every approval, decided in Notifications.
            ['name' => 'Datuk Hamid', 'email' => 'ceo@example.com', 'role' => User::ROLE_MANAGEMENT, 'rank' => 'ceo'],
            // CLAB officers: they send approval requests too, and most approve a step (seedApprovalSetup).
            ['name' => 'Aida Kamaruddin', 'email' => 'aida.kamaruddin@example.com', 'role' => User::ROLE_STAFF],
            ['name' => 'Faizal Rahim', 'email' => 'faizal.rahim@example.com', 'role' => User::ROLE_STAFF],
            ['name' => 'Lim Siew Peng', 'email' => 'lim.siewpeng@example.com', 'role' => User::ROLE_STAFF],
            ['name' => 'Chong Mei Ling', 'email' => 'chong.meiling@example.com', 'role' => User::ROLE_STAFF],
        ] as $account) {
            User::updateOrCreate(['email' => $account['email']], [
                'name' => $account['name'],
                'role' => $account['role'],
                'rank' => $account['rank'] ?? null,
                'modules' => $account['role'] === User::ROLE_STAFF ? array_keys(User::MODULES) : null,
                'password' => 'password',
                'email_verified_at' => now(),
            ]);
        }

        $this->seedApprovalSetup();

        $this->call([ContractorSeeder::class, AddressSeeder::class, CidbSeeder::class, DirectorSeeder::class, ContractorRecordsSeeder::class, OperationsSeeder::class, WorkerProfileSeeder::class, LabourSeeder::class, LocalTransferSeeder::class, NotificationSeeder::class, VdrSeeder::class, ClabReturnSeeder::class, WorkerContractSeeder::class, RenewalSeeder::class, GreenCardReplacementSeeder::class, VdrPaymentRequestSeeder::class, ReceiptSeeder::class, PaymentAdviceSeeder::class, SignInSeeder::class, ActivityLogSeeder::class]);

        // What ended in the demo data is ticked as done, as its last step does.
        VdrBatch::closeOffEnded();
        PermitRenewal::closeOffEnded();
        LocalTransfer::closeOffEnded();
    }

    /**
     * Configuration > Approvals for the demo accounts: each approval step's approver and each status list's members,
     * by what each officer does at CLAB. Only what is still empty, as the setup migration fills it when users exist.
     */
    private function seedApprovalSetup(): void
    {
        $users = User::whereIn('email', ['aida.kamaruddin@example.com', 'faizal.rahim@example.com', 'lim.siewpeng@example.com', 'chong.meiling@example.com', 'ceo@example.com'])
            ->get()->keyBy(fn (User $user) => strtok($user->email, '.@'));

        $approvers = ['checked' => 'aida', 'hou_verified' => 'lim', 'finance_verified' => 'chong', 'finance_approved' => 'chong', 'ceo_approved' => 'ceo'];
        foreach (ApprovalFlowStep::whereNull('approver_id')->whereNull('retired_at')->get() as $step) {
            if ($approver = $users->get($approvers[$step->legacy_key] ?? '')) {
                $step->update(['approver_id' => $approver->id]);
                $step->changes()->create(['to_user_id' => $approver->id, 'to_name' => $approver->name, 'changed_by_name' => 'SKIM (automatic)', 'note' => 'Demo data.', 'changed_at' => now()]);
            }
        }

        $staff = ['aida', 'faizal', 'lim', 'chong'];
        $members = ['vdr.received' => ['aida'], 'vdr.processed' => ['faizal'], 'renewal.processed' => ['aida'], 'outsource.processed' => ['aida'], 'payment.mark_paid' => ['chong'], 'vdr_payment.mark_paid' => ['chong']];
        foreach (array_keys(StatusLists::LISTS) as $list) {
            if (StatusListMember::where('list_key', $list)->doesntExist()) {
                foreach ($members[$list] ?? $staff as $who) {
                    StatusListMember::create(['list_key' => $list, 'user_id' => $users[$who]->id]);
                }
            }
        }
    }
}
