<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Leave and Special Pass applications move to the approval setup (Configuration > Approval Steps): their approval
 * steps' approver is the CEO as of now, and every request they have gets its round of steps. One still pending waits at
 * its Approved by CEO step, reached when the CEO was asked; one decided keeps that decision there, under the name it
 * was decided by; one withdrawn shows the step reached and never decided. Plain queries, so later changes to the
 * models can't change what this does; it skips what is done already, so it can run again.
 */
return new class extends Migration
{
    private const TYPES = ['leave', 'special_pass'];

    public function up(): void
    {
        $now = now();
        $ceo = DB::table('users')->whereNull('deactivated_at')->where('rank', 'ceo')->orderBy('id')->first();
        $flows = DB::table('approval_flows')->whereIn('type', self::TYPES)->pluck('id', 'type');

        if ($ceo) {
            $steps = DB::table('approval_flow_steps')->whereIn('approval_flow_id', $flows->values())->where('legacy_key', 'ceo_approved')
                ->whereNull('retired_at')->where(fn ($query) => $query->whereNull('approver_id')->orWhere('approver_id', '!=', $ceo->id))->get();

            foreach ($steps as $step) {
                DB::table('approval_flow_steps')->where('id', $step->id)->update(['approver_id' => $ceo->id, 'updated_at' => $now]);
                DB::table('approval_flow_step_changes')->insert([
                    'approval_flow_step_id' => $step->id,
                    'from_user_id' => $step->approver_id, 'from_name' => $step->approver_id ? DB::table('users')->where('id', $step->approver_id)->value('name') : null,
                    'to_user_id' => $ceo->id, 'to_name' => $ceo->name,
                    'changed_by_name' => 'SKIM (automatic)', 'note' => 'Their position is CEO, as leave and Special Pass moved to these steps.', 'changed_at' => $now,
                ]);
            }
        }

        $done = DB::table('approval_request_steps')->whereNotNull('approval_request_id')->distinct()->pluck('approval_request_id')->flip();
        $requests = DB::table('approval_requests')->whereIn('subject_type', self::TYPES)->orderBy('id')->get();
        $rounds = [];

        foreach ($requests as $request) {
            $key = $request->subject_type.':'.$request->subject_id;
            $round = $rounds[$key] = ($rounds[$key] ?? 0) + 1;

            if ($done->has($request->id)) {
                continue;
            }

            DB::table('approval_requests')->where('id', $request->id)->update(['round' => $round]);
            $setup = DB::table('approval_flow_steps')->where('approval_flow_id', $flows[$request->subject_type] ?? 0)->whereNull('retired_at')->orderBy('sort')->get();
            $reachedAt = $request->reached_ceo_at ?? $request->requested_at;
            $decided = in_array($request->status, ['approved', 'rejected'], true);
            $row = fn (?object $step, int $sort, string $name) => [
                'approval_request_id' => $request->id, 'subject_type' => $request->subject_type, 'subject_id' => $request->subject_id, 'round' => $round,
                'approval_flow_step_id' => $step?->id, 'sort' => $sort, 'name' => $name, 'created_at' => $now, 'updated_at' => $now,
            ];

            if ($request->status === 'pending') {
                // Waits at the first step (Approved by CEO, its only one so far)
                DB::table('approval_request_steps')->insert($setup->values()->map(fn (object $step, int $i) => $row($step, $step->sort, $step->name)
                    + ['reached_at' => $i === 0 ? $reachedAt : null])->all());

                continue;
            }

            $ceoStep = $setup->firstWhere('legacy_key', 'ceo_approved') ?? $setup->last();
            DB::table('approval_request_steps')->insert($row($ceoStep, 1, $ceoStep?->name ?? 'Approved by CEO') + ['reached_at' => $reachedAt] + ($decided ? [
                'outcome' => $request->status, 'decided_by_id' => $request->decided_by, 'decided_by_name' => $request->decided_by_name,
                'capacity' => 'approver', 'note' => $request->decision_note, 'decided_at' => $request->decided_at,
            ] : []));
        }

        DB::table('approval_requests')->whereIn('subject_type', self::TYPES)->whereNull('flow_type')->update(['flow_type' => DB::raw('subject_type')]);
    }

    /** Those sent since go back to being the CEO's from when they were sent, so an earlier migration undone too keeps them. */
    public function down(): void
    {
        DB::table('approval_requests')->whereIn('subject_type', self::TYPES)->whereNull('reached_ceo_at')->update(['reached_ceo_at' => DB::raw('requested_at')]);
        DB::table('approval_request_steps')->whereIn('subject_type', self::TYPES)->delete();
    }
};
