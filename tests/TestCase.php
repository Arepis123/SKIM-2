<?php

namespace Tests;

use App\Models\ApprovalFlow;
use App\Models\StatusListMember;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Names $user the approver of a step of a kind of application's approval (ApprovalFlow::TYPES), as a Super Admin
     * does in Configuration > Approval Steps: the CEO's, or the one with $legacyKey.
     */
    protected function nameApprover(string $type, User $user, string $legacyKey = 'ceo_approved'): User
    {
        ApprovalFlow::ofType($type)->steps()->where('legacy_key', $legacyKey)->sole()->update(['approver_id' => $user->id]);

        return $user;
    }

    /**
     * Puts back what approvals ran on until 24 Dec 2026 (users.position, approval_step, the *_approval_steps tables…),
     * for a test of an update that ran before it was taken out. Call it first: before there are applications.
     */
    protected function withOldApprovalColumns(): void
    {
        (include database_path('migrations/2026_12_24_203606_retire_old_approval_columns_and_tables.php'))->down();
    }

    /** Puts $user on each status list (App\Support\StatusLists), as a Super Admin does in Configuration > Status Lists. */
    protected function onStatusList(User $user, string ...$lists): User
    {
        foreach ($lists as $list) {
            StatusListMember::firstOrCreate(['list_key' => $list, 'user_id' => $user->id]);
        }

        return $user;
    }
}
