<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The green card payment, a new kind of application in Configuration › Approval Steps: approved by Finance only at first
 * (the user, 29 Dec 2026), by whoever approves a FOMEMA checkup payment now. Fills only what is empty, so it can run
 * again without undoing a Super Admin's changes.
 */
return new class extends Migration
{
    private const TYPE = 'payment_green_card';

    public function up(): void
    {
        $now = now();
        if (! DB::table('approval_flows')->where('type', self::TYPE)->exists()) {
            DB::table('approval_flows')->insert(['type' => self::TYPE, 'can_reject' => false, 'created_at' => $now, 'updated_at' => $now]);
        }
        $flowId = DB::table('approval_flows')->where('type', self::TYPE)->value('id');

        if (DB::table('approval_flow_steps')->where('approval_flow_id', $flowId)->exists()) {
            return;
        }

        $finance = DB::table('approval_flow_steps')
            ->join('approval_flows', 'approval_flows.id', '=', 'approval_flow_steps.approval_flow_id')
            ->join('users', 'users.id', '=', 'approval_flow_steps.approver_id')
            ->where('approval_flows.type', 'payment_fomema')->whereNull('approval_flow_steps.retired_at')
            ->orderByDesc('approval_flow_steps.sort')->first(['users.id', 'users.name']);
        $stepId = DB::table('approval_flow_steps')->insertGetId([
            'approval_flow_id' => $flowId, 'sort' => 1, 'name' => 'Approved by Finance', 'legacy_key' => 'finance_approved',
            'approver_id' => $finance?->id, 'created_at' => $now, 'updated_at' => $now,
        ]);

        if ($finance) {
            DB::table('approval_flow_step_changes')->insert([
                'approval_flow_step_id' => $stepId, 'to_user_id' => $finance->id, 'to_name' => $finance->name,
                'changed_by_name' => 'SKIM (automatic)', 'note' => 'They approve the FOMEMA checkup payments.', 'changed_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('approval_flows')->where('type', self::TYPE)->delete();
    }
};
