<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The starting setup of Configuration › Approvals, from SKIM's chains as they are: the 9 kinds of application with
 * their approval steps under their full names and their Reject switch, each step's approver the first user (by id) who
 * does that step today (active, Staff or Management, in its approval step and may change the module; the CEO by
 * position), and each status list the users who tick that status today. Written as plain queries with the steps as
 * they are now, as the code's chains go in later updates. Fills only what is empty, so it can run again (as the
 * demo seeding does once its users exist) without undoing a Super Admin's changes.
 */
return new class extends Migration
{
    /** Kind of application => [module, can reject, steps: legacy key => [name, approval step held by, or null for the CEO]]. */
    private const FLOWS = [
        'vdr_batch' => ['vdr', false, ['hou_verified' => ['Verified by HOU Operation', 'hou_operation'], 'finance_verified' => ['Verified by Finance', 'finance'], 'ceo_approved' => ['Approved by CEO', null]]],
        'permit_renewal' => ['renewal', false, ['finance_verified' => ['Verified by Finance', 'finance'], 'hou_verified' => ['Verified by HOU Operation', 'hou_operation'], 'ceo_approved' => ['Approved by CEO', null]]],
        'outsource_renewal' => ['renewal', false, ['finance_verified' => ['Verified by Finance', 'finance'], 'hou_verified' => ['Verified by HOU Operation', 'hou_operation'], 'ceo_approved' => ['Approved by CEO', null]]],
        'payment_lanjutan' => ['renewal', false, ['checked' => ['Checked by Operation Officer', 'operation'], 'finance_verified' => ['Verified by Finance', 'finance'], 'hou_verified' => ['Verified by HOU Operation', 'hou_operation'], 'ceo_approved' => ['Approved by CEO', null]]],
        'payment_fomema' => ['renewal', false, ['finance_approved' => ['Approved by Finance', 'finance']]],
        'payment_fomema_appeal' => ['renewal', false, ['finance_approved' => ['Approved by Finance', 'finance']]],
        'local_transfer' => ['local-transfer', true, ['hou_verified' => ['Verified by HOU Operation', 'hou_operation'], 'ceo_approved' => ['Approved by CEO', null]]],
        'leave' => ['labour', true, ['ceo_approved' => ['Approved by CEO', null]]],
        'special_pass' => ['contractor', true, ['ceo_approved' => ['Approved by CEO', null]]],
    ];

    /** Status list => [module, who ticks it today: an approval step, or null for everyone who may change the module]. */
    private const LISTS = [
        'vdr.received' => ['vdr', 'operation'],
        'vdr.processed' => ['vdr', 'operation_assistant'],
        'renewal.processed' => ['renewal', 'operation'],
        'outsource.processed' => ['renewal', 'operation'],
        'payment.mark_paid' => ['renewal', 'finance'],
        'vdr.mark_done' => ['vdr', null],
        'renewal.mark_done' => ['renewal', null],
        'outsource.mark_done' => ['renewal', null],
        'local_transfer.mark_done' => ['local-transfer', null],
    ];

    public function up(): void
    {
        $now = now();
        $users = DB::table('users')->whereNull('deactivated_at')->orderBy('id')->get();
        $ceo = $users->firstWhere('rank', 'ceo');

        foreach (self::FLOWS as $type => [$module, $canReject, $steps]) {
            if (! DB::table('approval_flows')->where('type', $type)->exists()) {
                DB::table('approval_flows')->insert(['type' => $type, 'can_reject' => $canReject, 'created_at' => $now, 'updated_at' => $now]);
            }
            $flowId = DB::table('approval_flows')->where('type', $type)->value('id');

            if (! DB::table('approval_flow_steps')->where('approval_flow_id', $flowId)->exists()) {
                $sort = 0;
                foreach ($steps as $key => [$name]) {
                    DB::table('approval_flow_steps')->insert(['approval_flow_id' => $flowId, 'sort' => ++$sort, 'name' => $name, 'legacy_key' => $key, 'created_at' => $now, 'updated_at' => $now]);
                }
            }

            $unnamed = DB::table('approval_flow_steps')->where('approval_flow_id', $flowId)->whereNull('approver_id')->whereNull('retired_at')->get();
            foreach ($unnamed as $step) {
                $position = $steps[$step->legacy_key][1] ?? null;
                $approver = match (true) {
                    ! array_key_exists($step->legacy_key, $steps) => null,
                    $position === null => $ceo,
                    default => $this->doers($users, $module, $position)->first(),
                };

                if ($approver) {
                    DB::table('approval_flow_steps')->where('id', $step->id)->update(['approver_id' => $approver->id, 'updated_at' => $now]);
                    DB::table('approval_flow_step_changes')->insert([
                        'approval_flow_step_id' => $step->id, 'to_user_id' => $approver->id, 'to_name' => $approver->name,
                        'changed_by_name' => 'SKIM (automatic)', 'note' => $position === null ? 'Their position is CEO.' : 'They did this step before (their approval step in Users).',
                        'changed_at' => $now,
                    ]);
                }
            }
        }

        foreach (self::LISTS as $list => [$module, $position]) {
            if (DB::table('status_list_members')->where('list_key', $list)->exists()) {
                continue;
            }

            DB::table('status_list_members')->insert($this->doers($users, $module, $position)
                ->map(fn (object $user) => ['list_key' => $list, 'user_id' => $user->id, 'created_at' => $now, 'updated_at' => $now])->values()->all());
        }
    }

    public function down(): void
    {
        DB::table('status_list_members')->delete();
        DB::table('approval_flows')->delete();
    }

    /**
     * The Staff and Management among $users who may change $module (they open it, not view only) and, if one is given,
     * hold the approval step $position: who does that work today.
     *
     * @param  Collection<int, object>  $users
     * @return Collection<int, object>
     */
    private function doers(Collection $users, string $module, ?string $position): Collection
    {
        $list = fn (?string $json): array => (array) (json_decode((string) $json, true) ?? []);

        return $users->filter(fn (object $user) => in_array($user->role, ['staff', 'management'], true)
            && ($position === null || $user->position === $position)
            && in_array($module, $list($user->modules), true)
            && ! in_array($module, $list($user->view_only_modules), true))->values();
    }
};
